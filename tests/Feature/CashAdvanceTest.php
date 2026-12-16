<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A technician's running balance with the company: what they collected and what the office paid them, less the
 * expenses approved for them. Above zero the office takes it in; below zero the office pays it or carries it forward.
 */
class CashAdvanceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $accountant;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->accountant = $this->makeUser($this->tenant, Role::Accountant);
        $this->tech = $this->makeUser($this->tenant, Role::Technician);
    }

    private function today(): string
    {
        return now($this->tenant->timezone)->toDateString();
    }

    private function as(User $user): static
    {
        return $this->forgetGuards()->actingAsUser($user);
    }

    private function category(): int
    {
        return $this->inTenant($this->tenant, fn () => ExpenseCategory::query()->value('id') ?? ExpenseCategory::create(['name' => 'Petrol'])->id);
    }

    /** The office pays the technician. */
    private function pay(int $amount, string $method = 'cash', array $extra = []): TestResponse
    {
        return $this->as($this->accountant)->postJson('/api/v1/accounts/advances', $extra + [
            'technician_id' => $this->tech->id, 'amount' => $amount, 'given_on' => $this->today(), 'method' => $method,
        ]);
    }

    /** The technician adds an expense; the office approves it. */
    private function spend(int $amount): int
    {
        $this->punchIn($this->tech);
        $id = $this->as($this->tech)->postJson('/api/v1/my/expenses', ['expense_category_id' => $this->category(), 'claim_date' => $this->today(), 'amount' => $amount, 'description' => 'Gas refill'])
            ->assertCreated()->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/expense-claims/{$id}/approve")->assertOk();

        return $id;
    }

    private function summaryUrl(): string
    {
        return '/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today();
    }

    private function balance(): int
    {
        return $this->as($this->accountant)->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->json('data.cash_in_hand');
    }

    public function test_paid_250_spent_400_the_office_pays_the_150_it_owes(): void
    {
        $this->pay(25000, 'cash', ['note' => 'For the Kochi jobs'])->assertCreated()->assertJsonPath('data.technician.id', $this->tech->id);
        $this->spend(40000);
        $this->as($this->accountant)->getJson($this->summaryUrl())->assertOk()
            ->assertJsonPath('data.advances', 25000)
            ->assertJsonPath('data.advance_rows.0.note', 'For the Kochi jobs')
            ->assertJsonPath('data.expenses', 40000)
            ->assertJsonPath('data.expected_in_hand', -15000);
        $this->assertSame(-15000, $this->balance());

        // Nothing to hand over; the office pays the ₹150 and nothing is owed either way.
        $close = $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 0])
            ->assertCreated()->assertJsonPath('data.total_advances', 25000)->assertJsonPath('data.expected_in_hand', -15000)->json('data.id');
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 0])
            ->assertOk()->assertJsonPath('data.discrepancy_amount', 0)->assertJsonPath('data.closing_balance', -15000)->assertJsonPath('data.status', 'closed');
        // Paying it against that handover settles it there: no more than is owed.
        $this->pay(15001, 'cash', ['cash_close_id' => $close])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay(15000, 'cash', ['cash_close_id' => $close])->assertCreated();
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertOk()
            ->assertJsonPath('data.close.total_advances', 40000)->assertJsonPath('data.close.expected_in_hand', 0)
            ->assertJsonPath('data.close.closing_balance', 0)->assertJsonPath('data.close.status', 'closed');
        $this->pay(100, 'cash', ['cash_close_id' => $close])->assertStatus(422)->assertJsonValidationErrors('cash_close_id');
        $this->assertSame(0, $this->balance());
        Carbon::setTestNow(now()->addDay());
        $this->getJson($this->summaryUrl())->assertJsonPath('data.opening_balance', 0);
        Carbon::setTestNow();

        // Only the bill is a company expense; the ₹250 and ₹150 were payments to the technician.
        $this->assertSame(40000, (int) $this->inTenant($this->tenant, fn () => Expense::sum('amount')));
        // The drawer paid out ₹400 in all.
        $this->getJson('/api/v1/books/day-close?date='.$this->today())->assertJsonPath('data.flows.advances', 40000);
        $balances = $this->getJson('/api/v1/books/overview')->json('data.balances');
        $this->assertSame(-40000, $balances['cash_book']);
        $this->assertSame(0, $balances['with_technicians']);
    }

    public function test_what_the_office_owes_can_be_carried_to_the_next_close(): void
    {
        $this->pay(25000)->assertCreated();
        $this->spend(40000);
        $close = $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 0])->json('data.id');
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 0])->assertOk();

        // The next day they collect ₹1,000: ₹850 to hand over.
        Carbon::setTestNow(now()->addDay());
        $this->inTenant($this->tenant, function () {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => now()->toDateString(), 'service_type' => 'on_site',
                'start_time' => now(), 'end_time' => now(), 'status' => 'completed', 'labour_charge' => 100000, 'total_charge' => 100000]);
            app(PaymentService::class)->recordOffline(app(InvoiceService::class)->syncForJob($job), 100000, 'cash', ['collected_by' => $this->tech->id]);
        });
        $this->getJson($this->summaryUrl())->assertJsonPath('data.opening_balance', -15000)->assertJsonPath('data.expected_in_hand', 85000);
        Carbon::setTestNow();
    }

    public function test_paid_250_spent_250_nothing_is_owed(): void
    {
        $this->pay(25000)->assertCreated();
        $this->spend(25000);
        $this->as($this->accountant)->getJson($this->summaryUrl())->assertJsonPath('data.expected_in_hand', 0);
        $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 0])->assertCreated();
        $this->assertSame(0, $this->balance());
    }

    public function test_paid_500_spent_350_the_office_takes_150(): void
    {
        $this->pay(50000)->assertCreated();
        $this->spend(35000);
        $close = $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 15000])
            ->assertCreated()->assertJsonPath('data.expected_in_hand', 15000)->json('data.id');
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 15000])->assertOk();
        $this->postJson("/api/v1/accounts/cash-close/{$close}/deposit", ['amount' => 15000, 'deposited_to' => 'office', 'deposit_date' => $this->today()])->assertCreated();
        $this->assertSame(0, $this->balance());
    }

    public function test_a_payment_by_upi_moves_money_from_the_bank_and_the_books_balance(): void
    {
        $this->pay(40000, 'upi', ['reference_no' => 'UPI-9'])->assertCreated();
        $this->as($this->accountant);
        $balances = $this->getJson('/api/v1/books/overview')->json('data.balances');
        $this->assertSame(40000, $balances['cash_book']);
        $this->assertSame(40000, $balances['with_technicians']);
        $this->assertSame(0, $balances['cash']);

        $register = $this->getJson('/api/v1/books/register?from='.$this->today().'&to='.$this->today())->assertOk()->json('data');
        $row = collect($register['days'][0]['transfers'])->firstWhere('technician_id', $this->tech->id);
        $this->assertSame([40000, 40000], [$row['cash_in'], $row['bank_out']]);
        // It never passed through the drawer.
        $this->getJson('/api/v1/books/day-close?date='.$this->today())->assertJsonPath('data.flows.advances', 0);

        $tb = $this->getJson('/api/v1/books/accounts')->assertOk()->json('data');
        $this->assertSame($tb['totals']['closing_dr'], $tb['totals']['closing_cr']);
        $old = $this->getJson('/api/v1/books/ledger?book=cash')->json('data');
        $new = $this->getJson('/api/v1/books/accounts/ledger?account=cash')->json('data');
        $this->assertSame($old['closing'], $new['closing']);
    }

    public function test_a_payment_is_removed_while_no_close_holds_it(): void
    {
        $id = $this->pay(10000)->json('data.id');
        $this->as($this->admin);
        $close = $this->postJson('/api/v1/accounts/cash-close', ['technician_id' => $this->tech->id, 'date' => $this->today(), 'amount_confirmed' => 10000])
            ->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/accounts/advances/{$id}")->assertStatus(422);

        $this->postJson("/api/v1/accounts/cash-close/{$close}/revert", ['reason' => 'Wrong amount'])->assertOk();
        $this->deleteJson("/api/v1/accounts/advances/{$id}")->assertOk();
        $this->getJson($this->summaryUrl())->assertJsonPath('data.advances', 0)->assertJsonPath('data.expected_in_hand', 0);
    }

    public function test_an_expense_entered_for_a_technician_comes_off_what_they_hand_over(): void
    {
        $add = fn (int $amount, array $extra = []) => $this->as($this->accountant)->postJson('/api/v1/expenses', $extra + [
            'user_id' => $this->tech->id, 'expense_category_id' => $this->category(), 'expense_date' => $this->today(),
            'amount' => $amount, 'payment_method' => 'cash',
        ]);
        $this->pay(200000)->assertCreated();
        $id = $add(50000)->assertCreated()->json('data.id');
        $add(900, ['user_id' => $this->accountant->id])->assertCreated();
        // Their bill is an expense too: both come off the cash the office gave them.
        $this->spend(35000);
        $this->as($this->accountant)->getJson($this->summaryUrl())->assertJsonCount(1, 'data.office_expenses')
            ->assertJsonPath('data.office_expenses.0.locked', false)
            ->assertJsonPath('data.advances', 200000)->assertJsonPath('data.expenses', 85000)->assertJsonPath('data.expected_in_hand', 115000);
        $this->assertSame(115000, $this->balance());

        $close = $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', ['date' => $this->today(), 'amount_confirmed' => 115000])
            ->assertCreated()->assertJsonPath('data.total_advances', 200000)->assertJsonPath('data.total_expenses', 85000)->json('data.id');
        // Until the handover is checked, correcting, adding or removing an entry corrects it.
        $this->as($this->accountant)->patchJson("/api/v1/expenses/{$id}", ['amount' => 60000])->assertOk();
        $second = $add(2000, ['cash_close_id' => $close])->assertCreated()->json('data.id');
        $this->getJson("/api/v1/accounts/cash-close/{$close}")
            ->assertJsonPath('data.close.total_expenses', 97000)->assertJsonPath('data.close.expected_in_hand', 103000);
        $this->deleteJson("/api/v1/expenses/{$second}")->assertOk();
        $this->assertSame(105000, $this->balance());

        // Once checked, its money is locked.
        $this->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 105000])->assertOk();
        $this->patchJson("/api/v1/expenses/{$id}", ['amount' => 1000])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->deleteJson("/api/v1/expenses/{$id}")->assertStatus(422);
        $this->patchJson("/api/v1/expenses/{$id}", ['description' => 'Spares'])->assertOk();

        // Reverting the handover frees it.
        $this->as($this->admin)->postJson("/api/v1/accounts/cash-close/{$close}/revert", ['reason' => 'Wrong amount'])->assertOk();
        $this->as($this->accountant)->deleteJson("/api/v1/expenses/{$id}")->assertOk();
        $this->assertSame(165000, $this->balance());
    }

    public function test_only_the_office_pays_and_only_technicians(): void
    {
        $this->as($this->tech)->postJson('/api/v1/accounts/advances', ['technician_id' => $this->tech->id, 'amount' => 1000, 'given_on' => $this->today(), 'method' => 'cash'])
            ->assertForbidden();
        $this->as($this->accountant)->postJson('/api/v1/accounts/advances', ['technician_id' => $this->accountant->id, 'amount' => 1000, 'given_on' => $this->today(), 'method' => 'cash'])
            ->assertStatus(422)->assertJsonValidationErrors('technician_id');
        $this->postJson('/api/v1/accounts/advances', ['technician_id' => $this->tech->id, 'amount' => 1000, 'given_on' => now()->addDays(3)->toDateString(), 'method' => 'cash'])
            ->assertStatus(422)->assertJsonValidationErrors('given_on');
        $this->postJson('/api/v1/accounts/advances', ['technician_id' => $this->tech->id, 'amount' => 1000, 'given_on' => $this->today(), 'method' => 'card'])
            ->assertStatus(422)->assertJsonValidationErrors('method');

        // A closed office day can't take one.
        $this->as($this->admin)->postJson('/api/v1/books/day-close', ['date' => $this->today(), 'opening_cash' => 0, 'counted_cash' => 0])->assertCreated();
        $this->pay(1000)->assertStatus(422);
    }
}
