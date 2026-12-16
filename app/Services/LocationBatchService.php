<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\LocationQuality;
use App\Enums\TrackingState;
use App\Jobs\RecalculateAttendanceDistance;
use App\Models\Attendance;
use App\Models\EmployeeLiveLocation;
use App\Models\LocationPoint;
use App\Support\Geo;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LocationBatchService
{
    public function __construct(
        private readonly DistanceCalculationService $distance,
        private readonly ActivityLogger $logger,
    ) {}

    /**
     * Persist a batch, acknowledge each record and update summaries.
     *
     * @param  array<int, array<string, mixed>>  $points
     * @param  array<string, int|bool|string>  $recorder
     * @return array<string, mixed>
     */
    public function ingest(
        Attendance $attendance,
        array $points,
        TrackingState $state,
        ?string $batchId = null,
        bool $heartbeat = false,
        array $recorder = [],
    ): array {
        $now = CarbonImmutable::now('UTC');
        $receivedAt = $now;
        $employeeId = $attendance->employee_id;
        $reportedState = $state->value;
        $previousState = $attendance->tracking_state?->value;
        $previousFixAt = $attendance->last_location_at;
        $previousHeartbeatAt = $attendance->last_heartbeat_at;
        $distanceBefore = $attendance->recordedGpsDistanceMeters();

        $unique = [];
        foreach ($points as $point) {
            $unique[Str::upper((string) $point['client_point_id'])] = $point;
        }

        $existingIds = DB::table('location_points')
            ->where('employee_id', $employeeId)
            ->whereIn('client_point_id', array_keys($unique))
            ->pluck('client_point_id')
            ->map(fn ($id) => Str::upper((string) $id))
            ->all();

        $existingLookup = array_fill_keys($existingIds, true);
        $rows = [];
        $rejectedPreview = [];
        $newAcceptedTimes = [];

        $earliest = $attendance->workStartedAt()->copy()->subMinutes(10);
        $latest = $attendance->status === AttendanceStatus::Completed
            ? ($attendance->workEndedAt() ?? $now)->copy()->addMinutes(10)
            : $now->addMinutes(5);
        $pauseWindows = RouteCoverage::pauseWindows($attendance);

        foreach ($unique as $clientId => $point) {
            if (isset($existingLookup[$clientId])) {
                continue;
            }

            $recordedAt = CarbonImmutable::parse($point['recorded_at'], 'UTC')->utc();
            $reportedAccuracy = (float) $point['accuracy_meters'];
            $accuracy = (int) round($reportedAccuracy);
            $speedKmh = isset($point['speed_kmh']) ? (float) $point['speed_kmh'] : null;
            $native = isset($point['motion_activity']);
            $sampleEarliest = $native ? $attendance->workStartedAt() : $earliest;
            $sampleLatest = $native ? ($attendance->workEndedAt() ?? $latest) : $latest;

            $reason = null;

            if (! empty($point['is_mock'])) {
                $reason = 'mock_location';
            } elseif ($reportedAccuracy <= 0 || $reportedAccuracy > (float) config('tracking.max_accepted_accuracy_meters', 50)) {
                $reason = 'poor_accuracy';
            } elseif ($speedKmh !== null && $speedKmh > (float) config('tracking.max_speed_kmh', 180)) {
                $reason = 'impossible_speed';
            } elseif ($recordedAt->lessThan($sampleEarliest)) {
                $reason = 'before_attendance';
            } elseif ($recordedAt->greaterThan($sampleLatest)) {
                $reason = 'after_attendance';
            } elseif ($recordedAt->lessThan($now->subDays((int) config('tracking.history_max_days', 30)))) {
                $reason = 'too_old';
            }
            if ($reason === null && $native) {
                $fixTime = (float) $recordedAt->format('U.u');
                foreach ($pauseWindows as [$start, $end]) {
                    if ($fixTime >= $start && $fixTime < $end) {
                        $reason = 'during_pause';
                        break;
                    }
                }
            }

            $quality = $reason === null
                ? LocationQuality::Accepted
                : LocationQuality::Rejected;

            if ($reason !== null) {
                $rejectedPreview[] = ['client_point_id' => $clientId, 'reason' => $reason];
            } else {
                $newAcceptedTimes[$clientId] = $recordedAt;
            }

            $rows[] = [
                'employee_id' => $employeeId,
                'attendance_id' => $attendance->id,
                'client_point_id' => $clientId,
                'latitude_e7' => Geo::toE7((float) $point['latitude']),
                'longitude_e7' => Geo::toE7((float) $point['longitude']),
                'accuracy_meters' => max(0, min(65535, $accuracy)),
                'speed_cm_per_second' => $speedKmh === null
                    ? null
                    : max(0, min(65535, (int) round($speedKmh * 100_000 / 3600))),
                'heading_degrees' => isset($point['heading_degrees'])
                    ? ((int) round((float) $point['heading_degrees']) % 360 + 360) % 360
                    : null,
                'recorded_at' => $recordedAt->format('Y-m-d H:i:s.v'),
                'received_at' => $receivedAt,
                'quality_status' => $quality->value,
                'rejection_reason' => $reason,
                'motion_activity' => $point['motion_activity'] ?? null,
                'break_before' => ! empty($point['break_before']),
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::transaction(function () use ($rows, $attendance): void {
                $current = Attendance::query()->lockForUpdate()->findOrFail($attendance->id);
                $inserted = 0;
                foreach (array_chunk($rows, 250) as $chunk) {
                    $inserted += DB::table('location_points')->insertOrIgnore($chunk);
                }
                if ($inserted > 0) {
                    $current->increment('tracking_input_version', 1, $current->isActive() ? [] : [
                        'distance_needs_recalc' => true,
                    ]);
                }
            }, 3);
        }

        $persistedIds = DB::table('location_points')
            ->where('employee_id', $employeeId)
            ->whereIn('client_point_id', array_keys($unique))
            ->pluck('client_point_id')
            ->map(fn ($id) => Str::upper((string) $id))
            ->all();

        $acknowledged = array_values(array_intersect(array_keys($unique), $persistedIds));
        $newIds = array_values(array_diff($acknowledged, $existingIds));
        $duplicateCount = count($existingIds);
        $newAccepted = empty($newIds) ? 0 : LocationPoint::query()
            ->where('employee_id', $employeeId)
            ->whereIn('client_point_id', $newIds)
            ->where('quality_status', LocationQuality::Accepted->value)
            ->count();

        $latestAccepted = LocationPoint::query()
            ->where('attendance_id', $attendance->id)
            ->where('quality_status', LocationQuality::Accepted->value)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->first();

        $freshAfter = $now->subSeconds((int) config('tracking.native_gap_seconds', 25));
        $lastFixAt = $latestAccepted?->recorded_at ?? $attendance->workStartedAt();
        $staleFix = $heartbeat && ($latestAccepted?->motion_activity !== null || isset($recorder['started_at']))
            && $lastFixAt->lt($freshAfter);
        $localFixAt = isset($recorder['last_saved_fix_at'])
            ? CarbonImmutable::parse($recorder['last_saved_fix_at']) : null;
        $localFixIsRecent = $localFixAt !== null && $localFixAt->gte($freshAfter)
            && $localFixAt->gte($attendance->workStartedAt()) && $localFixAt->lte($now->addSeconds(5));
        if ($staleFix) {
            // A recent fix still in the device queue is evidence of recording,
            // but can never contribute to the server route until it is uploaded.
            $state = $state !== TrackingState::Interrupted && $localFixIsRecent
                ? TrackingState::SyncDelayed : TrackingState::Interrupted;
        }

        DB::transaction(function () use ($attendance, $state, $now, $latestAccepted): void {
            $current = Attendance::query()->lockForUpdate()->findOrFail($attendance->id);
            if ($current->isActive() && ! $current->isPaused()) {
                $heartbeatAt = $current->last_heartbeat_at;
                if ($heartbeatAt === null || $now->gte($heartbeatAt)) {
                    $this->updateHeartbeat($current, $state, $now);
                    $this->updateLiveLocation($current, $state, $now, $latestAccepted);
                }
            }
        }, 3);
        $attendance->refresh();

        $this->refreshTimestampSummary($attendance, $latestAccepted);

        $cursorAt = $attendance->last_processed_recorded_at;
        $minNewAccepted = $newAcceptedTimes ? min($newAcceptedTimes) : null;
        $hasLatePoints = $cursorAt !== null
            && $minNewAccepted !== null
            && $minNewAccepted->lessThan($cursorAt);

        if ($attendance->status === AttendanceStatus::Completed && $newIds !== []) {
            $this->distance->markForRecalculation($attendance);
            RecalculateAttendanceDistance::dispatch($attendance->id)->afterResponse();
        } elseif ($hasLatePoints) {
            $this->distance->markForRecalculation($attendance);
            RecalculateAttendanceDistance::dispatch($attendance->id)->afterResponse();
        } elseif ($attendance->isActive() && $points !== []) {
            $this->distance->processIncremental($attendance);
        }

        $attendance->refresh();

        Log::channel('gps')->info('tracking.batch_processed', [
            'employee_id' => $employeeId,
            'attendance_id' => $attendance->id,
            'batch_id' => $batchId ? Str::upper($batchId) : null,
            'received_at' => $receivedAt->toISOString(),
            'heartbeat' => $heartbeat,
            'upload_type' => $points === [] ? 'heartbeat_only' : 'gps_points',
            'reported_state' => $reportedState,
            'previous_tracking_state' => $previousState,
            'tracking_state' => $attendance->tracking_state?->value,
            'heartbeat_fix_is_stale' => $staleFix,
            'phone_has_recent_saved_fix' => $localFixIsRecent,
            'shift_status' => $attendance->status->value,
            'shift_paused' => $attendance->isPaused(),
            'seconds_since_previous_heartbeat' => $previousHeartbeatAt === null ? null : round($previousHeartbeatAt->diffInSeconds($now, false), 3),
            'received_points' => count($points),
            'acknowledged_points' => count($acknowledged),
            'accepted_points' => $newAccepted,
            'duplicate_points' => $duplicateCount,
            'rejected_by_reason' => array_count_values(array_column($rejectedPreview, 'reason')),
            'first_new_valid_fix_at' => $minNewAccepted?->toISOString(),
            'last_new_valid_fix_at' => $newAcceptedTimes ? max($newAcceptedTimes)->toISOString() : null,
            'last_accepted_fix_at' => $latestAccepted?->recorded_at->toISOString(),
            'latest_fix_age_seconds' => $latestAccepted === null ? null : round($latestAccepted->recorded_at->diffInSeconds($now, false), 3),
            'last_heartbeat_at' => $attendance->last_heartbeat_at?->toISOString(),
            'late_points' => $hasLatePoints,
            'recalculation_pending' => $attendance->distance_needs_recalc,
            'gps_distance_meters' => $attendance->recordedGpsDistanceMeters(),
            'gps_distance_change_meters' => $attendance->recordedGpsDistanceMeters() - $distanceBefore,
            'fix_details' => $this->describeFixes($rows, $unique, $newAcceptedTimes, $previousFixAt, $pauseWindows),
            ...($recorder === [] ? [] : ['android_recorder' => $recorder]),
        ]);

        if ($newAccepted > 0) {
            $this->logger->log('tracking.batch', null, $attendance, [
                'batch_id' => $batchId ? Str::upper($batchId) : null,
                'points' => count($unique),
                'accepted' => $newAccepted,
                'heartbeat' => $heartbeat,
            ]);
        }

        return [
            'acknowledged_ids' => $acknowledged,
            'duplicate_count' => $duplicateCount,
            'rejected' => $rejectedPreview,
            'accepted_count' => $newAccepted,
            'server_time' => $now,
            'batch_id' => $batchId ? Str::upper($batchId) : null,
            'attendance' => $attendance,
        ];
    }

    /**
     * Describe quality and timing without copying coordinates into the file.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<string, mixed>>  $submittedPoints
     * @param  array<string, CarbonImmutable>  $acceptedTimes
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     * @return array<string, mixed>
     */
    private function describeFixes(array $rows, array $submittedPoints, array $acceptedTimes, ?CarbonInterface $previousFix, array $pauseWindows): array
    {
        usort($rows, fn (array $left, array $right): int => $left['recorded_at'] <=> $right['recorded_at']);
        $activityCounts = [];
        $rejectedExamples = [];
        $gaps = [];
        $gapCount = 0;
        $longest = null;
        $previous = $previousFix;
        foreach ($rows as $row) {
            $recordedAt = $acceptedTimes[$row['client_point_id']] ?? null;
            if ($recordedAt === null) {
                if (count($rejectedExamples) < 5) {
                    $submitted = $submittedPoints[$row['client_point_id']];
                    $rejectedExamples[] = [
                        'recorded_at_utc' => $row['recorded_at'],
                        'reason' => $row['rejection_reason'],
                        'accuracy_meters' => (float) $submitted['accuracy_meters'],
                        'speed_kmh' => isset($submitted['speed_kmh']) ? (float) $submitted['speed_kmh'] : null,
                    ];
                }

                continue;
            }

            $activity = $row['motion_activity'] ?? 'legacy';
            $activityCounts[$activity] = ($activityCounts[$activity] ?? 0) + 1;
            $limit = (int) config('tracking.max_distance_gap_seconds', 60);
            if ($row['motion_activity'] !== null) {
                $limit = min($limit, (int) config('tracking.native_gap_seconds', 25));
            }
            $seconds = $previous?->diffInSeconds($recordedAt, false);
            if ($seconds > 0) {
                $longest = max($longest ?? 0, $seconds);
            }
            if ($row['break_before'] || $seconds > $limit) {
                $gapCount++;
                if (count($gaps) < 10) {
                    $from = $seconds > 0 ? $previous : null;
                    $overlapsPause = false;
                    foreach ($pauseWindows as [$start, $end]) {
                        if ($from !== null && (float) $from->format('U.u') < $end && (float) $recordedAt->format('U.u') > $start) {
                            $overlapsPause = true;
                            break;
                        }
                    }
                    $gaps[] = [
                        'from' => $from?->toISOString(),
                        'to' => $recordedAt->toISOString(),
                        'seconds' => $from === null ? null : round($seconds, 3),
                        'join_limit_seconds' => $limit,
                        'recorder_break_before' => $row['break_before'],
                        'overlaps_work_pause' => $overlapsPause,
                    ];
                }
            }
            $previous = $recordedAt;
        }

        return [
            'new_valid_fixes_by_activity' => $activityCounts,
            'longest_fix_interval_seconds' => $longest === null ? null : round($longest, 3),
            'submitted_fix_gap_count' => $gapCount,
            'submitted_fix_gaps' => $gaps,
            'rejected_examples' => $rejectedExamples,
        ];
    }

    private function updateHeartbeat(Attendance $attendance, TrackingState $state, CarbonImmutable $now): void
    {
        $attendance->forceFill([
            'last_heartbeat_at' => $now,
            'tracking_state' => $state,
        ])->save();
    }

    private function updateLiveLocation(
        Attendance $attendance,
        TrackingState $state,
        CarbonImmutable $now,
        ?LocationPoint $latestAccepted,
    ): void {
        $existing = EmployeeLiveLocation::find($attendance->employee_id);

        $payload = [
            'attendance_id' => $attendance->id,
            'last_received_at' => $now,
            'last_heartbeat_at' => $now,
            'tracking_state' => $state->value,
            'updated_at' => $now,
        ];

        $sameSession = $existing?->attendance_id === $attendance->id;
        if ($latestAccepted && (
            ! $sameSession || ! $existing->last_recorded_at
            || $latestAccepted->recorded_at->greaterThanOrEqualTo($existing->last_recorded_at)
        )) {
            $payload += [
                'latitude_e7' => $latestAccepted->latitude_e7,
                'longitude_e7' => $latestAccepted->longitude_e7,
                'accuracy_meters' => $latestAccepted->accuracy_meters,
                'speed_cm_per_second' => $latestAccepted->speed_cm_per_second,
                'last_recorded_at' => $latestAccepted->recorded_at,
            ];
        } elseif (! $sameSession) {
            $payload += [
                'latitude_e7' => $attendance->start_latitude_e7,
                'longitude_e7' => $attendance->start_longitude_e7,
                'accuracy_meters' => $attendance->start_accuracy,
                'speed_cm_per_second' => null,
                'last_recorded_at' => $attendance->start_time,
            ];
        }

        EmployeeLiveLocation::updateOrCreate(
            ['employee_id' => $attendance->employee_id],
            $payload
        );
    }

    private function refreshTimestampSummary(Attendance $attendance, ?LocationPoint $latest): void
    {
        if ($latest && (! $attendance->last_location_at || $latest->recorded_at->gt($attendance->last_location_at))) {
            $attendance->forceFill(['last_location_at' => $latest->recorded_at])->save();
        }
    }
}
