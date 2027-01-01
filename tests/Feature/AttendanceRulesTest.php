<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Shift;
use App\Models\User;
use App\Services\LeaveService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The company's attendance pay rules: short days, a pay cut for late arrivals, and overtime.
 * All off by default. 2 Nov 2026 is a Monday; times are company time (Asia/Kolkata).
 */
class AttendanceRulesTest extends TestCase
{
    use RefreshDatabase;

    private array $ctx;

    private User $tech;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->makeTenant();
        $this->ctx['tenant']->update(['timezone' => 'Asia/Kolkata']);
        $this->tech = $this->makeUser($this->ctx['tenant'], Role::Technician);
        $this->shift = $this->inTenant($this->ctx['tenant'], fn () => Shift::create(['name' => 'General', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10, 'is_default' => true]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, 'Asia/Kolkata'));
    }

    private function workDay(string $date, string $in, ?string $out): void
    {
        $this->at("$date $in");
        $this->forgetGuards()->actingAsUser($this->tech)->postJson('/api/v1/punch', ['type' => 'in', 'source' => 'mobile'])->assertOk();
        if ($out) {
            $this->at("$date $out");
            $this->forgetGuards()->actingAsUser($this->tech)->postJson('/api/v1/punch', ['type' => 'out', 'source' => 'mobile'])->assertOk();
        }
    }

    private function rules(array $attendance)
    {
        return $this->forgetGuards()->actingAsUser($this->ctx['admin'])->putJson('/api/v1/settings/preferences', ['attendance' => $attendance]);
    }

    private function registerDays(): array
    {
        $rows = $this->forgetGuards()->actingAsUser($this->ctx['admin'])->getJson('/api/v1/hr/attendance/register?month=2026-11')->assertOk()->json('data.rows');

        return collect($rows)->firstWhere('user.id', $this->tech->id);
    }

    public function test_rules_are_saved_and_checked(): void
    {
        $this->rules(['half_day_below' => 4, 'absent_below' => 4])->assertStatus(422)->assertJsonValidationErrors('attendance.absent_below');
        $this->rules(['late_cut_days' => 0.7])->assertStatus(422)->assertJsonValidationErrors('attendance.late_cut_days');
        $this->rules(['overtime_rate' => 3])->assertStatus(422)->assertJsonValidationErrors('attendance.overtime_rate');

        $this->rules(['late_count' => 3, 'late_cut_days' => 1, 'half_day_below' => 4.5, 'absent_below' => 2, 'overtime_pay' => true, 'overtime_rate' => 1.5])->assertOk();
        $saved = $this->getJson('/api/v1/settings')->assertOk()->json('data.settings.attendance');
        $this->assertSame(3, $saved['late_count']);
        $this->assertEquals(4.5, $saved['half_day_below']);
        $this->assertTrue($saved['overtime_pay']);
        // Untouched settings keep their values.
        $this->assertSame('off', $saved['geofence']);

        // Switching a rule off again.
        $this->rules(['half_day_below' => null, 'absent_below' => null])->assertOk();
        $this->assertNull($this->getJson('/api/v1/settings')->json('data.settings.attendance.half_day_below'));
    }

    public function test_short_days_become_half_day_or_absent_on_finished_working_days_only(): void
    {
        $this->rules(['half_day_below' => 6, 'absent_below' => 2])->assertOk();
        $this->workDay('2026-11-02', '09:00', '13:00'); // 4h: half day
        $this->workDay('2026-11-03', '09:00', '10:00'); // 1h: absent
        $this->workDay('2026-11-04', '09:00', '18:00'); // full day
        $this->workDay('2026-11-08', '11:00', '12:00'); // Sunday, the weekly off: not judged
        $this->workDay('2026-11-09', '09:00', '10:00'); // judged once the day is over
        $this->at('2026-11-09 12:00');
        $this->assertSame('P', $this->registerDays()['days']['2026-11-09']['code']);

        $this->workDay('2026-11-10', '09:00', null); // forgot to punch out: not a short day
        $this->at('2026-11-12 10:00');
        $row = $this->registerDays();
        $codes = collect($row['days'])->only(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-08', '2026-11-09', '2026-11-10'])->map(fn ($d) => $d['code'])->all();
        $this->assertSame(['2026-11-02' => 'HD', '2026-11-03' => 'A', '2026-11-04' => 'P', '2026-11-08' => 'P', '2026-11-09' => 'A', '2026-11-10' => 'P'], $codes);
        $this->assertTrue($row['days']['2026-11-02']['short_day']);
        $this->assertFalse($row['days']['2026-11-04']['short_day']);
        $this->assertEquals(3.5, $row['summary']['present']);

        // Rules off: the punches decide again.
        $this->rules(['half_day_below' => null, 'absent_below' => null])->assertOk();
        $this->assertSame('P', $this->registerDays()['days']['2026-11-03']['code']);
    }

    public function test_payroll_cuts_pay_for_late_days_and_pays_overtime(): void
    {
        $this->forgetGuards()->actingAsUser($this->ctx['admin'])->putJson("/api/v1/hr/employees/{$this->tech->id}", ['monthly_salary' => 3000000])->assertOk();
        $this->rules(['late_count' => 3, 'late_cut_days' => 0.5, 'overtime_pay' => true, 'overtime_rate' => 1.5, 'overtime_after' => 30, 'overtime_approval' => false])->assertOk();
        foreach (['02', '03', '04', '05'] as $d) {
            $this->workDay("2026-11-$d", '09:30', '18:00'); // 30 min late, four times
        }
        $this->workDay('2026-11-06', '09:00', '19:00'); // 1h extra
        $this->workDay('2026-11-09', '09:00', '18:20'); // 20 min extra: under the 30 min that count

        $this->at('2026-12-05 10:00');
        $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $run = $this->postJson('/api/v1/hr/payroll', ['month' => '2026-11'])->assertCreated()->json('data.id');
        $slip = fn () => collect($this->getJson("/api/v1/hr/payroll/$run")->assertOk()->json('data.payslips'))->firstWhere('user_id', $this->tech->id);
        $lines = collect($slip()['adjustments'])->keyBy('rule');

        // ₹30,000 over 30 days = ₹1,000 a day. 4 late days, every 3 cut half a day: ₹500.
        $this->assertEquals(['name' => 'Late 4 days: 0.5 day pay cut', 'type' => 'deduction', 'amount' => 50000, 'rule' => 'late'], $lines['late']);
        // A 9-hour shift: ₹1,000 ÷ 9 an hour, 1h at 1.5×.
        $this->assertEquals(['name' => 'Overtime 1h 00m at 1.5×', 'type' => 'earning', 'amount' => 16667, 'rule' => 'overtime'], $lines['overtime']);

        // A line typed by hand stays when the draft is worked out again; rule lines follow the rules.
        $typed = [...$slip()['adjustments'], ['name' => 'Festival bonus', 'type' => 'earning', 'amount' => 100000]];
        $this->patchJson("/api/v1/hr/payroll/$run/payslips/{$slip()['id']}", ['adjustments' => $typed])->assertOk();
        $this->rules(['late_count' => 2])->assertOk();
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk();
        $after = collect($slip()['adjustments']);
        $this->assertCount(3, $after);
        $this->assertSame(1, $after->where('name', 'Festival bonus')->count());
        $this->assertSame(100000, $after->firstWhere('rule', 'late')['amount']);

        $this->rules(['late_count' => 0, 'overtime_pay' => false])->assertOk();
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk();
        $this->assertSame(['Festival bonus'], collect($slip()['adjustments'])->pluck('name')->all());
    }

    public function test_working_days_come_from_the_shift_unless_the_person_has_their_own(): void
    {
        $admin = fn () => $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $code = fn (string $date) => $this->registerDays()['days'][$date]['code'];
        $leaveDays = fn () => $this->inTenant($this->ctx['tenant'], fn () => app(LeaveService::class)->countDays($this->tech, '2026-11-02', '2026-11-08', false));
        $this->at('2026-11-10 10:00');

        // A shift without working days set keeps Sunday off.
        $this->assertSame(['2026-11-07' => 'A', '2026-11-08' => 'WO'], ['2026-11-07' => $code('2026-11-07'), '2026-11-08' => $code('2026-11-08')]);

        // Monday to Friday on the shift: Saturday becomes a day off for everyone on it, and leave doesn't count it.
        $admin()->patchJson("/api/v1/master/shifts/{$this->shift->id}", ['weekly_offs' => [6, 7]])->assertOk();
        $this->assertSame('WO', $code('2026-11-07'));
        $this->assertSame('A', $code('2026-11-06'));
        $this->assertEquals(5, $leaveDays());
        $this->assertSame([6, 7], $admin()->getJson('/api/v1/master/lookups')->json('data.shifts.0.weekly_offs'));

        // This person works Saturdays: their own days win. Back to null: the shift's days again.
        $admin()->putJson("/api/v1/hr/employees/{$this->tech->id}", ['weekly_offs' => [7]])->assertOk();
        $this->assertSame('A', $code('2026-11-07'));
        $this->assertEquals(6, $leaveDays());
        $admin()->putJson("/api/v1/hr/employees/{$this->tech->id}", ['weekly_offs' => null])->assertOk();
        $this->assertSame('WO', $code('2026-11-07'));

        // A shift needs at least one working day.
        $admin()->patchJson("/api/v1/master/shifts/{$this->shift->id}", ['weekly_offs' => [1, 2, 3, 4, 5, 6, 7]])->assertStatus(422)->assertJsonValidationErrors('weekly_offs');
    }
}
