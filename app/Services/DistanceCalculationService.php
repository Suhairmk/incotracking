<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\LocationPoint;
use App\Support\Geo;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

    public function recalculate(Attendance $attendance, bool $onlyIfPending = false): Attendance
    {
        $lock = Cache::lock("attendance:distance:{$attendance->id}", 120);
        $lock->block(30);

        try {
            $attendance->refresh();
            if (! $onlyIfPending || $attendance->distance_needs_recalc) {
                $this->updateDistance($attendance, true);
            }

            return $attendance->refresh();
        } finally {
            $lock->release();
        }
    }

    private function updateDistance(Attendance $attendance, bool $recalculate): void
    {
        $values = $this->measure($attendance, $recalculate);
        if ($recalculate && ! $attendance->isActive()) {
            $hasMatching = config('tracking.osrm_url') !== '' && $values['tracking_analysis']['vehicle_meters'] > 0;
            $values['tracking_analysis']['revision'] = (string) Str::ulid();
            $values['tracking_analysis']['road_match_status'] = $hasMatching ? 'pending' : 'not_available';
            $values['road_match_due_at'] = $hasMatching ? now('UTC') : null;
        }
        $dirty = $attendance->forceFill($values)->getDirty();
        if ($dirty === []) {
            return;
        }

        if (Attendance::query()->whereKey($attendance->id)
            ->where('tracking_input_version', $attendance->tracking_input_version)
            ->update($dirty) === 0) {
            $this->markForRecalculation($attendance);
        } elseif ($recalculate) {
            $analysis = $values['tracking_analysis'];
            Log::channel('gps')->info('tracking.distance_recalculated', [
                'employee_id' => $attendance->employee_id,
                'attendance_id' => $attendance->id,
                'shift_started_at' => $attendance->workStartedAt()->toISOString(),
                'shift_ended_at' => $attendance->workEndedAt()?->toISOString(),
                'gps_distance_meters' => $attendance->recordedGpsDistanceMeters(),
                'coverage_percent' => $analysis['coverage_percent'],
                'interruption_count' => $analysis['interruption_count'],
                'interruptions' => array_slice($analysis['interruptions'], 0, 20),
                'road_match_status' => $analysis['road_match_status'] ?? null,
            ]);
        }
    }

    public function measure(Attendance $attendance, bool $recalculate, ?RoadMatchingService $matcher = null): array
    {
        $endedAt = $attendance->workEndedAt();
        $points = LocationPoint::query()
            ->where('attendance_id', $attendance->id)
            ->accepted()
            ->where('recorded_at', '>=', $attendance->workStartedAt()->format('Y-m-d H:i:s.v'))
            ->when($endedAt !== null, fn ($query) => $query->where('recorded_at', '<=', $endedAt->format('Y-m-d H:i:s.v')));

        $distance = $recalculate ? 0.0 : (float) ($attendance->gps_distance_precise ?? $attendance->total_distance_meters);
        $lastLocationAt = $recalculate ? null : $attendance->last_location_at;
        $summary = $recalculate ? new RouteCoverage($attendance) : null;
        $pauseWindows = RouteCoverage::pauseWindows($attendance);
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
        $hasUniformActivity = true;
        foreach ($points->orderBy('recorded_at')->orderBy('id')->cursor() as $point) {
            $pointTime = (float) $point->recorded_at->format('U.u');
            foreach ($pauseWindows as [$start, $end]) {
                if ($pointTime >= $start && $pointTime < $end) {
                    continue 2;
                }
            }
            $lastLocationAt = $lastLocationAt?->gt($point->recorded_at) ? $lastLocationAt : $point->recorded_at;

            $seconds = $anchor?->recorded_at->diffInSeconds($point->recorded_at, false);
            $sampleSeconds = $previous?->recorded_at->diffInSeconds($point->recorded_at, false);
            $gapLimit = $point->motion_activity === null
                ? $maxGapSeconds
                : min($maxGapSeconds, (int) config('tracking.native_gap_seconds', 25));
            $paused = false;
            if ($previous !== null) {
                foreach ($pauseWindows as [$start, $end]) {
                    if ((float) $previous->recorded_at->format('U.u') < $end && $pointTime >= $start) {
                        $paused = true;
                        break;
                    }
                }
            }
            if ($seconds === null || $point->break_before || $paused || $sampleSeconds > $gapLimit) {
                $summary?->fix($point, false);
                $matcher?->flush();
                $anchor = $point;
                $previous = $point;
                $speedDistance = 0.0;
                $hasContinuousSpeed = true;
                $hasUniformActivity = true;

                continue;
            }

            if ($sampleSeconds <= 0) {
                continue;
            }
            $hop = Geo::distanceMeters($previous->latitude_e7, $previous->longitude_e7, $point->latitude_e7, $point->longitude_e7);
            if (Geo::speedKmh($hop, (float) $sampleSeconds) > (float) config('tracking.max_speed_kmh', 180)) {
                continue;
            }
            $summary?->fix($point, true);
            $hasUniformActivity = $hasUniformActivity && $anchor->motion_activity === $point->motion_activity;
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
            $activity = $hasUniformActivity ? $point->motion_activity : null;
            if ($activity === 'stationary') {
                $anchor = $point;
                $speedDistance = 0.0;
                $hasContinuousSpeed = true;
                $matcher?->flush();

                continue;
            }
            $accuracy = max($anchor->accuracy_meters, $point->accuracy_meters);
            $targetMinimum = in_array($activity, ['walking', 'vehicle'], true) && $accuracy <= 15
                ? max(3.0, $accuracy * 0.42)
                : null;
            if (! $this->isSegmentCountable($seconds, $meters, $targetMinimum) || $this->isStationaryDrift($anchor, $point, $meters)) {
                if ($seconds > $maxGapSeconds) {
                    $anchor = $point;
                    $speedDistance = 0.0;
                    $hasContinuousSpeed = true;
                    $hasUniformActivity = true;
                    $matcher?->flush();
                }

                continue;
            }

            // When fixes include closely spaced speed readings, use them to
            // limit GPS drift without adding travel inferred from speed alone.
            $edgeMeters = $hasContinuousSpeed ? min($meters, $speedDistance) : $meters;
            $distance += $edgeMeters;
            $summary?->segment($activity, $edgeMeters);
            $matcher?->segment($activity, $anchor, $point, $edgeMeters);
            $anchor = $point;
            $speedDistance = 0.0;
            $hasContinuousSpeed = true;
            $hasUniformActivity = true;
        }

        $counts = $this->counts($attendance->id);
        $values = [
            'total_distance_meters' => (int) round($distance),
            'gps_distance_precise' => $distance,
            'accepted_points_count' => $counts['accepted'],
            'rejected_points_count' => $counts['rejected'],
            'last_location_at' => $lastLocationAt,
            'last_processed_point_id' => $anchor?->id,
            'last_processed_recorded_at' => $anchor?->recorded_at,
            'last_processed_latitude_e7' => $anchor?->latitude_e7,
            'last_processed_longitude_e7' => $anchor?->longitude_e7,
            'last_processed_accuracy' => $anchor?->accuracy_meters,
            'distance_needs_recalc' => false,
        ];
        if ($summary !== null) {
            $values['tracking_analysis'] = $summary->finish($distance, $counts['mocked']);
        }

        return $values;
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
        Attendance::query()->whereKey($attendance->id)
            ->where('distance_needs_recalc', false)
            ->update(['distance_needs_recalc' => true]);
    }

    /**
     * Whether a segment should add to travelled distance.
     */
    public function isSegmentCountable(int|float $seconds, float $meters, ?float $minimum = null): bool
    {
        $maxGapSeconds = (int) config('tracking.max_distance_gap_seconds', 60);
        $minSegment = $minimum ?? (float) config('tracking.min_segment_meters', 8);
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
     * @return array{accepted: int, rejected: int, mocked: int}
     */
    private function counts(int $attendanceId): array
    {
        $counts = DB::table('location_points')
            ->where('attendance_id', $attendanceId)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN quality_status = 'accepted' THEN 1 ELSE 0 END), 0) AS accepted,
                 COALESCE(SUM(CASE WHEN quality_status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected,
                 COALESCE(SUM(CASE WHEN rejection_reason = 'mock_location' THEN 1 ELSE 0 END), 0) AS mocked"
            )
            ->first();

        return [
            'accepted' => (int) ($counts->accepted ?? 0),
            'rejected' => (int) ($counts->rejected ?? 0),
            'mocked' => (int) ($counts->mocked ?? 0),
        ];
    }
}
