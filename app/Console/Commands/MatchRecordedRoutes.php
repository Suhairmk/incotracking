<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Services\DistanceCalculationService;
use App\Services\RoadMatchingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MatchRecordedRoutes extends Command
{
    protected $signature = 'tracking:finalize-routes';

    protected $description = 'Catch up pending GPS distance calculations and apply reliable road matches';

    public function handle(DistanceCalculationService $distance): int
    {
        Attendance::query()->where('distance_needs_recalc', true)
            ->orderBy('id')->limit(5)->get()
            ->each(fn (Attendance $shift) => $distance->recalculate($shift, onlyIfPending: true));

        if (config('tracking.osrm_url') === '') {
            return self::SUCCESS;
        }
        $shift = Attendance::query()->where('distance_needs_recalc', false)
            ->where('road_match_due_at', '<=', now('UTC'))->orderBy('road_match_due_at')->first();
        if ($shift !== null) {
            Cache::lock("attendance:road-match:{$shift->id}", 100)->get(function () use ($shift, $distance): void {
                $this->match($shift->refresh(), $distance);
            });
        }

        return self::SUCCESS;
    }

    private function match(Attendance $shift, DistanceCalculationService $distance): void
    {
        $analysis = $shift->tracking_analysis;
        if ($shift->isActive() || $shift->distance_needs_recalc || $shift->road_match_due_at === null
            || $shift->road_match_due_at->isFuture() || ! isset($analysis['revision'])) {
            return;
        }

        $matcher = new RoadMatchingService($analysis['revision']);
        $distance->measure($shift, true, $matcher);
        $matches = $matcher->finish();

        $logContext = DB::transaction(function () use ($shift, $matcher, $matches, $analysis): ?array {
            $current = Attendance::query()->lockForUpdate()->findOrFail($shift->id);
            if ($current->distance_needs_recalc
                || $current->tracking_input_version !== $shift->tracking_input_version
                || ($current->tracking_analysis['revision'] ?? null) !== $analysis['revision']) {
                return null;
            }
            $attempt = (int) ($analysis['road_match_attempt'] ?? 0);
            if ($matcher->unavailable && $attempt < 3) {
                $analysis['road_match_attempt'] = $attempt + 1;
                $analysis['road_match_status'] = 'retrying';
                $current->forceFill([
                    'tracking_analysis' => $analysis,
                    'road_match_due_at' => now('UTC')->addMinutes([2, 10, 30][$attempt]),
                ])->save();

                return ['road_match_status' => 'retrying', 'attempt' => $attempt + 1];
            }
            if ($matches['pending'] && ! $matcher->unavailable) {
                $current->forceFill(['road_match_due_at' => now('UTC')->addMinute()])->save();

                return null;
            }

            $fallback = max(0, (float) $current->gps_distance_precise - $matches['replaced_meters']);
            $analysis['matched_meters'] = (int) round($matches['matched_meters']);
            $analysis['fallback_gps_meters'] = (int) round($fallback);
            $analysis['estimated_segment_count'] = $matches['estimated_segment_count'];
            $analysis['estimated_sections'] = $matches['estimated_sections'];
            $analysis['road_match_status'] = $matcher->unavailable
                ? 'unavailable'
                : ($matches['estimated_segment_count'] > 0 ? 'complete' : 'fallback');
            $current->forceFill([
                'total_distance_meters' => (int) round($fallback + $matches['matched_meters']),
                'tracking_analysis' => $analysis,
                'road_match_due_at' => null,
            ])->save();

            return [
                'road_match_status' => $analysis['road_match_status'],
                'gps_distance_meters' => $current->recordedGpsDistanceMeters(),
                'matched_meters' => $analysis['matched_meters'],
                'fallback_gps_meters' => $analysis['fallback_gps_meters'],
                'total_distance_meters' => $current->total_distance_meters,
            ];
        }, 3);

        if ($logContext !== null) {
            Log::channel('gps')->info('tracking.road_match', $logContext + [
                'employee_id' => $shift->employee_id,
                'attendance_id' => $shift->id,
            ]);
        }
    }
}
