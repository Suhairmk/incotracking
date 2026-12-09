<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\LocationPoint;
use Carbon\CarbonImmutable;

class RouteCoverage
{
    private float $lastFix;

    private float $covered = 0;

    private int $gapCount = 0;

    private array $gaps = [];

    private array $distance = ['vehicle' => 0, 'walking' => 0, 'unknown' => 0];

    private array $pauses;

    public function __construct(private readonly Attendance $attendance)
    {
        $this->lastFix = self::epoch($attendance->workStartedAt());
        $this->pauses = self::pauseWindows($attendance);
    }

    public static function pauseWindows(Attendance $attendance): array
    {
        $windows = $attendance->tracking_pause_windows ?? [];
        if ($attendance->isPaused()) {
            $windows[] = [($attendance->paused_device_recorded_at ?? $attendance->paused_at)->toISOString(), now('UTC')->toISOString()];
        }

        return array_map(fn (array $window): array => [
            self::epoch(CarbonImmutable::parse($window[0])),
            self::epoch(CarbonImmutable::parse($window[1])),
        ], $windows);
    }

    private static function epoch(\DateTimeInterface $time): float
    {
        return (float) $time->format('U.u');
    }

    public function fix(LocationPoint $point, bool $continuous): void
    {
        $time = self::epoch($point->recorded_at);
        $this->span($time, $continuous, $point->break_before);
    }

    public function segment(?string $activity, int|float $meters): void
    {
        $key = in_array($activity, ['vehicle', 'walking'], true) ? $activity : 'unknown';
        $this->distance[$key] += $meters;
    }

    public function finish(int|float $meters, int $mockCount): array
    {
        $end = self::epoch($this->attendance->workEndedAt() ?? now('UTC'));
        $start = self::epoch($this->attendance->workStartedAt());
        $this->span($end, false);
        $working = $this->workingSpan($start, $end);

        return [
            'gps_meters' => (int) round($meters),
            'matched_meters' => 0,
            'estimated_segment_count' => 0,
            'fallback_gps_meters' => (int) round($meters),
            'vehicle_meters' => (int) round($this->distance['vehicle']),
            'walking_meters' => (int) round($this->distance['walking']),
            'unclassified_meters' => (int) round($this->distance['unknown']),
            'covered_seconds' => (int) floor($this->covered),
            'working_seconds' => (int) floor($working),
            'coverage_percent' => $working > 0 ? round(min(100, $this->covered / $working * 100), 1) : null,
            'interruption_count' => $this->gapCount,
            'interruptions' => $this->gaps,
            'mock_rejections' => $mockCount,
        ];
    }

    private function span(float $end, bool $continuous, bool $reset = false): void
    {
        if ($end <= $this->lastFix) {
            return;
        }
        $seconds = $this->workingSpan($this->lastFix, $end);
        if ($continuous) {
            $this->covered += $seconds;
        } elseif ($seconds >= ($reset ? 1 : (int) config('tracking.native_gap_seconds', 25))) {
            $this->gapCount++;
            if (count($this->gaps) < 300) {
                $this->gaps[] = [
                    'from' => gmdate('c', (int) $this->lastFix),
                    'to' => gmdate('c', (int) $end),
                    'seconds' => (int) floor($seconds),
                    'reason' => $reset ? 'recorder_restart_or_fix_loss' : 'no_valid_gps',
                ];
            }
        }
        $this->lastFix = $end;
    }

    private function workingSpan(float $start, float $end): float
    {
        $seconds = $end - $start;
        foreach ($this->pauses as [$pauseStart, $pauseEnd]) {
            $seconds -= max(0, min($end, $pauseEnd) - max($start, $pauseStart));
        }

        return max(0, $seconds);
    }
}
