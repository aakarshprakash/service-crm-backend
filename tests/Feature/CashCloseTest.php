<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CashClose;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * §5.15 daily cash close for offline collections by service agents.
 */
class CashCloseTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $tech;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant] = $this->makeTenant();
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
        $this->accountant = $this->makeUser($this->tenant, Role::Accountant);
    }

    /** Create an invoice of $total and record a collection by the technician. */
    private function collect(int $total, string $method, int $amount, ?Carbon $at = null): void
    {
        $this->inTenant($this->tenant, function () use ($total, $method, $amount, $at) {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => now()->toDateString(), 'service_type' => 'on_site',
                'start_time' => now(), 'end_time' => now(), 'status' => 'completed', 'labour_charge' => $total, 'total_charge' => $total]);
            $invoice = app(InvoiceService::class)->syncForJob($job);
            app(PaymentService::class)->recordOffline($invoice, $amount, $method, [
                'collected_by' => $this->tech->id, 'reference_no' => $method === 'cash' ? null : 'REF1', 'paid_at' => $at ?? now(),
            ]);
        });
    }

    private function today(): string
    {
        return now($this->tenant->timezone)->toDateString();
    }

    public function test_summary_splits_cash_cheque_and_digital(): void
    {
        $this->collect(100000, 'cash', 100000);
        $this->collect(50000, 'cheque', 50000);
        $this->collect(30000, 'upi', 30000);

        $this->actingAsUser($this->tech)->getJson('/api/v1/accounts/cash-summary?date='.$this->today())
            ->assertOk()
            ->assertJsonPath('data.cash', 100000)
            ->assertJsonPath('data.cheque', 50000)
            ->assertJsonPath('data.digital', 30000)
            ->assertJsonPath('data.expected_in_hand', 150000)
            ->assertJsonCount(3, 'data.payments');
    }

    public function test_mismatch_requires_remarks_and_submission_locks_entries(): void
    {
        $this->collect(100000, 'cash', 100000);
        $this->actingAsUser($this->tech);

        $this->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 90000])
            ->assertStatus(422)->assertJsonValidationErrors('remarks');
        $this->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 90000, 'remarks' => 'Gave change'])
            ->assertCreated()->assertJsonPath('data.expected_in_hand', 100000);
        $this->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 100000])
            ->assertStatus(422);
        // The accountant is asked to verify it, with the shortfall in the message.
        $note = \App\Models\NotificationLog::where('user_id', $this->accountant->id)->where('type', 'cash_close_submitted')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('expected', $note->message);

        $this->assertDatabaseMissing('payments', ['collected_by' => $this->tech->id, 'cash_close_id' => null]);
    }

    public function test_cash_collected_after_the_hand_over_goes_on_the_next_one(): void
    {
        $this->collect(50000, 'cash', 50000);
        $this->actingAsUser($this->tech);
        $this->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 50000])->assertCreated();
        $this->getJson('/api/v1/accounts/cash-summary?date='.$this->today())->assertJsonPath('data.after_close', 0);

        $this->collect(30000, 'cash', 30000);
        $this->collect(20000, 'upi', 20000);
        $this->actingAsUser($this->tech);
        $this->getJson('/api/v1/accounts/cash-summary?date='.$this->today())
            ->assertJsonPath('data.after_close', 30000)->assertJsonPath('data.expected_in_hand', 50000);

        // The next day opens straight away: yesterday is already handed over and can't be closed twice.
        $this->travel(1)->days();
        $this->getJson('/api/v1/accounts/cash-summary?date='.$this->today())->assertJsonPath('data.pending_dates', [])->assertJsonPath('data.cash', 30000);
        $this->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 80000])
            ->assertCreated()->assertJsonPath('data.total_cash_collected', 30000);
    }

    public function test_previous_day_must_be_closed_first_unless_admin_forces(): void
    {
        $yesterday = now($this->tenant->timezone)->subDay();
        $this->collect(40000, 'cash', 40000, $yesterday->copy()->setTime(12, 0)->utc());
        $this->collect(60000, 'cash', 60000);

        $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 100000])
            ->assertStatus(422)->assertJsonValidationErrors('date');

        // FR-15.4: admin can force-close on behalf of an unavailable technician.
        $admin = User::where('tenant_id', $this->tenant->id)->where('role', 'admin')->first();
        $this->actingAsUser($admin)->postJson('/api/v1/accounts/cash-close', [
            'date' => $this->today(), 'amount_confirmed' => 100000, 'technician_id' => $this->tech->id,
        ])->assertCreated()->assertJsonPath('data.force_closed', true)->assertJsonPath('data.total_cash_collected', 100000);
    }

    public function test_an_empty_day_is_not_handed_over_but_upi_only_or_carried_cash_is(): void
    {
        $day = fn (int $ago) => now($this->tenant->timezone)->subDays($ago);
        $admin = User::where('tenant_id', $this->tenant->id)->where('role', 'admin')->first();
        $close = fn (User $by, int $ago, int $amount) => $this->actingAsUser($by)->postJson('/api/v1/accounts/cash-close',
            ['date' => $day($ago)->toDateString(), 'amount_confirmed' => $amount] + ($by->is($this->tech) ? [] : ['technician_id' => $this->tech->id]));

        // Nothing collected, spent, given or carried: no handover, from the technician or forced by the office.
        $close($this->tech, 3, 0)->assertStatus(422)->assertJsonValidationErrors('date');
        $close($admin, 3, 0)->assertStatus(422)->assertJsonValidationErrors('date');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => CashClose::count()));

        // Only UPI: nothing to hand over, but the office still checks the receipts.
        $this->collect(30000, 'upi', 30000, $day(3)->setTime(12, 0)->utc());
        $close($this->tech, 3, 0)->assertCreated()->assertJsonPath('data.total_digital_collected', 30000);

        // Cash not yet deposited stays in hand: a later day with nothing new still hands it over.
        $this->collect(50000, 'cash', 50000, $day(2)->setTime(12, 0)->utc());
        $close($this->tech, 2, 50000)->assertCreated();
        $close($this->tech, 1, 50000)->assertCreated()->assertJsonPath('data.opening_balance', 50000);
    }

    public function test_verify_deposit_and_carry_forward(): void
    {
        $this->collect(100000, 'cash', 100000);
        $closeId = $this->actingAsUser($this->tech)
            ->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 100000])->json('data.id');

        $this->actingAsUser($this->accountant);
        // Discrepancy needs a remark (FR-15.3).
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 95000])
            ->assertStatus(422)->assertJsonValidationErrors('discrepancy_remarks');
        $this->patchJson("/api/v1/accounts/cash-close/{$closeId}/verify", ['amount_verified' => 95000, 'discrepancy_remarks' => 'Short 50'])
            ->assertOk()->assertJsonPath('data.discrepancy_amount', -5000)->assertJsonPath('data.closing_balance', 95000);

        // Bank deposit needs a reference; cannot exceed cash in hand.
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/deposit", ['amount' => 60000, 'deposited_to' => 'bank', 'deposit_date' => $this->today()])
            ->assertStatus(422)->assertJsonValidationErrors('reference_no');
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/deposit", ['amount' => 200000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])
            ->assertStatus(422);
        $this->postJson("/api/v1/accounts/cash-close/{$closeId}/deposit", ['amount' => 60000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])
            ->assertCreated();

        // FR-15.5: 350.00 stays with the technician and carries into the next close.
        $this->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertOk()->assertJsonPath('data.cash_in_hand', 35000);

        Carbon::setTestNow(now()->addDay());
        $this->collect(20000, 'cash', 20000);
        $this->actingAsUser($this->tech)->getJson('/api/v1/accounts/cash-summary?date='.now($this->tenant->timezone)->toDateString())
            ->assertJsonPath('data.opening_balance', 35000)
            ->assertJsonPath('data.expected_in_hand', 55000);
        Carbon::setTestNow();
    }

    /** "Today": every handover of today whatever its state, plus older ones still waiting to be checked. */
    public function test_the_today_filter_shows_todays_handovers_and_older_ones_waiting(): void
    {
        $close = function (User $tech, int $amount) {
            $this->tech = $tech;
            $this->collect($amount, 'cash', $amount);

            return $this->actingAsUser($tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => $amount])->assertCreated()->json('data.id');
        };
        $ravi = $this->tech;
        $anil = $this->makeUser($this->tenant, Role::Technician);

        Carbon::setTestNow(now()->subDays(3));
        $checkedLongAgo = $close($ravi, 10000);
        $this->actingAsUser($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$checkedLongAgo}/verify", ['amount_verified' => 10000])->assertOk();
        Carbon::setTestNow(now()->addDays(2));
        $waitingSinceYesterday = $close($anil, 20000);
        Carbon::setTestNow();
        $checkedToday = $close($this->makeUser($this->tenant, Role::Technician), 30000);
        $this->actingAsUser($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$checkedToday}/verify", ['amount_verified' => 30000])->assertOk();

        $ids = collect($this->getJson('/api/v1/accounts/cash-close?status=today')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$waitingSinceYesterday, $checkedToday])->sort()->values()->all(), $ids);
        // The other filters are as they were.
        $this->assertCount(3, $this->getJson('/api/v1/accounts/cash-close')->json('data'));
        $this->assertSame([$waitingSinceYesterday], collect($this->getJson('/api/v1/accounts/cash-close?status=submitted')->json('data'))->pluck('id')->all());
    }

    public function test_an_older_day_checked_after_the_later_one_is_settled_by_it(): void
    {
        // Two days handed over, neither checked yet: the second carries the first day's cash.
        Carbon::setTestNow(now()->subDay());
        $this->collect(30000, 'cash', 30000);
        $older = $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 30000])->json('data.id');
        Carbon::setTestNow();
        $this->collect(50000, 'cash', 50000);
        $later = $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 80000])
            ->assertJsonPath('data.opening_balance', 30000)->json('data.id');

        $this->actingAsUser($this->accountant);
        $rows = collect($this->getJson('/api/v1/accounts/cash-close?status=submitted')->json('data'))->keyBy('id');
        $this->assertFalse($rows[$older]['is_latest']);
        $this->assertTrue($rows[$later]['is_latest']);

        // The later day is checked and its cash (both days) taken in.
        $this->patchJson("/api/v1/accounts/cash-close/{$later}/verify", ['amount_verified' => 80000])->assertOk();
        $this->postJson("/api/v1/accounts/cash-close/{$later}/deposit", ['amount' => 80000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])->assertCreated();
        // Checking the older day afterwards settles it: there is nothing left to take in against it.
        $this->patchJson("/api/v1/accounts/cash-close/{$older}/verify", ['amount_verified' => 30000])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertJsonPath('data.cash_in_hand', 0);
    }

    public function test_credit_sales_never_enter_cash_close(): void
    {
        $this->inTenant($this->tenant, function () {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => now()->toDateString(), 'service_type' => 'on_site',
                'start_time' => now(), 'end_time' => now(), 'status' => 'completed', 'labour_charge' => 80000, 'total_charge' => 80000, 'payment_method' => 'credit']);
            app(InvoiceService::class)->syncForJob($job);
        });

        $this->actingAsUser($this->tech)->getJson('/api/v1/accounts/cash-summary?date='.$this->today())
            ->assertJsonPath('data.expected_in_hand', 0)
            ->assertJsonPath('data.credit', 80000);
        $this->assertTrue($this->inTenant($this->tenant, fn () => Invoice::first()->is_credit));
    }

    public function test_admin_can_view_a_single_cash_close(): void
    {
        $this->collect(100000, 'cash', 100000);
        $closeId = $this->actingAsUser($this->tech)
            ->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 100000])->json('data.id');

        $admin = User::where('tenant_id', $this->tenant->id)->where('role', 'admin')->first();
        $this->actingAsUser($admin)->getJson("/api/v1/accounts/cash-close/{$closeId}")
            ->assertOk()
            ->assertJsonPath('data.close.id', $closeId)
            ->assertJsonPath('data.close.technician.id', $this->tech->id);
    }

    private function claim(string $paidFrom, int $amount): int
    {
        return $this->inTenant($this->tenant, fn () => ExpenseClaim::create([
            'user_id' => $this->tech->id, 'expense_category_id' => ExpenseCategory::query()->value('id') ?? ExpenseCategory::create(['name' => 'Petrol'])->id,
            'claim_date' => $this->today(), 'amount' => $amount, 'paid_from' => $paidFrom, 'status' => 'pending',
        ])->id);
    }

    public function test_spending_more_than_collected_carries_the_amount_owed_to_the_next_close(): void
    {
        $id = $this->claim('cash_in_hand', 50000);
        $this->actingAsUser($this->accountant);
        $this->postJson("/api/v1/expense-claims/{$id}/approve")->assertOk();
        // Closing on a technician's behalf is for admins.
        $this->actingAsUser(User::where('tenant_id', $this->tenant->id)->where('role', 'admin')->first());

        $close = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 0])
            ->assertCreated()->assertJsonPath('data.expected_in_hand', -50000)->json('data.id');
        $this->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 0])
            ->assertOk()
            ->assertJsonPath('data.discrepancy_amount', 0)
            ->assertJsonPath('data.closing_balance', -50000)
            ->assertJsonPath('data.status', 'closed');
        $this->getJson('/api/v1/accounts/cash-close?discrepancy=1')->assertJsonCount(0, 'data');

        Carbon::setTestNow(now()->addDay());
        $this->collect(100000, 'cash', 100000);
        $this->actingAsUser($this->accountant)->getJson('/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today())
            ->assertJsonPath('data.opening_balance', -50000)
            ->assertJsonPath('data.expected_in_hand', 50000);
        Carbon::setTestNow();
    }

    public function test_a_claim_paid_from_own_money_comes_off_the_hand_over_once_approved(): void
    {
        $this->collect(210000, 'cash', 210000);
        $claim = $this->claim('own_money', 27000);
        $this->actingAsUser($this->accountant);
        $url = '/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today();

        // Still waiting for approval: nothing has been paid yet.
        $this->getJson($url)->assertJsonPath('data.expected_in_hand', 210000)->assertJsonCount(0, 'data.expense_claims');

        $this->postJson("/api/v1/expense-claims/{$claim}/approve", ['payment_method' => 'cash'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.expected_in_hand', 183000)->assertJsonPath('data.expenses', 27000)->assertJsonCount(1, 'data.expense_claims');
    }

    public function test_the_office_totals_take_an_expense_off_only_once_it_is_approved(): void
    {
        $this->collect(440000, 'cash', 440000);
        $first = $this->claim('cash_in_hand', 20000);
        $second = $this->claim('cash_in_hand', 14000);
        $admin = User::where('tenant_id', $this->tenant->id)->where('role', 'admin')->first();
        $this->actingAsUser($admin);
        $check = function (int $held) {
            $row = collect($this->getJson('/api/v1/accounts/overview')->assertOk()->json('data.technicians'))->firstWhere('technician.id', $this->tech->id);
            $this->assertSame($held, $row['cash_in_hand']);
            $this->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertOk()->assertJsonPath('data.cash_in_hand', $held);
            $balances = $this->getJson('/api/v1/books/overview')->assertOk()->json('data.balances');
            $this->assertSame($held, $balances['with_technicians']);
            // None of it ever looks like cash in the office.
            $this->assertSame(0, $balances['cash']);
            $this->getJson('/api/v1/books/register?from='.$this->today().'&to='.$this->today())->assertOk()->assertJsonPath('data.cash_now.with_technicians', $held);
        };

        $check(440000);
        $this->postJson("/api/v1/expense-claims/{$first}/approve")->assertOk();
        $check(420000);
        $this->postJson("/api/v1/expense-claims/{$second}/reject", ['note' => 'No bill'])->assertOk();
        $check(420000);
    }

    public function test_a_waiting_expense_in_a_submitted_handover_stays_in_the_office_totals(): void
    {
        $this->collect(100000, 'cash', 100000);
        $this->claim('cash_in_hand', 30000);
        $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 70000])
            ->assertCreated()->assertJsonPath('data.expected_in_hand', 70000);
        $this->actingAsUser($this->accountant)->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertJsonPath('data.cash_in_hand', 100000);
    }

    public function test_expenses_the_office_entered_for_the_technician_come_off_the_hand_over(): void
    {
        $this->collect(100000, 'cash', 100000);
        $claim = $this->claim('cash_in_hand', 5000);
        $id = $this->inTenant($this->tenant, fn () => Expense::create([
            'user_id' => $this->tech->id, 'expense_category_id' => ExpenseCategory::query()->value('id'),
            'expense_date' => $this->today(), 'amount' => 25000, 'payment_method' => 'upi', 'created_by' => $this->accountant->id,
        ])->id);
        $this->actingAsUser($this->accountant);
        // A claim's own booked expense is listed once, as the claim.
        $this->postJson("/api/v1/expense-claims/{$claim}/approve")->assertOk();
        $url = '/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today();

        $this->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data.office_expenses')
            ->assertJsonPath('data.office_expenses.0.id', $id)
            // Everything the edit form saves, so editing from the popup wipes nothing.
            ->assertJsonStructure(['data' => ['office_expenses' => [['expense_category_id', 'reference_no', 'branch_id', 'user_id']]]])
            ->assertJsonPath('data.expected_in_hand', 70000);
        $this->actingAsUser($this->tech)->getJson($url)->assertOk()->assertJsonCount(1, 'data.office_expenses');
    }

    public function test_office_adds_an_approved_expense_for_a_technician(): void
    {
        $this->collect(100000, 'cash', 100000);
        $category = $this->inTenant($this->tenant, fn () => ExpenseCategory::query()->value('id') ?? ExpenseCategory::create(['name' => 'Petrol'])->id);
        $data = ['user_id' => $this->tech->id, 'expense_category_id' => $category, 'amount' => 20000, 'claim_date' => $this->today(), 'paid_by' => 'upi'];

        $this->actingAsUser($this->tech)->postJson('/api/v1/expense-claims', $data)->assertForbidden();
        // How the bill was paid is required, and kept for the record.
        $this->actingAsUser($this->accountant)->postJson('/api/v1/expense-claims', ['paid_by' => null] + $data)->assertStatus(422)->assertJsonValidationErrors('paid_by');
        // Always on their balance, whatever an older screen sends.
        $this->postJson('/api/v1/expense-claims', ['paid_from' => 'own_money'] + $data)
            ->assertCreated()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.paid_from', 'cash_in_hand')->assertJsonPath('data.paid_by', 'upi');

        $url = '/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today();
        $this->getJson($url)->assertJsonPath('data.expected_in_hand', 80000)->assertJsonCount(0, 'data.office_expenses');

        // Added while a handover waits to be checked: it comes off that handover.
        $close = $this->actingAsUser($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 80000])->json('data.id');
        $this->actingAsUser($this->accountant)->postJson('/api/v1/expense-claims', ['amount' => 5000, 'cash_close_id' => $close] + $data)->assertCreated();
        $this->getJson($url)->assertJsonPath('data.expected_in_hand', 75000)->assertJsonPath('data.expenses', 25000);

        // Once checked, the handover can't take any more.
        $this->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 75000])->assertOk();
        $this->postJson('/api/v1/expense-claims', ['cash_close_id' => $close] + $data)->assertStatus(422)->assertJsonValidationErrors('claim');
    }

    public function test_technician_cannot_see_other_technicians_cash(): void
    {
        $other = $this->makeUser($this->tenant, Role::Technician);
        $this->collect(100000, 'cash', 100000);

        $this->actingAsUser($other)->getJson('/api/v1/accounts/cash-summary?technician_id='.$this->tech->id)
            ->assertOk()->assertJsonPath('data.technician.id', $other->id)->assertJsonPath('data.cash', 0);
    }
}
