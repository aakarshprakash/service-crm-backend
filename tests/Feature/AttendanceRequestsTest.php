<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PunchLog;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Punch corrections, forgotten punch outs, overtime approval, punching in on days off, and staff whose attendance
 * isn't tracked. 2 Nov 2026 is a Monday, 8 Nov a Sunday; times are company time (Asia/Kolkata), shift 09:00–18:00.
 */
class AttendanceRequestsTest extends TestCase
{
    use RefreshDatabase;

    private array $ctx;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->makeTenant();
        $this->ctx['tenant']->update(['timezone' => 'Asia/Kolkata']);
        $this->tech = $this->makeUser($this->ctx['tenant'], Role::Technician);
        $this->inTenant($this->ctx['tenant'], fn () => Shift::create(['name' => 'General', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10, 'is_default' => true]));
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

    private function punch(User $user, string $type)
    {
        return $this->forgetGuards()->actingAsUser($user)->postJson('/api/v1/punch', ['type' => $type, 'source' => 'mobile']);
    }

    private function workDay(string $date, string $in, string $out): void
    {
        $this->at("$date $in");
        $this->punch($this->tech, 'in')->assertOk();
        $this->at("$date $out");
        $this->punch($this->tech, 'out')->assertOk();
    }

    private function rules(array $attendance): void
    {
        $this->forgetGuards()->actingAsUser($this->ctx['admin'])->putJson('/api/v1/settings/preferences', ['attendance' => $attendance])->assertOk();
    }

    private function day(string $date): array
    {
        $rows = $this->forgetGuards()->actingAsUser($this->ctx['admin'])->getJson('/api/v1/hr/attendance/register?month='.substr($date, 0, 7))->assertOk()->json('data.rows');

        return collect($rows)->firstWhere('user.id', $this->tech->id)['days'][$date];
    }

    public function test_punching_in_on_a_day_off_can_be_blocked_with_technicians_let_through(): void
    {
        $office = $this->makeUser($this->ctx['tenant'], Role::Coordinator);
        $this->rules(['off_day_punch' => 'block']);

        $this->at('2026-11-08 10:00'); // Sunday
        $this->punch($office, 'in')->assertStatus(422)->assertJsonValidationErrors('type');
        $this->punch($this->tech, 'in')->assertOk(); // technicians are let through by default
        $this->punch($this->tech, 'out')->assertOk();

        $this->rules(['off_day_technicians' => false]);
        $this->punch($this->tech, 'in')->assertStatus(422);

        $this->at('2026-11-09 09:00'); // Monday
        $this->punch($office, 'in')->assertOk();
    }

