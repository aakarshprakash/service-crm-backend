<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CashAdvance;
use App\Models\CashDeposit;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\FundTransfer;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Invoice;
use App\Models\JobVisit;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Accounts → Financial years: closing locks a year and opens the next; an admin can reopen the latest. */
class CloseFinancialYearTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/books/financial-years';

    private Tenant $tenant;

    private User $admin;

    private User $tech;

    private ExpenseCategory $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->tech = $this->makeUser($this->tenant, Role::Technician, ['name' => 'Ravi']);
        $this->actingAsUser($this->admin);
        $this->fuel = $this->inTenant($this->tenant, fn () => ExpenseCategory::where('name', 'Fuel & travel')->firstOrFail());
        // 2026: ₹1,000 bill with ₹800 paid in cash, ₹300 fuel, ₹400 banked. Closes at cash ₹100, bank ₹400, ₹200 owed.
        $this->travelTo('2026-12-10 06:30:00');
        $this->putJson('/api/v1/books/years', ['start_month' => 1])->assertOk();
        $this->bill(100000, 80000);
        $this->expense('2026-12-10', 30000)->assertCreated();
        $this->postJson('/api/v1/books/transfers', ['transfer_date' => '2026-12-10', 'direction' => 'cash_to_bank', 'amount' => 40000])->assertCreated();
        $this->travelTo('2027-01-05 06:30:00');
    }

    private function bill(int $total, int $paid, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/walk-in-bills', $extra + [
            'customer' => ['name' => 'Asha', 'phone' => '9811122233'],
            'items' => [['type' => 'service', 'description' => 'Gas top-up', 'quantity' => 1, 'unit_price' => $total]],
            'payment_method' => 'cash', 'amount_paid' => $paid,
        ]);
    }

    private function expense(string $day, int $amount): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/expenses', ['expense_date' => $day, 'expense_category_id' => $this->fuel->id, 'amount' => $amount, 'payment_method' => 'cash', 'paid_to' => 'HP pump']);
    }

    private function close(int $cash = 10000, int $bank = 40000): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/close', ['from' => '2026-01-01', 'cash' => $cash, 'bank' => $bank]);
    }

    private function years(): array
    {
        return array_column($this->getJson(self::URL)->assertOk()->json('data.years'), null, 'label');
    }

    private function account(string $code, string $range): array
    {
        return collect($this->getJson("/api/v1/books/accounts?{$range}")->assertOk()->json('data.accounts'))->firstWhere('code', $code) ?? ['opening' => 0, 'closing' => 0];
    }

    private function technicianCash(int $amount, string $at): Payment
    {
        return $this->inTenant($this->tenant, fn () => Payment::create(['invoice_id' => Invoice::firstOrFail()->id, 'amount' => $amount, 'method' => 'cash',
            'status' => 'success', 'collected_by' => $this->tech->id, 'paid_at' => $at]));
    }

    public function test_closing_fills_in_the_next_opening_and_locks_the_year(): void
    {
        $this->getJson(self::URL.'/check?from=2026-01-01')->assertOk()
            ->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.closing', ['cash' => 10000, 'bank' => 40000])
            ->assertJsonPath('data.next.label', '2027')
            ->assertJsonPath('data.next.cash', 10000)->assertJsonPath('data.next.bank', 40000)
            ->assertJsonPath('data.warnings.0.key', 'dues');
        $before = $this->getJson('/api/v1/books/accounts?from=2026-01-01&to=2026-12-31')->json('data');

        $this->close()->assertOk();

        $years = $this->years();
        $this->assertTrue($years['2026']['closed']);
        $this->assertTrue($years['2026']['can_reopen']);
        $this->assertSame($this->admin->name, $years['2026']['closed_by']);
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $years['2026']['closing']);
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $years['2027']['opening']);
        $this->assertFalse($years['2027']['closed']);
        $this->assertFalse($years['2027']['can_close']);
        // Figures carried forward as they are need no opening entry, and the closed year reads the same.
        $this->assertSame([], $this->getJson('/api/v1/books/years')->json('data.openings'));
        $this->assertSame($before, $this->getJson('/api/v1/books/accounts?from=2026-01-01&to=2026-12-31')->json('data'));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => AuditLog::where('action', 'financial_year.closed')->count()));
        $this->close()->assertStatus(422)->assertJsonValidationErrors('year');
    }

    public function test_the_new_year_can_start_from_other_figures_and_the_old_one_stays_viewable(): void
    {
        $this->close(0, 0)->assertOk();
        $years = $this->years();
        $this->assertSame(['cash' => 0, 'bank' => 0], $years['2027']['opening']);
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $years['2026']['closing']);
        $this->assertSame(0, $this->account('cash', 'from=2027-01-01&to=2027-01-31')['closing']);
        $this->assertSame(10000, $this->account('cash', 'from=2026-01-01&to=2026-12-31')['closing']);
        $this->assertSame(20000, $this->account('debtors', 'from=2027-01-01&to=2027-01-31')['closing']);

        // Typed wrong: corrected while the year is open, or put back to what was carried forward.
        $this->putJson(self::URL.'/opening', ['from' => '2027-01-01', 'cash' => 5000, 'bank' => 0])->assertOk();
        $this->assertSame(['cash' => 5000, 'bank' => 0], $this->years()['2027']['opening']);
        $this->putJson(self::URL.'/opening', ['from' => '2027-01-01', 'cash' => 10000, 'bank' => 40000])->assertOk();
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $this->years()['2027']['opening']);
        $this->assertCount(1, $this->getJson('/api/v1/books/years')->json('data.openings'));
        $this->putJson(self::URL.'/opening', ['from' => '2026-01-01', 'cash' => 1, 'bank' => 0])->assertStatus(422)->assertJsonValidationErrors('cash');
    }

    public function test_unsettled_expenses_and_technician_cash_stop_the_close(): void
    {
        $claim = $this->inTenant($this->tenant, fn () => ExpenseClaim::create(['user_id' => $this->tech->id, 'expense_category_id' => $this->fuel->id,
            'claim_date' => '2026-12-31', 'amount' => 5000, 'paid_from' => 'cash_in_hand', 'status' => 'pending']));
        // 31 Dec 23:30 in India counts; 1 Jan 00:30 does not.
        $payment = $this->technicianCash(5000, '2026-12-31 18:00:00');
        $keys = fn () => array_column($this->getJson(self::URL.'/check?from=2026-01-01')->assertOk()->json('data.blockers'), 'key');
        $this->assertSame(['claims', 'cash'], $keys());
        $this->close()->assertStatus(422)->assertJsonValidationErrors('year');
        $this->assertFalse($this->years()['2026']['closed']);

        $this->postJson("/api/v1/expense-claims/{$claim->id}/approve")->assertOk();
        $this->assertSame(['cash'], $keys());
        $this->inTenant($this->tenant, fn () => $payment->update(['paid_at' => '2026-12-31 19:00:00']));
        $this->assertSame([], $keys());
        $this->inTenant($this->tenant, fn () => $payment->update(['paid_at' => '2026-12-31 18:00:00']));
        $closeId = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => '2026-12-31', 'amount_confirmed' => 0])->assertCreated()->json('data.id');
        $this->assertSame(['cash'], $keys());
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 0])->assertOk();
        $this->assertSame([], $keys());
        $this->close(5000, 40000)->assertOk();
        // A settled handover of the closed year stays settled.
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/revert", ['reason' => 'Test'])->assertStatus(422)->assertJsonValidationErrors('cash_close');
    }

    public function test_nothing_in_a_closed_year_can_be_added_changed_or_deleted(): void
    {
        $expense = $this->inTenant($this->tenant, fn () => Expense::firstOrFail());
        $invoice = $this->inTenant($this->tenant, fn () => Invoice::firstOrFail());
        $payment = $this->inTenant($this->tenant, fn () => Payment::firstOrFail());
        $transfer = $this->inTenant($this->tenant, fn () => FundTransfer::firstOrFail());
        $this->close()->assertOk();
        $income = $this->inTenant($this->tenant, fn () => IncomeCategory::firstOrFail())->id;

        $this->expense('2026-12-31', 1000)->assertStatus(422)->assertJsonValidationErrors('expense_date');
        $this->deleteJson("/api/v1/expenses/{$expense->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/books/transfers/{$transfer->id}")->assertStatus(422);
        $this->postJson('/api/v1/incomes', ['income_date' => '2026-12-31', 'income_category_id' => $income, 'amount' => 1000, 'payment_method' => 'cash'])->assertStatus(422)->assertJsonValidationErrors('income_date');
        $this->bill(5000, 0, ['invoice_date' => '2026-12-31'])->assertStatus(422)->assertJsonValidationErrors('invoice_date');
        $this->postJson("/api/v1/invoices/{$invoice->id}/pay", ['amount' => 1000, 'method' => 'cash', 'paid_at' => '2026-12-31'])->assertStatus(422);
        $this->postJson('/api/v1/books/day-close', ['date' => '2026-12-31', 'opening_cash' => 0, 'counted_cash' => 0])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->putJson('/api/v1/books/opening', ['date' => '2026-06-01', 'cash' => 1, 'bank' => 1])->assertStatus(422);
        $this->getJson('/api/v1/books/register?from=2026-12-31&to=2026-12-31')->assertOk()->assertJsonPath('data.days.0.locked', true);

        // Whatever the screen, the records themselves refuse.
        $refuses = function (\Closure $change) {
            try {
                $this->inTenant($this->tenant, $change);
                $this->fail('A closed year was changed.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('2026 is closed', collect($e->errors())->flatten()->first());
            }
        };
        $refuses(fn () => $expense->fresh()->update(['amount' => 1]));
        $refuses(fn () => $expense->fresh()->update(['expense_date' => '2027-01-02']));
        $refuses(fn () => $expense->fresh()->delete());
        $refuses(fn () => $invoice->fresh()->update(['total_amount' => 1]));
        $refuses(fn () => $invoice->fresh()->delete());
        $refuses(fn () => $payment->fresh()->update(['method' => 'upi']));
        $refuses(fn () => $payment->fresh()->delete());
        $refuses(fn () => Income::create(['income_date' => '2026-12-31', 'income_category_id' => $income, 'amount' => 1, 'payment_method' => 'cash']));
        $refuses(fn () => CashAdvance::create(['technician_id' => $this->tech->id, 'given_on' => '2026-12-31', 'amount' => 1, 'method' => 'upi']));
        $refuses(fn () => WalletEntry::create(['technician_id' => $this->tech->id, 'type' => 'topup', 'entry_date' => '2026-12-31', 'amount' => 1, 'method' => 'upi']));
        $refuses(fn () => CashDeposit::create(['technician_id' => $this->tech->id, 'deposit_date' => '2026-12-31', 'amount' => 1, 'deposited_to' => 'bank']));
    }

    public function test_the_new_year_goes_on_as_usual(): void
    {
        $invoice = $this->inTenant($this->tenant, fn () => Invoice::firstOrFail());
        $this->close()->assertOk();

        // An old bill is paid in the new year, and its paid amount follows.
        $this->postJson("/api/v1/invoices/{$invoice->id}/pay", ['amount' => 20000, 'method' => 'cash'])->assertSuccessful();
        $this->assertSame(0, $invoice->fresh()->balance_amount);
        $this->expense('2027-01-05', 1000)->assertCreated();
        $this->bill(5000, 5000)->assertCreated();
        // A claim for December sent in late is booked on the first open day.
        $claim = $this->inTenant($this->tenant, fn () => ExpenseClaim::create(['user_id' => $this->tech->id, 'expense_category_id' => $this->fuel->id,
            'claim_date' => '2026-12-31', 'amount' => 700, 'paid_from' => 'cash_in_hand', 'status' => 'pending']));
        $this->postJson("/api/v1/expense-claims/{$claim->id}/approve")->assertOk();
        $this->assertSame('2027-01-01', $this->inTenant($this->tenant, fn () => Expense::findOrFail($claim->fresh()->expense_id))->expense_date->toDateString());
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $this->years()['2026']['closing']);
    }

    public function test_a_later_visit_on_an_old_job_is_billed_on_a_new_bill(): void
    {
        [$job, $old] = $this->inTenant($this->tenant, function () {
            $job = $this->makeJob($this->tenant, \App\Models\Customer::firstOrFail(), $this->tech);
            $this->visit($job->id, '2026-12-20 08:00:00', 60000);

            return [$job, app(InvoiceService::class)->syncForJob($job)];
        });
        $this->close()->assertOk();
        $new = $this->inTenant($this->tenant, function () use ($job) {
            $this->visit($job->id, '2027-01-05 06:00:00', 15000);

            return app(InvoiceService::class)->syncForJob($job->fresh());
        });
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(15000, $new->total_amount);
        $this->assertSame(60000, $old->fresh()->total_amount);
    }

    private function visit(int $jobId, string $end, int $labour): JobVisit
    {
        return JobVisit::create(['job_id' => $jobId, 'technician_id' => $this->tech->id, 'visit_date' => substr($end, 0, 10), 'service_type' => 'on_site', 'status' => 'completed',
            'start_time' => \Carbon\Carbon::parse($end)->subHour(), 'end_time' => $end, 'labour_charge' => $labour, 'spare_charge' => 0, 'payment_method' => 'credit']);
    }

    public function test_only_an_admin_reopens_and_must_say_why(): void
    {
        $accountant = $this->makeUser($this->tenant, Role::Accountant);
        $this->forgetGuards();
        $this->actingAsUser($accountant);
        $this->close()->assertOk();
        $this->postJson(self::URL.'/reopen', ['from' => '2026-01-01', 'reason' => 'Missed a bill'])->assertForbidden();
        $this->forgetGuards();
        $this->actingAsUser($this->tech);
        $this->getJson(self::URL)->assertForbidden();
        $this->close()->assertForbidden();

        $this->forgetGuards();
        $this->actingAsUser($this->admin);
        $this->postJson(self::URL.'/reopen', ['from' => '2026-01-01'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson(self::URL.'/reopen', ['from' => '2026-01-01', 'reason' => 'Missed a bill'])->assertOk();
        $this->assertSame('Missed a bill', $this->inTenant($this->tenant, fn () => AuditLog::where('action', 'financial_year.reopened')->firstOrFail()->changes['reason']));
        $this->expense('2026-12-31', 1000)->assertCreated();
        // The new year had no figures of its own, so the correction carries forward.
        $this->assertSame(9000, $this->years()['2027']['opening']['cash']);
        $this->close(9000)->assertOk();
    }

    public function test_years_close_in_order_and_only_once_they_are_over(): void
    {
        $this->postJson(self::URL.'/close', ['from' => '2027-01-01', 'cash' => 0, 'bank' => 0])->assertStatus(422)->assertJsonValidationErrors('year');
        $this->travelTo('2028-02-01 06:30:00');
        $this->postJson(self::URL.'/close', ['from' => '2027-01-01', 'cash' => 10000, 'bank' => 40000])->assertStatus(422)->assertJsonPath('errors.year.0', 'Close 2026 first.');
        $this->close()->assertOk();
        $this->postJson(self::URL.'/close', ['from' => '2027-01-01', 'cash' => 10000, 'bank' => 40000])->assertOk();
        $this->postJson(self::URL.'/reopen', ['from' => '2026-01-01', 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('year');

        // The start month can't move under closed years, from either screen.
        $this->putJson('/api/v1/books/years', ['start_month' => 4])->assertStatus(422)->assertJsonValidationErrors('start_month');
        $this->putJson('/api/v1/settings/preferences', ['books' => ['fy_start_month' => 4]])->assertStatus(422)->assertJsonValidationErrors('books.fy_start_month');
        $this->putJson('/api/v1/settings/preferences', ['books' => ['fy_start_month' => 1]])->assertOk();
        $this->assertTrue($this->years()['2027']['closed']);
    }

    public function test_the_first_opening_balance_asks_for_the_day_the_books_start(): void
    {
        $this->getJson(self::URL)->assertJsonPath('data.has_opening', false);
        $this->putJson(self::URL.'/opening', ['from' => '2027-01-01', 'cash' => 50000, 'bank' => 60000, 'date' => '2026-12-01'])->assertOk();
        $years = $this->years();
        $this->assertSame('2026-12-01', $years['2026']['opening_date']);
        $this->assertSame(['cash' => 60000, 'bank' => 100000], $years['2026']['closing']);
        $this->getJson(self::URL)->assertJsonPath('data.has_opening', true);
    }
}
