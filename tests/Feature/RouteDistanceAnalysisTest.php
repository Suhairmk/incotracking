<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use App\Services\DistanceCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RouteDistanceAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_reliable_matching_replaces_each_recorded_edge_once_across_batches(): void
    {
        config(['tracking.osrm_url' => 'https://osrm.example.test']);
        Http::preventStrayRequests();
        Http::fake(['osrm.example.test/*' => fn (Request $request) => Http::response($this->matching($request))]);
        $start = CarbonImmutable::now('UTC')->subMinutes(8)->startOfSecond();
        $shift = $this->completedShift($start, 84);
        $points = [];
        for ($index = 0; $index <= 82; $index++) {
            $points[] = $this->point($start->addSeconds($index + 1), 10 + $index * 0.0001);
        }
        $this->upload($shift, array_slice($points, 0, 42));
        $this->upload($shift, array_slice($points, 42));
        $shift = app(DistanceCalculationService::class)->recalculate($shift);

        $this->artisan('tracking:finalize-routes')->assertSuccessful();
        $shift->refresh();
        $summary = $shift->tracking_analysis;
        $this->assertSame('complete', $summary['road_match_status']);
        $this->assertSame(82, $summary['estimated_segment_count']);
        $this->assertCount(2, $summary['estimated_sections']);
        $this->assertSame(0, $summary['fallback_gps_meters']);
        $this->assertSame(984, $summary['matched_meters']);
        $this->assertSame(984, $shift->total_distance_meters);
        $this->assertEqualsWithDelta(912, $summary['gps_meters'], 2);

        $this->postJson("/api/v1/employee/attendance/{$shift->id}/odometer", [
            'start_odometer_km' => 100,
            'odometer_km' => 103,
        ])->assertSuccessful()->assertJsonPath('data.gps_distance_meters', $summary['gps_meters']);
        $this->assertSame(984, $shift->refresh()->total_distance_meters);

        $this->upload($shift, array_slice($points, 42))->assertJsonPath('data.duplicate_count', 41);
        $this->artisan('tracking:finalize-routes')->assertSuccessful();
        $this->assertSame(984, $shift->refresh()->total_distance_meters);
        Http::assertSentCount(2);
    }

    public function test_mock_fixes_and_missing_intervals_add_no_distance_and_unreliable_matches_fall_back(): void
    {
        config(['tracking.osrm_url' => 'https://osrm.example.test']);
        Http::preventStrayRequests();
        Http::fake(['osrm.example.test/*' => fn (Request $request) => Http::response($this->matching($request, 0.3))]);
        $start = CarbonImmutable::now('UTC')->subMinutes(8)->startOfSecond();
        $shift = $this->completedShift($start, 120);
        $points = [
            ...array_map(fn (int $step): array => $this->point($start->addSeconds($step + 1), 10 + $step * 0.00015), range(0, 5)),
            $this->point($start->addSeconds(35), 10.02) + ['is_mock' => true],
            $this->point($start->addSeconds(100), 10.1) + ['break_before' => true],
            $this->point($start->addSeconds(101), 10.10015),
        ];
        $this->upload($shift, $points)->assertJsonPath('data.rejected.0.reason', 'mock_location');
        $shift = app(DistanceCalculationService::class)->recalculate($shift);
        $this->artisan('tracking:finalize-routes')->assertSuccessful();

        $summary = $shift->refresh()->tracking_analysis;
        $this->assertSame(0, $summary['matched_meters']);
        $this->assertSame('fallback', $summary['road_match_status']);
        $this->assertSame(1, $summary['mock_rejections']);
        $this->assertSame(1, $summary['interruption_count']);
        $this->assertLessThan(10, $summary['coverage_percent']);
        $this->assertEqualsWithDelta(100, $shift->total_distance_meters, 3);
        $this->assertSame($summary['gps_meters'], $shift->total_distance_meters);
    }

    public function test_native_points_only_measure_authorized_work_and_stationary_drift_adds_no_distance(): void
    {
        $start = CarbonImmutable::now('UTC')->subMinutes(8)->startOfSecond();
        $shift = $this->completedShift($start, 150);
        $shift->forceFill(['tracking_pause_windows' => [
            [$start->addSeconds(60)->toISOString(), $start->addSeconds(100)->toISOString()],
        ]])->save();
        $points = [
            $this->point($start->subSeconds(4), 10),
            array_replace($this->point($start->addSecond(), 10), ['motion_activity' => 'stationary']),
            array_replace($this->point($start->addSeconds(11), 10.00022), ['motion_activity' => 'stationary']),
            $this->point($start->addSeconds(70), 10.005),
            $this->point($start->addSeconds(152), 10.01),
        ];

        $this->upload($shift, $points)
            ->assertJsonPath('data.accepted_count', 2)
            ->assertJsonPath('data.rejected.0.reason', 'before_attendance')
            ->assertJsonPath('data.rejected.1.reason', 'during_pause')
            ->assertJsonPath('data.rejected.2.reason', 'after_attendance');
        $shift = app(DistanceCalculationService::class)->recalculate($shift);

        $this->assertSame(0, $shift->total_distance_meters);
        $this->assertSame(10, $shift->tracking_analysis['covered_seconds']);
        $this->assertSame(110, $shift->tracking_analysis['working_seconds']);
    }

    private function completedShift(CarbonImmutable $start, int $seconds): Attendance
    {
        $employee = User::factory()->create();
        Sanctum::actingAs($employee);

        return Attendance::factory()->completed()->for($employee, 'employee')->create([
            'start_time' => $start,
            'start_device_recorded_at' => $start,
            'end_time' => $start->addSeconds($seconds),
            'end_device_recorded_at' => $start->addSeconds($seconds),
        ]);
    }

    private function upload(Attendance $shift, array $points): TestResponse
    {
        return $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $shift->start_client_id,
            'tracking_state' => 'moving',
            'points' => $points,
        ])->assertOk();
    }

    private function point(CarbonImmutable $at, float $latitude): array
    {
        return [
            'client_point_id' => (string) Str::ulid(),
            'latitude' => $latitude,
            'longitude' => 76,
            'accuracy_meters' => 6,
            'motion_activity' => 'vehicle',
            'recorded_at' => $at->toISOString(),
        ];
    }

    private function matching(Request $request, float $confidence = 0.99): array
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $coordinates = explode(';', urldecode(basename($path)));
        $tracepoints = [];
        foreach ($coordinates as $index => $coordinate) {
            $tracepoints[] = [
                'location' => array_map('floatval', explode(',', $coordinate)),
                'matchings_index' => 0,
                'waypoint_index' => $index,
            ];
        }

        return [
            'code' => 'Ok',
            'tracepoints' => $tracepoints,
            'matchings' => [['confidence' => $confidence, 'legs' => array_fill(0, count($coordinates) - 1, ['distance' => 12])]],
        ];
    }
}
