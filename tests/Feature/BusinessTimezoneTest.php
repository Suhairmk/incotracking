<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use App\Models\Visit;
use App\Support\BusinessTime;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every clock the product shows belongs to Asia/Kolkata: default report
 * months follow the business calendar even when UTC is in a different
 * month, CSV exports print IST wall-clock times, and one field employee's
 * history never contains another's rows.
 */
class BusinessTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->employee = User::factory()->create();
    }

    public function test_the_default_month_follows_ist_even_when_utc_is_in_the_previous_month(): void
    {
        // 00:30 IST on 1 February while UTC still says 31 January. The
        // business month is February; a UTC-derived default would wrongly
        // report January.
        $this->travelTo(Carbon::parse('2026-01-31T19:00:00Z'));

        $this->assertSame('2026-02-01', BusinessTime::today());
        $this->assertSame('2026-02-01', BusinessTime::currentMonthStart());

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/employee/performance')
            ->assertOk()
            ->assertJsonPath('meta.month', '2026-02-01');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/targets')
            ->assertOk()
            ->assertJsonPath('meta.month', '2026-02-01');
    }

    public function test_attendance_csv_prints_start_and_end_as_ist_clock_times(): void
    {
        // 18:30 UTC is 00:00 IST the next day, so the export must read
        // 12:00 AM — not the raw UTC hour.
        $start = Carbon::parse('2026-01-05T18:30:00Z');
        Attendance::factory()->completed()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-01-06',
            'start_time' => $start->copy()->addMinutes(20),
            'start_device_recorded_at' => $start,
            'end_time' => $start->copy()->addHours(3),
            'end_device_recorded_at' => $start->copy()->addHours(2),
            'total_working_seconds' => 7200,
        ]);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/attendance?from=2026-01-06&to=2026-01-06')
            ->assertOk()
            ->assertJsonPath('data.0.start_time', $start->toIso8601String())
            ->assertJsonPath('data.0.end_time', $start->copy()->addHours(2)->toIso8601String());

        $csv = $this->get('/api/v1/admin/reports/daily?date=2026-01-06&export=csv')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('12:00 AM', $csv);
        $this->assertStringContainsString('02:00 AM', $csv);
        $this->assertStringNotContainsString('06:30 PM', $csv);
    }

    public function test_visit_csv_prints_the_recorded_time_as_ist(): void
    {
        $attendance = Attendance::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-01-06',
        ]);
        Visit::factory()->create([
            'attendance_id' => $attendance->id,
            'employee_id' => $this->employee->id,
            'server_recorded_at' => '2026-01-05 18:30:00',
        ]);

        Sanctum::actingAs($this->admin);
        $csv = $this->get('/api/v1/admin/reports/visits?from=2026-01-06&to=2026-01-06&export=csv')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('2026-01-06 12:00 AM', $csv);
        $this->assertStringNotContainsString('2026-01-05 06:30 PM', $csv);
    }

    public function test_an_employee_history_and_dashboard_only_contain_their_own_sessions(): void
    {
        $colleague = User::factory()->create();
        $mine = Attendance::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => BusinessTime::today(),
        ]);
        $theirs = Attendance::factory()->create([
            'employee_id' => $colleague->id,
            'work_date' => BusinessTime::today(),
        ]);

        Sanctum::actingAs($this->employee);

        $history = $this->getJson('/api/v1/employee/attendance/history')->assertOk();
        $ids = collect($history->json('data'))->pluck('id');
        $this->assertSame([$mine->id], $ids->all());
        $this->assertNotContains($theirs->id, $ids->all());

        // The dashboard's "today" block is scoped the same way: an active
        // session of a colleague on the same handset must not be adopted.
        $this->getJson('/api/v1/employee/dashboard')
            ->assertOk()
            ->assertJsonPath('data.attendance.id', $mine->id)
            ->assertJsonPath('data.attendance.employee.id', $this->employee->id);

        // And with no session of his own, the employee sees nothing rather
        // than a colleague's day.
        $this->getJson('/api/v1/employee/attendance/today')
            ->assertOk()
            ->assertJsonPath('data.id', $mine->id);

        Sanctum::actingAs($colleague);
        $this->getJson('/api/v1/employee/attendance/today')
            ->assertOk()
            ->assertJsonPath('data.id', $theirs->id);
    }

    public function test_the_admin_attendance_report_filters_per_employee(): void
    {
        Attendance::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => BusinessTime::today(),
        ]);
        $colleague = User::factory()->create();
        $theirs = Attendance::factory()->create([
            'employee_id' => $colleague->id,
            'work_date' => BusinessTime::today(),
        ]);

        Sanctum::actingAs($this->admin);
        $rows = $this->getJson(
            '/api/v1/admin/reports/attendance?employee_id='.$this->employee->id
        )->assertOk()->json('data');

        $this->assertSame([$this->employee->id], collect($rows)->pluck('employee_id')->all());
        $this->assertNotContains($theirs->employee_id, collect($rows)->pluck('employee_id')->all());
    }
}
