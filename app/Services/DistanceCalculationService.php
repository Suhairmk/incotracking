<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\LocationPoint;
use App\Support\Geo;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DistanceCalculationService
{
    private const MAX_SPEED_SAMPLE_INTERVAL_SECONDS = 3;

    public function processIncremental(Attendance $attendance): void
    {
        $lock = Cache::lock("attendance:distance:{$attendance->id}", 60);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            $this->markForRecalculation($attendance);

            return;
        }

        try {
            $attendance->refresh();

            if (! $attendance->distance_needs_recalc) {
                $this->updateDistance($attendance, false);
            }
        } finally {
            $lock->release();
        }
    }

    public function recalculate(Attendance $attendance): Attendance
    {
        $lock = Cache::lock("attendance:distance:{$attendance->id}", 120);
        $lock->block(30);

        try {
            $attendance->refresh();
            $this->updateDistance($attendance, true);

            return $attendance->refresh();
        } finally {
            $lock->release();
        }
    }

    private function updateDistance(Attendance $attendance, bool $recalculate): void
    {
        $endedAt = $attendance->workEndedAt();
        $points = LocationPoint::query()
            ->where('attendance_id', $attendance->id)
            ->accepted()
            ->where('recorded_at', '>=', $attendance->workStartedAt()->format('Y-m-d H:i:s.v'))
            ->when($endedAt !== null, fn ($query) => $query->where('recorded_at', '<=', $endedAt->format('Y-m-d H:i:s.v')));

        $distance = $recalculate ? 0 : (int) $attendance->total_distance_meters;
        $lastLocationAt = $recalculate ? null : $attendance->last_location_at;
        $anchor = null;
        if (! $recalculate && $attendance->last_processed_point_id !== null) {
            $anchor = (clone $points)->find($attendance->last_processed_point_id);
        }

        if ($anchor !== null) {
            $recordedAt = $anchor->recorded_at->format('Y-m-d H:i:s.v');
            $anchorId = $anchor->id;
            $points->where(function ($query) use ($recordedAt, $anchorId) {
                $query->where('recorded_at', '>', $recordedAt)
                    ->orWhere(function ($query) use ($recordedAt, $anchorId) {
                        $query->where('recorded_at', '=', $recordedAt)->where('id', '>', $anchorId);
                    });
            });
        }

        $maxGapSeconds = (int) config('tracking.max_distance_gap_seconds', 60);
        $previous = $anchor;
        $speedDistance = 0.0;
        $hasContinuousSpeed = true;
        foreach ($points->orderBy('recorded_at')->orderBy('id')->cursor() as $point) {
            $lastLocationAt = $lastLocationAt?->gt($point->recorded_at) ? $lastLocationAt : $point->recorded_at;

            $seconds = $anchor?->recorded_at->diffInSeconds($point->recorded_at, false);
            if ($seconds === null || $seconds > $maxGapSeconds) {
                $anchor = $point;
                $previous = $point;
                $speedDistance = 0.0;
                $hasContinuousSpeed = true;

                continue;
            }

            $sampleSeconds = $previous->recorded_at->diffInSeconds($point->recorded_at, false);
            if ($sampleSeconds > 0 && $hasContinuousSpeed) {
                $startSpeed = $previous->speed_cm_per_second;
                $endSpeed = $point->speed_cm_per_second;
                $hasContinuousSpeed = $sampleSeconds <= self::MAX_SPEED_SAMPLE_INTERVAL_SECONDS
                    && $startSpeed !== null && $endSpeed !== null;
                if ($hasContinuousSpeed) {
                    $speedDistance += ($startSpeed + $endSpeed) * $sampleSeconds / 200;
                }
            }
            $previous = $point;

            $meters = Geo::distanceMeters(
                $anchor->latitude_e7,
                $anchor->longitude_e7,
                $point->latitude_e7,
                $point->longitude_e7,
            );

            // Keep the anchor through short steps and GPS drift. Nearby fixes
            // can then add up to enough displacement to count across uploads.
            if (! $this->isSegmentCountable($seconds, $meters) || $this->isStationaryDrift($anchor, $point, $meters)) {
                continue;
            }

            // When fixes include closely spaced speed readings, use them to
            // limit GPS drift without adding travel inferred from speed alone.
            $distance += (int) round($hasContinuousSpeed ? min($meters, $speedDistance) : $meters);
            $anchor = $point;
            $speedDistance = 0.0;
            $hasContinuousSpeed = true;
        }

        $counts = $this->counts($attendance->id);
        $attendance->forceFill([
            'total_distance_meters' => $distance,
            'accepted_points_count' => $counts['accepted'],
            'rejected_points_count' => $counts['rejected'],
            'last_location_at' => $lastLocationAt,
            'last_processed_point_id' => $anchor?->id,
            'last_processed_recorded_at' => $anchor?->recorded_at,
            'last_processed_latitude_e7' => $anchor?->latitude_e7,
            'last_processed_longitude_e7' => $anchor?->longitude_e7,
            'last_processed_accuracy' => $anchor?->accuracy_meters,
            'distance_needs_recalc' => false,
        ])->save();
    }

    private function isStationaryDrift(LocationPoint $anchor, LocationPoint $point, float $meters): bool
    {
        return $anchor->speed_cm_per_second !== null
            && $point->speed_cm_per_second !== null
            && max($anchor->speed_cm_per_second, $point->speed_cm_per_second) <= 50
            && $meters <= max($anchor->accuracy_meters, $point->accuracy_meters);
    }

    public function markForRecalculation(Attendance $attendance): void
    {
        if (! $attendance->distance_needs_recalc) {
            $attendance->forceFill(['distance_needs_recalc' => true])->save();
        }
    }

    /**
     * Whether a segment should add to travelled distance.
     */
    public function isSegmentCountable(int|float $seconds, float $meters): bool
    {
        $maxGapSeconds = (int) config('tracking.max_distance_gap_seconds', 60);
        $minSegment = (float) config('tracking.min_segment_meters', 8);
        $maxSpeed = (float) config('tracking.max_speed_kmh', 180);

        if ($seconds <= 0 || $seconds > $maxGapSeconds) {
            return false;
        }

        if ($meters < $minSegment) {
            return false;
        }

        $speed = Geo::speedKmh($meters, (float) $seconds);

        return $speed === null || $speed <= $maxSpeed;
    }

    /**
     * @return array{accepted: int, rejected: int}
     */
    private function counts(int $attendanceId): array
    {
        $counts = DB::table('location_points')
            ->where('attendance_id', $attendanceId)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN quality_status = 'accepted' THEN 1 ELSE 0 END), 0) AS accepted,
                 COALESCE(SUM(CASE WHEN quality_status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected"
            )
            ->first();

        return [
            'accepted' => (int) ($counts->accepted ?? 0),
            'rejected' => (int) ($counts->rejected ?? 0),
        ];
    }
}
