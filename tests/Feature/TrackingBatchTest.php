<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeLiveLocation;
use App\Models\LocationPoint;
use App\Models\User;
use App\Services\DistanceCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrackingBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
    }

    public function test_batch_is_idempotent_filters_bad_points_and_updates_distance(): void
    {
        $employee = User::factory()->create();
        $attendance = Attendance::factory()->create([
            'employee_id' => $employee->id,
            'start_client_id' => (string) Str::ulid(),
            'start_time' => now('UTC')->subHours(4),
            'start_device_recorded_at' => now('UTC')->subHours(4),
        ]);

        Sanctum::actingAs($employee);

        $base = now('UTC')->subMinutes(10);
        $points = [
            $this->point(12.9710000, 77.5940000, $base, 8),
            $this->point(12.9720000, 77.5940000, $base->copy()->addMinute(), 8),
            $this->point(12.9730000, 77.5940000, $base->copy()->addMinutes(2), 8),
        ];

        $payload = [
            'start_client_id' => $attendance->start_client_id,
            'batch_id' => (string) Str::ulid(),
            'tracking_state' => 'moving',
            'heartbeat' => true,
            'points' => $points,
        ];

        $response = $this->postJson('/api/v1/employee/tracking/batch', $payload)
            ->assertOk()
            ->assertJsonPath('data.accepted_count', 3)
            ->assertJsonPath('data.duplicate_count', 0);

        $attendance->refresh();
        $this->assertCount(3, $response->json('data.acknowledged_ids'));
        $this->assertSame(3, $attendance->accepted_points_count);
        $this->assertSame(0, $attendance->rejected_points_count);
        $this->assertGreaterThan(190, $attendance->total_distance_meters);
        $this->assertSame('moving', $attendance->tracking_state->value);
        $this->assertNotNull($attendance->last_heartbeat_at);

        $live = EmployeeLiveLocation::find($employee->id);
        $this->assertNotNull($live);
        $this->assertSame(8, $live->accuracy_meters);

        $distanceAfterFirstBatch = $attendance->total_distance_meters;

        // Re-uploading the same batch must not duplicate distance or points.
        $this->postJson('/api/v1/employee/tracking/batch', $payload)
            ->assertOk()
            ->assertJsonPath('data.accepted_count', 0)
            ->assertJsonPath('data.duplicate_count', 3);

        $attendance->refresh();
        $this->assertSame(3, $attendance->accepted_points_count);
        $this->assertSame($distanceAfterFirstBatch, $attendance->total_distance_meters);

        // Poor-accuracy samples are persisted as rejected but never add distance.
        $bad = $this->point(12.9740000, 77.5940000, $base->copy()->addMinutes(3), 120);
        $wrongClock = $this->point(12.9750000, 77.5940000, now('UTC')->addHour(), 8);
        $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $attendance->start_client_id,
            'tracking_state' => 'moving',
            'points' => [$bad, $wrongClock],
        ])->assertOk()
            ->assertJsonPath('data.rejected.0.reason', 'poor_accuracy')
            ->assertJsonPath('data.rejected.1.reason', 'after_attendance')
            ->assertJsonCount(2, 'data.acknowledged_ids');

        $attendance->refresh();
        $this->assertSame(3, $attendance->accepted_points_count);
        $this->assertSame(2, $attendance->rejected_points_count);
        $this->assertSame($distanceAfterFirstBatch, $attendance->total_distance_meters);

        $this->assertDatabaseHas('location_points', [
            'client_point_id' => $bad['client_point_id'],
            'quality_status' => 'rejected',
            'rejection_reason' => 'poor_accuracy',
        ]);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/v1/admin/live-locations')
            ->assertOk()->assertJsonPath('data.0.latitude', 12.973);
        $this->getJson("/api/v1/admin/employees/{$employee->id}/route?date=".$attendance->work_date->toDateString())
            ->assertOk()
            ->assertJsonCount(3, 'data.points')
            ->assertJsonPath('data.points.0.latitude', 12.971)
            ->assertJsonPath('data.points.1.latitude', 12.972)
            ->assertJsonPath('data.points.2.latitude', 12.973);
    }

    public function test_tracking_uploads_write_diagnostics_to_a_separate_daily_log(): void
    {
        $attendance = Attendance::factory()->create();
        $disk = Storage::disk(config('filesystems.default'));
        config(['logging.channels.gps_daily.path' => $disk->path('gps.log')]);
        Sanctum::actingAs($attendance->employee);

        $fix = now('UTC')->subMinute();
        $recovered = $fix->copy()->addSeconds(41);
        $payload = [
            'start_client_id' => $attendance->start_client_id,
            'batch_id' => (string) Str::ulid(),
            'tracking_state' => 'moving',
            'heartbeat' => true,
            'recorder' => [
                'callbacks' => 7,
                'recovery_attempts' => 1,
                'last_problem' => 'gps_timeout',
                'last_problem_at_ms' => $fix->getTimestamp() * 1000,
                'background_location_allowed' => false,
                'private_value' => 'must-never-appear-in-gps-logs',
            ],
            'points' => [
                $this->point(12.9234567, 77.5987654, $fix, 8) + ['motion_activity' => 'vehicle'],
                [...$this->point(12.9234567, 77.5987654, $fix, 50), 'accuracy_meters' => 50.4],
                $this->point(12.9234567, 77.5987654, $recovered, 8) + ['motion_activity' => 'vehicle', 'break_before' => true],
            ],
        ];

        $this->postJson('/api/v1/employee/tracking/batch', $payload)
            ->assertOk()->assertJsonPath('data.accepted_count', 2);

        $files = $disk->files();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^gps-\d{4}-\d{2}-\d{2}\.log$/', $files[0]);
        $log = $disk->get($files[0]);
        $this->assertStringContainsString('tracking.batch_processed', $log);
        $this->assertStringContainsString($payload['batch_id'], $log);
        $this->assertStringContainsString('"accepted_points":2', $log);
        $this->assertStringContainsString('"rejected_by_reason":{"poor_accuracy":1}', $log);
        $this->assertStringContainsString('"accuracy_meters":50.4', $log);
        $this->assertStringContainsString('"last_accepted_fix_at":"'.$recovered->startOfSecond()->toISOString().'"', $log);
        $this->assertStringContainsString('"submitted_fix_gap_count":1', $log);
        $this->assertStringContainsString('"seconds":41', $log);
        $this->assertStringContainsString('"last_problem":"gps_timeout"', $log);
        $this->assertStringContainsString('"background_location_allowed":false', $log);
        $this->assertStringNotContainsString('must-never-appear-in-gps-logs', $log);
        $this->assertStringNotContainsString('12.9234567', $log);
        $this->assertStringNotContainsString('77.5987654', $log);
    }

    public function test_recent_queued_android_fixes_report_a_sync_delay_and_then_restore_live_tracking(): void
    {
        $now = now('UTC')->startOfSecond();
        $this->travelTo($now);
        $attendance = Attendance::factory()->create();
        $employee = $attendance->employee;
        $url = '/api/v1/employee/tracking/batch';
        $payload = [
            'start_client_id' => $attendance->start_client_id,
            'tracking_state' => 'moving',
            'heartbeat' => true,
        ];

        Sanctum::actingAs($employee);
        $this->postJson($url, $payload + [
            'points' => [$this->point(12.971, 77.594, $now->copy()->subSeconds(40), 8) + ['motion_activity' => 'vehicle']],
        ])->assertOk()->assertJsonPath('data.attendance.tracking_state', 'interrupted');

        $this->postJson($url, $payload + [
            'points' => [],
            'recorder' => ['last_saved_fix_at_ms' => $now->copy()->subSecond()->getTimestamp() * 1000],
        ])->assertOk()->assertJsonPath('data.attendance.tracking_state', 'sync_delayed');
        $this->assertSame(1, $attendance->fresh()->accepted_points_count);
        $this->assertSame(0, $attendance->fresh()->total_distance_meters);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/v1/admin/live-locations')->assertOk()
            ->assertJsonPath('data.0.health', 'sync_delayed');
        $this->getJson('/api/v1/admin/dashboard?date='.$attendance->work_date->toDateString())->assertOk()
            ->assertJsonPath('data.working', 1)
            ->assertJsonPath('data.tracking_interrupted', 0);

        Sanctum::actingAs($employee);
        $this->postJson($url, $payload + [
            'points' => [],
            'recorder' => ['last_saved_fix_at_ms' => $now->copy()->addMinute()->getTimestamp() * 1000],
        ])->assertOk()->assertJsonPath('data.attendance.tracking_state', 'interrupted');

        $this->postJson($url, $payload + [
            'points' => [$this->point(12.973, 77.594, $now->copy()->subSecond(), 8) + ['motion_activity' => 'vehicle']],
        ])->assertOk()->assertJsonPath('data.attendance.tracking_state', 'moving');
        $this->assertSame(2, $attendance->fresh()->accepted_points_count);
        $this->assertSame(0, $attendance->fresh()->total_distance_meters);
    }

    public function test_an_unwritable_gps_log_does_not_prevent_sync(): void
    {
        $attendance = Attendance::factory()->create();
        $disk = Storage::disk(config('filesystems.default'));
        $disk->put('blocked', 'This is a file');
        config(['logging.channels.gps_daily.path' => $disk->path('blocked/gps.log')]);
        Sanctum::actingAs($attendance->employee);

        $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $attendance->start_client_id,
            'tracking_state' => 'stationary',
            'heartbeat' => true,
            'points' => [],
        ])->assertOk();

        $this->assertNotNull($attendance->fresh()->last_heartbeat_at);
    }

    public function test_a_check_in_and_late_upload_keep_the_current_shifts_live_pin(): void
    {
        $employee = User::factory()->create();
        $past = Attendance::factory()->completed()->create([
            'employee_id' => $employee->id,
            'work_date' => now('Asia/Kolkata')->subDay()->toDateString(),
            'start_device_recorded_at' => now('UTC')->subDay()->subHours(4),
            'end_device_recorded_at' => now('UTC')->subDay(),
        ]);
        $current = Attendance::factory()->create(['employee_id' => $employee->id]);
        Sanctum::actingAs($employee);

        $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $current->start_client_id,
            'tracking_state' => 'unknown',
            'heartbeat' => true,
            'points' => [],
        ])->assertOk()->assertJsonCount(0, 'data.acknowledged_ids');

        $recorded = now('UTC')->subDay()->subMinute();
        $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $past->start_client_id,
            'tracking_state' => 'moving',
            'points' => [$this->point(12.971, 77.594, $recorded, 8)],
        ])->assertOk()->assertJsonPath('data.accepted_count', 1);

        $this->assertNotNull($current->fresh()->last_heartbeat_at);
        $this->assertSame($current->id, EmployeeLiveLocation::findOrFail($employee->id)->attendance_id);
        $this->assertSame('completed', $past->fresh()->tracking_state->value);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/v1/admin/live-locations')
            ->assertOk()
            ->assertJsonPath('data.0.attendance_id', $current->id)
            ->assertJsonPath('data.0.health', 'waiting_gps');
    }

    public function test_route_pages_keep_their_order_during_an_offline_backfill(): void
    {
        $employee = User::factory()->create();
        $attendance = Attendance::factory()->create(['employee_id' => $employee->id]);
        $base = $attendance->workStartedAt()->addMinute();
        for ($i = 0; $i < 101; $i++) {
            LocationPoint::factory()->create([
                'employee_id' => $employee->id,
                'attendance_id' => $attendance->id,
                'recorded_at' => $base->copy()->addSeconds($i),
            ]);
        }

        Sanctum::actingAs(User::factory()->admin()->create());
        $route = "/api/v1/admin/employees/{$employee->id}/route?per_page=100&date=".$attendance->work_date->toDateString();
        $first = $this->getJson($route)->assertOk()
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonCount(100, 'data.points');
        $snapshot = $first->json('data.meta.through_point_id');

        $backfill = LocationPoint::factory()->create([
            'employee_id' => $employee->id,
            'attendance_id' => $attendance->id,
            'recorded_at' => $base->copy()->subSecond(),
        ]);
        $this->getJson($route.'&page=2&through_point_id='.$snapshot)
            ->assertOk()->assertJsonCount(1, 'data.points')
            ->assertJsonPath('data.points.0.id', $snapshot)
            ->assertJsonPath('data.meta.total_points', 101);

        $this->getJson($route.'&after_point_id='.$snapshot)
            ->assertOk()->assertJsonCount(1, 'data.points')
            ->assertJsonPath('data.points.0.id', $backfill->id)
            ->assertJsonPath('data.meta.total_points', 1)
            ->assertJsonPath('data.meta.route_total_points', 102)
            ->assertJsonPath('data.meta.through_point_id', $backfill->id);
    }

    public function test_short_steps_accumulate_across_uploads_without_counting_idle_drift(): void
    {
        $employee = User::factory()->create();
        $base = now('UTC')->subMinutes(5)->startOfSecond();
        $attendance = Attendance::factory()->create([
            'employee_id' => $employee->id,
            'start_time' => $base,
            'start_device_recorded_at' => $base,
        ]);
        Sanctum::actingAs($employee);

        $payload = ['start_client_id' => $attendance->start_client_id, 'tracking_state' => 'moving'];
        $origin = [...$this->point(12.971, 77.594, $base, 20), 'speed_kmh' => 0];
        $drift = [...$this->point(12.9711, 77.594, $base->copy()->addSeconds(5), 20), 'speed_kmh' => 0];
        $shortStep = $this->point(12.97105, 77.594, $base->copy()->addSeconds(10)->setTimezone('Asia/Kolkata'), 8);
        $nextStep = $this->point(12.9711, 77.594, $base->copy()->addSeconds(15), 8);

        $this->postJson('/api/v1/employee/tracking/batch', [...$payload, 'points' => [$origin, $drift, $shortStep]])
            ->assertOk()
            ->assertJsonPath('data.accepted_count', 3);
        $this->assertSame(0, $attendance->fresh()->total_distance_meters);
        $this->assertDatabaseHas('location_points', [
            'client_point_id' => $shortStep['client_point_id'],
            'recorded_at' => $base->copy()->addSeconds(10)->toDateTimeString(),
        ]);

        $this->postJson('/api/v1/employee/tracking/batch', [...$payload, 'points' => [$nextStep]])->assertOk();
        $this->assertSame(11, $attendance->fresh()->total_distance_meters);
        $this->assertSame(11, app(DistanceCalculationService::class)->recalculate($attendance)->total_distance_meters);
    }

    public function test_dense_speed_samples_limit_gps_drift_across_uploads(): void
    {
        $employee = User::factory()->create();
        $base = now('UTC')->subMinute()->startOfSecond();
        $attendance = Attendance::factory()->create([
            'employee_id' => $employee->id,
            'start_time' => $base,
            'start_device_recorded_at' => $base,
        ]);
        Sanctum::actingAs($employee);

        $payload = ['start_client_id' => $attendance->start_client_id, 'tracking_state' => 'moving'];
        $start = [...$this->point(12.971, 77.594, $base, 4), 'speed_kmh' => 3.6];
        $middle = [...$this->point(12.97105, 77.594, $base->copy()->addSecond(), 4), 'speed_kmh' => 3.6];
        $end = [...$this->point(12.9711, 77.594, $base->copy()->addSeconds(2), 4), 'speed_kmh' => 3.6];

        $this->postJson('/api/v1/employee/tracking/batch', [...$payload, 'points' => [$start, $middle]])->assertOk();
        $this->assertSame(0, $attendance->fresh()->total_distance_meters);
        $this->postJson('/api/v1/employee/tracking/batch', [...$payload, 'points' => [$end]])->assertOk();
        $this->assertSame(2, $attendance->fresh()->total_distance_meters);
        $this->assertSame(3, $attendance->fresh()->accepted_points_count);
        $this->assertSame(2, app(DistanceCalculationService::class)->recalculate($attendance)->total_distance_meters);
    }

    public function test_employee_can_only_upload_to_own_attendance(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $attendance = Attendance::factory()->create(['employee_id' => $owner->id]);

        Sanctum::actingAs($other);

        $this->postJson('/api/v1/employee/tracking/batch', [
            'start_client_id' => $attendance->start_client_id,
            'tracking_state' => 'stationary',
            'points' => [],
        ])->assertNotFound();
    }

    private function point(float $lat, float $lng, $recordedAt, int $accuracy): array
    {
        return [
            'client_point_id' => (string) Str::ulid(),
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy_meters' => $accuracy,
            'speed_kmh' => 5,
            'heading_degrees' => 90,
            'recorded_at' => $recordedAt->toIso8601String(),
        ];
    }
}