    public function test_a_forgotten_punch_out_counts_to_shift_end_until_corrected(): void
    {
        $this->at('2026-11-02 09:00');
        $this->punch($this->tech, 'in')->assertOk();
        // The 22:00 automatic punch out.
        $this->inTenant($this->ctx['tenant'], fn () => tap(new PunchLog(['user_id' => $this->tech->id, 'type' => 'out', 'source' => 'auto', 'shift_name' => 'General', 'shift_start' => '09:00', 'shift_end' => '18:00', 'shift_grace' => 10]), function ($p) {
            $p->created_at = Carbon::parse('2026-11-02 22:00', 'Asia/Kolkata')->utc();
            $p->save();
        }));
        $this->tech->forceFill(['punch_status' => 'out'])->save();

        $this->at('2026-11-03 10:00');
        $day = $this->day('2026-11-02');
        $this->assertTrue($day['auto_out']);
        $this->assertSame(540, $day['minutes']);
        $this->assertSame(0, $day['extra_minutes']);

        // The technician asks for the real times; the office approves.
        $ask = fn (array $body) => $this->forgetGuards()->actingAsUser($this->tech)->postJson('/api/v1/my/punch-corrections', $body + ['date' => '2026-11-02', 'reason' => 'forgot_out']);
        $ask(['in_time' => '09:00', 'out_time' => '08:00'])->assertStatus(422)->assertJsonValidationErrors('out_time');
        $id = $ask(['in_time' => '09:00', 'out_time' => '19:00'])->assertCreated()->json('data.id');
        $ask(['in_time' => '09:00', 'out_time' => '19:00'])->assertStatus(422); // one waiting request a day

        $this->forgetGuards()->actingAsUser($this->tech)->patchJson("/api/v1/hr/punch-corrections/$id", ['status' => 'approved'])->assertForbidden();
        $this->forgetGuards()->actingAsUser($this->ctx['admin'])->patchJson("/api/v1/hr/punch-corrections/$id", ['status' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->patchJson("/api/v1/hr/punch-corrections/$id", ['status' => 'approved'])->assertOk();

        $day = $this->day('2026-11-02');
        $this->assertTrue($day['corrected']);
        $this->assertFalse($day['auto_out']);
        $this->assertSame(['09:00', '19:00', 600, 60], [$day['in'], $day['out'], $day['minutes'], $day['extra_minutes']]);
    }

    public function test_overtime_and_day_off_work_are_paid_only_once_approved(): void
    {
        $this->forgetGuards()->actingAsUser($this->ctx['admin'])->putJson("/api/v1/hr/employees/{$this->tech->id}", ['monthly_salary' => 2700000])->assertOk();
        $this->rules(['overtime_pay' => true, 'overtime_rate' => 1, 'overtime_after' => 30]);
        $this->workDay('2026-11-02', '08:00', '19:00'); // in an hour early (not overtime), out an hour late
        $this->workDay('2026-11-08', '10:00', '13:00'); // Sunday: 3h

        $this->at('2026-12-02 10:00');
        $this->forgetGuards()->actingAsUser($this->ctx['admin']);
        $list = $this->getJson('/api/v1/hr/overtime?month=2026-11')->assertOk()->json('data.days');
        $this->assertSame([['2026-11-02', 60, false, 'waiting'], ['2026-11-08', 180, true, 'waiting']], collect($list)->map(fn ($d) => [$d['date'], $d['extra_minutes'], $d['off_day'], $d['status']])->all());
        $this->getJson('/api/v1/hr/attendance-waiting?month=2026-11')->assertOk()->assertJsonPath('data.overtime', 2);

        $run = $this->postJson('/api/v1/hr/payroll', ['month' => '2026-11'])->assertCreated()->json('data.id');
        $lines = fn () => collect(collect($this->getJson("/api/v1/hr/payroll/$run")->json('data.payslips'))->firstWhere('user_id', $this->tech->id)['adjustments']);
        $this->assertCount(0, $lines());

        $this->postJson('/api/v1/hr/overtime/decide', ['status' => 'approved', 'days' => [['user_id' => $this->tech->id, 'date' => '2026-11-02'], ['user_id' => $this->tech->id, 'date' => '2026-11-08']]])->assertOk();
        $this->postJson('/api/v1/hr/overtime/decide', ['status' => 'rejected', 'days' => [['user_id' => $this->tech->id, 'date' => '2026-11-08']]])->assertOk();
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk();
        // ₹27,000 over 30 days = ₹900 a day, ₹100 an hour on a 9-hour shift: 1h approved, the Sunday rejected.
        $this->assertEquals([['name' => 'Overtime 1h 00m', 'type' => 'earning', 'amount' => 10000, 'rule' => 'overtime']], $lines()->all());

        $this->postJson('/api/v1/hr/overtime/decide', ['status' => 'approved', 'days' => [['user_id' => $this->tech->id, 'date' => '2026-11-08']]])->assertOk();
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk();
        $this->assertSame(40000, $lines()->first()['amount']);
    }

    public function test_staff_whose_attendance_is_not_tracked_are_paid_without_punches(): void
    {
        $this->forgetGuards()->actingAsUser($this->ctx['admin'])->putJson("/api/v1/hr/employees/{$this->tech->id}", ['monthly_salary' => 3000000, 'track_attendance' => false])->assertOk();
        $this->at('2026-11-12 10:00');
        $this->assertSame('P', $this->day('2026-11-03')['code']);
        $this->assertSame('WO', $this->day('2026-11-08')['code']);
    }
}
