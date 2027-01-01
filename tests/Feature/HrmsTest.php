<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\EmployeeProfile;
use App\Models\Expense;
use App\Models\PunchLog;
use App\Models\SalaryAdvance;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CashCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HrmsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $hr;

    private User $tech;

    private string $month;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->hr = $this->makeUser($this->tenant, Role::HrExecutive);
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
        $this->month = CarbonImmutable::now($this->tenant->timezone)->subMonthNoOverflow()->format('Y-m');
    }

    private function as(User $user): static
    {
        return $this->forgetGuards()->actingAsUser($user);
    }

    private function salary(int $basic, array $components = [], ?string $from = null)
    {
        return $this->as($this->hr)->putJson("/api/v1/hr/employees/{$this->tech->id}/salary", ['basic_salary' => $basic, 'components' => $components, 'effective_from' => $from ?? $this->month]);
    }

    /** A payroll draft for last month with nobody losing pay, returned as [run, the technician's slip]. */
    private function draft(): array
    {
        $run = $this->as($this->hr)->postJson('/api/v1/hr/payroll', ['month' => $this->month])->assertCreated()->json('data');
        $slip = $this->slip($run['id']);
        $this->adjust($run['id'], $slip['id'], ['lop_days' => 0])->assertOk();

        return [$run['id'], $this->slip($run['id'])];
    }

    private function slip(int $runId): array
    {
        return collect($this->getJson("/api/v1/hr/payroll/$runId")->assertOk()->json('data.payslips'))->firstWhere('user_id', $this->tech->id);
    }

    private function adjust(int $run, int $slip, array $data)
    {
        return $this->patchJson("/api/v1/hr/payroll/$run/payslips/$slip", $data);
    }

    private function today(): string
    {
        return CarbonImmutable::now($this->tenant->timezone)->toDateString();
    }

    private function paidAdvance(int $amount, int $months): int
    {
        // Entered by the office: paid at once.
        return $this->as($this->hr)->postJson('/api/v1/hr/salary-advances', ['user_id' => $this->tech->id, 'amount' => $amount, 'months' => $months, 'recover_from' => $this->month])
            ->assertCreated()->assertJsonPath('data.status', 'paid')->json('data.id');
    }

    public function test_salary_is_basic_plus_allowances_and_percentages_are_worked_out(): void
    {
        $this->salary(1500000, [
            ['name' => 'HRA', 'type' => 'earning', 'calc' => 'percent_basic', 'percent' => 40],
            ['name' => 'Travel', 'type' => 'earning', 'calc' => 'fixed', 'amount' => 100000],
            ['name' => 'PF', 'type' => 'deduction', 'calc' => 'percent_basic', 'percent' => 12],
            ['name' => 'ESI', 'type' => 'deduction', 'calc' => 'percent_gross', 'percent' => 0.75],
        ])->assertOk()->assertJsonPath('data.profile.monthly_salary', 2200000)->assertJsonPath('data.profile.components.0.amount', 600000)
            ->assertJsonPath('data.profile.components.2.amount', 180000)->assertJsonPath('data.profile.components.3.amount', 16500);

        $this->salary(1500000, [['name' => 'HRA', 'type' => 'earning', 'calc' => 'percent_gross', 'percent' => 40]])->assertStatus(422);
        $this->salary(1500000, [['name' => 'A', 'type' => 'earning', 'amount' => 1], ['name' => 'a', 'type' => 'earning', 'amount' => 1]])->assertStatus(422);
        $this->salary(100000, [['name' => 'Fine', 'type' => 'deduction', 'amount' => 200000]])->assertStatus(422);

        [, $slip] = $this->draft();
        $this->assertSame(2200000, $slip['gross']);
        $this->assertSame('Basic salary', $slip['earnings'][0]['name']);
        $this->assertSame(2200000, array_sum(array_column($slip['earnings'], 'amount')));
        $this->assertSame(2200000 - 180000 - 16500, $slip['net_pay']);
    }

    public function test_a_raise_does_not_change_earlier_months_and_a_planned_one_waits(): void
    {
        $this->salary(1000000)->assertOk();
        $this->salary(1200000, [], CarbonImmutable::now($this->tenant->timezone)->format('Y-m'))->assertOk()->assertJsonPath('data.profile.monthly_salary', 1200000);
        $next = $this->salary(1500000, [], CarbonImmutable::now($this->tenant->timezone)->addMonthNoOverflow()->format('Y-m'))->assertOk()
            ->assertJsonPath('data.profile.monthly_salary', 1200000)->json('data.revisions.0');
        $this->assertFalse($next['applied']);

        [, $slip] = $this->draft();
        $this->assertSame(1000000, $slip['gross']);

        $this->deleteJson("/api/v1/hr/employees/{$this->tech->id}/salary/{$next['id']}")->assertOk();
        // Nobody but an admin sets their own pay.
        $this->as($this->hr)->putJson("/api/v1/hr/employees/{$this->hr->id}/salary", ['basic_salary' => 9000000, 'components' => [], 'effective_from' => $this->month])->assertStatus(422);
        $this->as($this->tech)->getJson("/api/v1/hr/employees/{$this->tech->id}")->assertForbidden();
    }

    public function test_a_salary_set_the_old_way_keeps_past_months_when_it_changes(): void
    {
        $url = "/api/v1/hr/employees/{$this->tech->id}";
        $this->as($this->hr)->putJson($url, ['monthly_salary' => 1000000, 'designation' => 'Technician'])->assertOk();
        $this->inTenant($this->tenant, fn () => \App\Models\SalaryRevision::query()->delete()); // as saved by an older version
        $this->putJson($url, ['monthly_salary' => 1300000])->assertOk()->assertJsonPath('data.monthly_salary', 1300000)->assertJsonPath('data.designation', 'Technician');
        [, $slip] = $this->draft();
        $this->assertSame(1000000, $slip['gross']);
        // Saving details without a salary leaves the salary alone.
        $this->putJson($url, ['designation' => 'Senior technician', 'pan' => 'abcde1234f'])->assertOk()->assertJsonPath('data.monthly_salary', 1300000)->assertJsonPath('data.pan', 'ABCDE1234F');
        $this->putJson($url, ['pan' => '123'])->assertStatus(422)->assertJsonValidationErrors('pan');
    }

    public function test_advance_is_requested_approved_paid_and_taken_back_from_salaries(): void
    {
        $this->salary(2000000)->assertOk();
        $this->as($this->tech)->postJson('/api/v1/my/salary-advances', ['amount' => 500000])->assertStatus(422);
        $id = $this->postJson('/api/v1/my/salary-advances', ['amount' => 500000, 'reason' => 'School fees', 'months' => 2])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/my/salary-advances', ['amount' => 100000, 'reason' => 'More'])->assertStatus(422); // one at a time
        $this->getJson('/api/v1/hr/salary-advances')->assertForbidden();

        $this->as($this->hr)->postJson("/api/v1/hr/salary-advances/$id/pay", ['payment_method' => 'cash', 'paid_on' => $this->today()])->assertStatus(422); // not approved
        $this->patchJson("/api/v1/hr/salary-advances/$id", ['status' => 'rejected'])->assertStatus(422); // needs a reason
        // Approving hands the money over: it is paid, today, by the method chosen.
        $this->patchJson("/api/v1/hr/salary-advances/$id", ['status' => 'approved', 'amount' => 400000, 'months' => 2, 'recover_from' => $this->month, 'payment_method' => 'upi', 'reference_no' => 'UPI-7'])
            ->assertOk()->assertJsonPath('data.monthly_amount', 200000)->assertJsonPath('data.status', 'paid')->assertJsonPath('data.paid_on', $this->today())->assertJsonPath('data.payment_method', 'upi');
        $this->postJson("/api/v1/hr/salary-advances/$id/pay", ['payment_method' => 'cash', 'paid_on' => $this->today()])->assertStatus(422); // already paid

        // In the books, but not job money: the technician hands over nothing less.
        $expense = $this->inTenant($this->tenant, fn () => Expense::where('user_id', $this->tech->id)->firstOrFail());
        $this->assertSame(400000, $expense->amount);
        $this->assertSame([$this->today(), 'upi', 'UPI-7'], [$expense->expense_date->toDateString(), $expense->payment_method, $expense->reference_no]);
        // And in the daily register on the day it was approved.
        $register = $this->as($this->admin)->getJson('/api/v1/books/register?from='.$this->today().'&to='.$this->today())->assertOk()->json('data.days.0');
        $this->assertSame(400000, $register['totals']['bank_out']);
        $this->as($this->hr);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => app(CashCloseService::class)->cashInHand($this->tech->fresh())));
        $this->as($this->admin)->deleteJson("/api/v1/expenses/{$expense->id}")->assertStatus(422);

        [$run, $slip] = $this->draft();
        $this->assertSame(200000, $slip['advance_recovery']);
        $this->assertSame(1800000, $slip['net_pay']);
        $this->as($this->tech)->getJson('/api/v1/my/salary-advances')->assertOk()->assertJsonPath('meta.outstanding', 400000); // a draft doesn't count yet
        $this->as($this->hr)->deleteJson("/api/v1/hr/salary-advances/$id/pay")->assertStatus(422); // on a draft

        $this->postJson("/api/v1/hr/payroll/$run/finalize")->assertOk();
        $this->getJson("/api/v1/hr/salary-advances?id=$id")->assertJsonPath('data.0.outstanding', 200000);
        $this->postJson("/api/v1/hr/payroll/$run/reopen")->assertOk();
        $this->getJson("/api/v1/hr/salary-advances?id=$id")->assertJsonPath('data.0.outstanding', 400000);
        // The office takes it all this month.
        $this->adjust($run, $slip['id'], ['advance_recovery' => 500000])->assertStatus(422);
        $this->adjust($run, $slip['id'], ['advance_recovery' => 400000])->assertOk()->assertJsonPath('data.net_pay', 1600000);
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk();
        $this->assertSame(400000, $this->slip($run)['advance_recovery']);
        $this->postJson("/api/v1/hr/payroll/$run/finalize")->assertOk();
        $this->getJson("/api/v1/hr/salary-advances?id=$id")->assertJsonPath('data.0.status', 'closed');

        $this->postJson("/api/v1/hr/payroll/$run/pay", ['payment_method' => 'bank_transfer', 'paid_on' => $this->today()])->assertOk();
        $this->assertSame(2000000, (int) $this->inTenant($this->tenant, fn () => Expense::where('user_id', $this->tech->id)->sum('amount'))); // advance + lower salary
        $this->postJson("/api/v1/hr/payroll/$run/reopen")->assertStatus(422);
        $this->deleteJson("/api/v1/hr/payroll/$run/pay")->assertOk();
        $this->assertSame(400000, (int) $this->inTenant($this->tenant, fn () => Expense::where('user_id', $this->tech->id)->sum('amount')));
    }

    public function test_paying_back_changing_the_plan_and_undoing_an_advance(): void
    {
        $this->salary(2000000)->assertOk();
        $id = $this->paidAdvance(300000, 3);
        $this->putJson("/api/v1/hr/salary-advances/$id/plan", ['monthly_amount' => 150000, 'recover_from' => $this->month])->assertOk()->assertJsonPath('data.months', 2);
        $this->postJson("/api/v1/hr/salary-advances/$id/repay", ['amount' => 400000, 'payment_method' => 'cash', 'paid_on' => $this->today()])->assertStatus(422);
        $this->postJson("/api/v1/hr/salary-advances/$id/repay", ['amount' => 250000, 'payment_method' => 'cash', 'paid_on' => $this->today()])->assertOk()->assertJsonPath('data.outstanding', 50000);
        [, $slip] = $this->draft();
        $this->assertSame(50000, $slip['advance_recovery']); // only what is left

        $second = $this->paidAdvance(100000, 1);
        $this->deleteJson("/api/v1/hr/salary-advances/$second/pay")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->patchJson("/api/v1/hr/salary-advances/$second", ['status' => 'rejected', 'note' => 'Not needed'])->assertOk();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Expense::where('user_id', $this->tech->id)->count()));
        // HR can't decide their own, the admin can.
        $own = $this->as($this->hr)->postJson('/api/v1/my/salary-advances', ['amount' => 100000, 'reason' => 'Rent'])->assertCreated()->json('data.id');
        $approve = ['status' => 'approved', 'amount' => 100000, 'months' => 1, 'recover_from' => $this->month];
        $this->patchJson("/api/v1/hr/salary-advances/$own", $approve)->assertStatus(422);
        // An app from before this change sends no method: paid in cash.
        $this->as($this->admin)->patchJson("/api/v1/hr/salary-advances/$own", $approve)->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payment_method', 'cash');
    }

    /** Approved before approving paid at once: the data step pays each in cash on the day it was approved. */
    public function test_advances_approved_but_never_paid_are_paid_on_their_approval_day(): void
    {
        $old = $this->inTenant($this->tenant, fn () => \App\Models\SalaryAdvance::create([
            'user_id' => $this->tech->id, 'requested_amount' => 300000, 'amount' => 300000, 'months' => 1, 'monthly_amount' => 300000,
            'recover_from' => $this->month, 'status' => 'approved', 'requested_by' => $this->tech->id, 'decided_by' => $this->hr->id, 'decided_at' => now()->subDays(3),
        ]));
        $migration = require database_path('migrations/2027_01_01_000100_pay_approved_salary_advances.php');
        $migration->up();
        $migration->up(); // runs once per advance

        $old->refresh();
        $day = now($this->tenant->timezone)->subDays(3)->toDateString();
        $this->assertSame(['paid', $day, 'cash'], [$old->status, $old->paid_on->toDateString(), $old->payment_method]);
        $this->assertSame([[$day, 300000]], $this->inTenant($this->tenant, fn () => Expense::where('user_id', $this->tech->id)->get()->map(fn ($e) => [$e->expense_date->toDateString(), $e->amount])->all()));
    }

    public function test_payslip_adjustments_stay_when_the_draft_is_worked_out_again(): void
    {
        $this->salary(1000000)->assertOk();
        $this->paidAdvance(900000, 1);
        [$run, $slip] = $this->draft();
        $this->assertSame(900000, $slip['advance_recovery']);
        $lines = [['name' => 'Diwali bonus', 'type' => 'earning', 'amount' => 50000], ['name' => 'Uniform', 'type' => 'deduction', 'amount' => 200000]];
        // The advance gives way so that the pay never goes below nothing.
        $this->adjust($run, $slip['id'], ['adjustments' => $lines, 'note' => 'Checked'])->assertOk()->assertJsonPath('data.advance_recovery', 850000)->assertJsonPath('data.net_pay', 0);
        $this->adjust($run, $slip['id'], ['adjustments' => [['name' => 'Fine', 'type' => 'deduction', 'amount' => 5000000]]])->assertStatus(422);

        $late = $this->makeUser($this->tenant, Role::Technician);
        $this->salary(1100000)->assertOk();
        $this->as($this->hr)->putJson("/api/v1/hr/employees/{$late->id}/salary", ['basic_salary' => 700000, 'components' => [], 'effective_from' => $this->month])->assertOk();
        $data = $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertOk()->json('data');
        $this->assertCount(2, $data['payslips']);
        $slip = $this->slip($run);
        $this->assertSame([1100000, 50000, 200000, 900000, 50000, 'Checked', 0.0], [$slip['gross'], $slip['bonus'], $slip['other_deduction'], $slip['advance_recovery'], $slip['net_pay'], $slip['note'], (float) $slip['lop_days']]);
        $this->assertSame('Diwali bonus', $slip['adjustments'][0]['name']);

        $data = $this->postJson("/api/v1/hr/payroll/$run/leave-out", ['user_id' => $late->id, 'out' => true])->assertOk()->json('data');
        $this->assertCount(1, $data['payslips']);
        $this->assertContains(['user_id' => $late->id, 'name' => $late->name, 'reason' => 'left_out'], $data['missing']);
        $this->assertCount(1, $this->postJson("/api/v1/hr/payroll/$run/recalculate")->json('data.payslips'));
        $this->assertCount(2, $this->postJson("/api/v1/hr/payroll/$run/leave-out", ['user_id' => $late->id, 'out' => false])->json('data.payslips'));
        $this->postJson("/api/v1/hr/payroll/$run/finalize")->assertOk();
        $this->postJson("/api/v1/hr/payroll/$run/recalculate")->assertStatus(422);
        $this->get("/api/v1/hr/payslips/{$slip['id']}/pdf")->assertOk();
        // The bonus typed on an older screen still works.
        $this->postJson("/api/v1/hr/payroll/$run/reopen")->assertOk();
        $this->adjust($run, $slip['id'], ['bonus' => 70000])->assertOk()->assertJsonPath('data.bonus', 70000)->assertJsonPath('data.other_deduction', 200000);
    }

    public function test_onboarding_documents_and_exit(): void
    {
        Storage::fake('private');
        $url = "/api/v1/hr/employees/{$this->tech->id}";
        $done = fn (array $list, string $key) => collect($list)->firstWhere('key', $key)['done'];
        $this->as($this->hr)->postJson("$url/stage", ['action' => 'onboard'])->assertOk()->assertJsonPath('data.profile.stage', 'onboarding');
        $this->postJson("$url/stage", ['action' => 'activate'])->assertStatus(422); // no joining date

        $this->postJson("$url/documents", ['type' => 'aadhaar', 'file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')])->assertStatus(422);
        $doc = $this->postJson("$url/documents", ['type' => 'aadhaar', 'file' => UploadedFile::fake()->image('aadhaar.jpg')])->assertCreated()->assertJsonMissingPath('data.path')->json('data.id');
        $this->get("$url/documents/$doc")->assertOk()->assertDownload('aadhaar.jpg');
        $this->as($this->tech)->getJson("$url/documents/$doc")->assertForbidden();
        ['admin' => $stranger] = $this->makeTenant('other');
        $this->as($stranger)->getJson("$url/documents/$doc")->assertNotFound();

        $list = $this->as($this->hr)->postJson("$url/checklist", ['key' => 'tools', 'done' => true])->assertOk()->json('data');
        $this->assertTrue($done($list, 'tools') && $done($list, 'id_proof'));
        $this->assertFalse($done($list, 'bank'));
        $this->postJson("$url/stage", ['action' => 'activate', 'date_of_joining' => $this->month.'-01'])->assertOk()->assertJsonPath('data.profile.stage', 'active');

        // Leaving with a drill still issued to them.
        $this->inTenant($this->tenant, fn () => Asset::create(['asset_code' => 'A-1', 'name' => 'Drill', 'category' => 'tool', 'status' => 'assigned', 'condition' => 'good', 'assigned_to' => $this->tech->id]));
        $exit = ['action' => 'start_exit', 'exit_type' => 'resigned', 'date_of_leaving' => $this->today()];
        $this->postJson("$url/stage", ['date_of_leaving' => '2001-01-01'] + $exit)->assertStatus(422);
        $this->postJson("$url/stage", $exit)->assertOk()->assertJsonPath('data.profile.stage', 'notice');
        $this->postJson("$url/checklist", ['key' => 'assets', 'done' => true])->assertStatus(422);
        $this->postJson("$url/stage", ['action' => 'complete_exit'])->assertStatus(422)->assertJsonPath('errors.checklist.0', 'Still open: Company assets returned (Drill).');
        $this->inTenant($this->tenant, fn () => Asset::query()->update(['assigned_to' => null, 'status' => 'available']));
        // HR can't switch logins off; the admin is asked to.
        $this->postJson("$url/stage", ['action' => 'complete_exit'])->assertOk()->assertJsonPath('data.profile.stage', 'exited');
        $this->assertSame('active', $this->tech->fresh()->status);
        $this->getJson('/api/v1/hr/employees?stage=exited')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("$url/stage", ['action' => 'rejoin', 'date_of_joining' => $this->today()])->assertOk();
        $this->as($this->admin)->postJson("$url/stage", $exit)->assertOk();
        $this->postJson("$url/stage", ['action' => 'complete_exit'])->assertOk();
        $this->assertSame('inactive', $this->tech->fresh()->status);
    }

    public function test_the_last_salary_takes_the_whole_advance(): void
    {
        $this->salary(2000000)->assertOk();
        $this->paidAdvance(600000, 6);
        $this->inTenant($this->tenant, function () {
            EmployeeProfile::where('user_id', $this->tech->id)->update(['date_of_leaving' => CarbonImmutable::parse($this->month.'-01')->endOfMonth()->toDateString(), 'stage' => 'notice']);
            foreach (range(1, 28) as $d) {
                PunchLog::create(['user_id' => $this->tech->id, 'type' => 'in', 'created_at' => CarbonImmutable::parse($this->month.'-01')->addDays($d - 1)->setTime(4, 0)]);
            }
        });
        $run = $this->as($this->hr)->postJson('/api/v1/hr/payroll', ['month' => $this->month])->assertCreated()->json('data.id');
        $this->assertSame(600000, $this->slip($run)['advance_recovery']);
        $this->assertSame(600000, (int) $this->inTenant($this->tenant, fn () => SalaryAdvance::owed()->get()->sum('outstanding')));
    }

    public function test_salary_components_master(): void
    {
        $list = $this->as($this->hr)->getJson('/api/v1/hr/salary-components')->assertOk()->json('data');
        $id = $this->postJson('/api/v1/hr/salary-components', ['name' => 'Night allowance', 'type' => 'earning', 'calc' => 'fixed', 'amount' => 50000])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/hr/salary-components', ['name' => 'Night allowance', 'type' => 'earning', 'calc' => 'fixed'])->assertStatus(422);
        $this->postJson('/api/v1/hr/salary-components', ['name' => 'Odd', 'type' => 'earning', 'calc' => 'percent_gross', 'percent' => 5])->assertStatus(422);
        $this->patchJson("/api/v1/hr/salary-components/$id", ['name' => 'Night allowance', 'type' => 'earning', 'calc' => 'percent_basic', 'percent' => 10])->assertOk()->assertJsonPath('data.amount', 0);
        $this->getJson('/api/v1/hr/salary-components')->assertJsonCount(count($list) + 1, 'data');
        $this->deleteJson("/api/v1/hr/salary-components/$id")->assertOk();
        $this->as($this->tech)->getJson('/api/v1/hr/salary-components')->assertForbidden();
    }
}
