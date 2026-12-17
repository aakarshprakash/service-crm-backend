<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CashClose;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GeneralLedgerService;
use App\Services\InvoiceService;
use App\Services\LedgerService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The office wallet: money given to a technician only for expenses. It pays their claims first, still with approval,
 * and it is never part of the cash they hand over.
 */
class WalletTest extends TestCase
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
        $this->punchIn($this->tech);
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

    private function entry(string $type, int $amount, string $method = 'cash', array $extra = []): TestResponse
    {
        return $this->as($this->accountant)->postJson('/api/v1/accounts/wallet', $extra + [
            'technician_id' => $this->tech->id, 'type' => $type, 'amount' => $amount, 'entry_date' => $this->today(), 'method' => $method,
        ]);
    }

    private function claim(int $amount): TestResponse
    {
        return $this->as($this->tech)->postJson('/api/v1/my/expenses', [
            'expense_category_id' => $this->category(), 'claim_date' => $this->today(), 'amount' => $amount, 'description' => 'Petrol',
        ]);
    }

    private function decide(int $id, string $action = 'approve'): TestResponse
    {
        return $this->as($this->accountant)->postJson("/api/v1/expense-claims/{$id}/{$action}", $action === 'reject' ? ['note' => 'No bill'] : []);
    }

    private function collect(int $amount): void
    {
        $this->inTenant($this->tenant, function () use ($amount) {
            $job = $this->makeJob($this->tenant, $this->makeCustomer($this->tenant), $this->tech);
            $job->visits()->create(['technician_id' => $this->tech->id, 'visit_date' => now()->toDateString(), 'service_type' => 'on_site',
                'start_time' => now(), 'end_time' => now(), 'status' => 'completed', 'labour_charge' => $amount, 'total_charge' => $amount]);
            app(PaymentService::class)->recordOffline(app(InvoiceService::class)->syncForJob($job), $amount, 'cash', ['collected_by' => $this->tech->id]);
        });
    }

    private function summary(): TestResponse
    {
        return $this->as($this->accountant)->getJson('/api/v1/accounts/cash-summary?technician_id='.$this->tech->id.'&date='.$this->today())->assertOk();
    }

    private function wallet(): array
    {
        return $this->as($this->accountant)->getJson('/api/v1/accounts/wallet?technician_id='.$this->tech->id)->assertOk()->json('data.wallet');
    }

    private function closeDay(int $amount, array $extra = []): TestResponse
    {
        return $this->as($this->tech)->postJson('/api/v1/accounts/cash-close', $extra + ['date' => $this->today(), 'amount_confirmed' => $amount]);
    }

    public function test_wallet_money_is_never_part_of_the_hand_over(): void
    {
        $this->summary()->assertJsonPath('data.wallet', null);
        $this->entry('topup', 27000, 'cash', ['note' => 'For petrol'])->assertCreated();
        $this->collect(100000);

        $this->summary()->assertJsonPath('data.expected_in_hand', 100000)->assertJsonPath('data.advances', 0)
            ->assertJsonPath('data.wallet.opening', 0)->assertJsonPath('data.wallet.added', 27000)->assertJsonPath('data.wallet.closing', 27000)
            ->assertJsonPath('data.wallet.rows.0.note', 'For petrol');
        $this->closeDay(100000)->assertCreated()->assertJsonPath('data.expected_in_hand', 100000)->assertJsonPath('data.total_advances', 0);

        // Wallet money alone is not a hand-over.
        Carbon::setTestNow(now()->addDay());
        $this->inTenant($this->tenant, fn () => CashClose::query()->update(['total_deposited' => 100000]));
        $this->summary()->assertJsonPath('data.wallet.opening', 27000)->assertJsonPath('data.wallet.added', 0)->assertJsonPath('data.wallet.closing', 27000);
        Carbon::setTestNow();
    }

    public function test_a_claim_the_wallet_covers_is_approved_from_it_and_the_hand_over_stays(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $this->collect(100000);
        $id = $this->claim(27000)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.wallet_amount', 27000)->json('data.id');

        // Waiting: held, not yet spent, and no expense booked.
        $this->assertSame(['balance' => 27000, 'held' => 27000, 'available' => 0], $this->wallet());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Expense::count()));
        $this->summary()->assertJsonPath('data.expected_in_hand', 100000)->assertJsonCount(0, 'data.expense_claims')
            ->assertJsonPath('data.wallet.held', 27000)->assertJsonPath('data.wallet.spent', 0)->assertJsonPath('data.wallet.closing', 27000);

        // It doesn't hold up the cash close: the cash isn't involved.
        $close = $this->closeDay(100000)->assertCreated()->json('data.id');
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 100000])->assertOk();

        $this->decide($id)->assertOk();
        $this->assertSame(['balance' => 0, 'held' => 0, 'available' => 0], $this->wallet());
        $this->assertSame(27000, (int) $this->inTenant($this->tenant, fn () => Expense::sum('amount')));
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 100000)
            ->assertJsonPath('data.close.total_expenses', 0)->assertJsonPath('data.wallet.spent', 27000)->assertJsonPath('data.wallet.closing', 0);
    }

    public function test_what_the_wallet_cannot_cover_comes_off_the_hand_over(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $this->collect(100000);
        $id = $this->claim(30000)->assertCreated()->assertJsonPath('data.amount', 30000)->assertJsonPath('data.wallet_amount', 27000)->json('data.id');
        $this->summary()->assertJsonPath('data.expenses', 3000)->assertJsonPath('data.expected_in_hand', 97000)
            ->assertJsonPath('data.expense_claims.0.amount', 3000)->assertJsonPath('data.expense_claims.0.claim_amount', 30000)
            ->assertJsonPath('data.expense_claims.0.wallet_amount', 27000);

        $close = $this->closeDay(97000)->assertCreated()->assertJsonPath('data.total_expenses', 3000)->json('data.id');
        // Part of it is in this cash, so it is decided first.
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 97000])->assertStatus(422);
        $this->decide($id)->assertOk();
        $this->as($this->accountant)->patchJson("/api/v1/accounts/cash-close/{$close}/verify", ['amount_verified' => 97000])->assertOk()->assertJsonPath('data.discrepancy_amount', 0);
        $this->assertSame(['balance' => 0, 'held' => 0, 'available' => 0], $this->wallet());
        // One expense, for the whole bill.
        $this->assertSame([30000], $this->inTenant($this->tenant, fn () => Expense::pluck('amount')->all()));
        $this->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertJsonPath('data.cash_in_hand', 97000);
    }

    public function test_rejecting_frees_the_wallet_and_puts_the_rest_back_on_the_hand_over(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $this->collect(100000);
        $id = $this->claim(30000)->json('data.id');
        $close = $this->closeDay(97000)->json('data.id');
        $this->decide($id, 'reject')->assertOk();
        $this->assertSame(['balance' => 27000, 'held' => 0, 'available' => 27000], $this->wallet());
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 100000)->assertJsonPath('data.close.total_expenses', 0);
    }

    public function test_two_claims_cannot_use_the_same_money(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $first = $this->claim(20000)->assertJsonPath('data.wallet_amount', 20000)->json('data.id');
        $this->claim(20000)->assertJsonPath('data.wallet_amount', 7000);
        $this->claim(5000)->assertJsonPath('data.wallet_amount', 0);

        // Deleting one frees its money for the next claim; the others keep the split they were made with.
        $this->as($this->tech)->deleteJson("/api/v1/my/expenses/{$first}")->assertOk();
        $this->assertSame(['balance' => 27000, 'held' => 7000, 'available' => 20000], $this->wallet());
        $this->claim(1000)->assertJsonPath('data.wallet_amount', 1000);
    }

    public function test_changing_a_waiting_claim_splits_it_again_only_when_the_amount_changes(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $id = $this->claim(30000)->json('data.id');
        $this->entry('topup', 10000)->assertCreated();
        $edit = fn (User $by, string $url, int $amount) => $this->as($by)->patchJson($url, [
            'expense_category_id' => $this->category(), 'claim_date' => $this->today(), 'amount' => $amount, 'description' => 'Petrol and toll',
        ])->assertOk();

        // A top-up since then doesn't move the split on its own.
        $edit($this->tech, "/api/v1/my/expenses/{$id}", 30000)->assertJsonPath('data.wallet_amount', 27000);
        $edit($this->tech, "/api/v1/my/expenses/{$id}", 40000)->assertJsonPath('data.wallet_amount', 37000);
        $edit($this->accountant, "/api/v1/expense-claims/{$id}", 35000)->assertJsonPath('data.wallet_amount', 35000);
        $this->assertSame(['balance' => 37000, 'held' => 35000, 'available' => 2000], $this->wallet());
    }

    public function test_the_office_correcting_a_claim_in_a_handover_moves_only_the_cash_part(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $this->collect(100000);
        $id = $this->claim(30000)->json('data.id');
        $close = $this->closeDay(97000)->json('data.id');
        $edit = fn (int $amount) => $this->as($this->accountant)->patchJson("/api/v1/expense-claims/{$id}", [
            'expense_category_id' => $this->category(), 'claim_date' => $this->today(), 'amount' => $amount,
        ])->assertOk();

        $edit(32000)->assertJsonPath('data.cash_close_id', $close);
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 95000)->assertJsonPath('data.close.total_expenses', 5000);
        // Now the wallet pays all of it: it leaves the handover.
        $edit(25000)->assertJsonPath('data.wallet_amount', 25000)->assertJsonPath('data.cash_close_id', null);
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 100000)->assertJsonPath('data.close.total_expenses', 0);
        $this->getJson('/api/v1/accounts/ledger?technician_id='.$this->tech->id)->assertJsonPath('data.cash_in_hand', 100000);
    }

    public function test_an_expense_the_office_adds_uses_the_wallet_first_too(): void
    {
        $this->entry('topup', 27000)->assertCreated();
        $this->collect(100000);
        $close = $this->closeDay(100000)->json('data.id');
        $add = fn (int $amount) => $this->as($this->accountant)->postJson('/api/v1/expense-claims', [
            'user_id' => $this->tech->id, 'expense_category_id' => $this->category(), 'amount' => $amount, 'claim_date' => $this->today(), 'paid_by' => 'cash', 'cash_close_id' => $close,
        ])->assertCreated();

        $add(20000)->assertJsonPath('data.wallet_amount', 20000)->assertJsonPath('data.cash_close_id', null)->assertJsonPath('data.status', 'approved');
        $id = $add(10000)->assertJsonPath('data.wallet_amount', 7000)->assertJsonPath('data.cash_close_id', $close)->json('data.id');
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 97000);

        // Undoing that approval holds the money again instead of freeing it.
        $this->postJson("/api/v1/expense-claims/{$id}/revert", ['reason' => 'Wrong bill'])->assertOk();
        $this->assertSame(['balance' => 7000, 'held' => 7000, 'available' => 0], $this->wallet());
        $this->getJson("/api/v1/accounts/cash-close/{$close}")->assertJsonPath('data.close.expected_in_hand', 97000);
    }

    public function test_only_free_money_is_returned_or_removed(): void
    {
        $topup = $this->entry('topup', 27000)->json('data.id');
        $id = $this->claim(20000)->json('data.id');
        $this->entry('return', 8000)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->entry('return', 7000)->assertCreated();
        $this->assertSame(['balance' => 20000, 'held' => 20000, 'available' => 0], $this->wallet());
        $this->deleteJson("/api/v1/accounts/wallet/{$topup}")->assertStatus(422)->assertJsonValidationErrors('wallet');

        $this->decide($id, 'reject')->assertOk();
        $back = $this->getJson('/api/v1/accounts/wallet?technician_id='.$this->tech->id)->json('data.entries');
        $this->assertSame([20000, 27000], array_column($back, 'balance'));
        $this->deleteJson('/api/v1/accounts/wallet/'.collect($back)->firstWhere('type', 'return')['id'])->assertOk();
        $this->deleteJson("/api/v1/accounts/wallet/{$topup}")->assertOk();
        $this->summary()->assertJsonPath('data.wallet', null);
    }

    /** Wallet cash is still the company's: office + technicians + wallets is always the cash book's balance. */
    public function test_the_books_agree_whatever_the_wallet_does(): void
    {
        $this->entry('topup', 50000, 'upi', ['reference_no' => 'UPI-1'])->assertCreated();
        $this->entry('topup', 20000)->assertCreated();
        $this->entry('return', 5000, 'bank_transfer')->assertCreated();
        $this->entry('return', 3000)->assertCreated();
        $this->collect(100000);
        $this->decide($this->claim(40000)->json('data.id'))->assertOk();
        $this->claim(5000)->assertCreated();

        $this->as($this->accountant);
        $balances = $this->getJson('/api/v1/books/overview')->assertOk()->json('data.balances');
        $this->assertSame(22000, $balances['in_wallets']);
        $this->assertSame(100000, $balances['with_technicians']);
        $this->assertSame(-45000, $balances['bank']);
        $this->assertSame(-17000, $balances['cash']); // the drawer: 200 out, 30 back
        $this->assertSame($balances['cash_book'], $balances['cash'] + $balances['with_technicians'] + $balances['in_wallets']);

        $this->getJson('/api/v1/books/day-close?date='.$this->today())->assertJsonPath('data.flows.advances', 20000)
            ->assertJsonPath('data.flows.from_technicians', 3000)->assertJsonPath('data.flows.cash_expenses', 0);

        $register = $this->getJson('/api/v1/books/register?from='.$this->today().'&to='.$this->today())->assertOk()->json('data');
        $this->assertSame([['topup', 20000], ['return', 3000]], array_map(fn ($w) => [$w['type'], $w['amount']], $register['days'][0]['wallet']));
        $this->assertSame(22000, $register['cash_now']['in_wallets']);
        $this->assertSame($balances['cash_book'], $register['closing']['cash']);
        $this->assertSame($balances['bank'], $register['closing']['bank']);

        $tb = $this->getJson('/api/v1/books/accounts')->assertOk()->json('data');
        $this->assertSame($tb['totals']['closing_dr'], $tb['totals']['closing_cr']);
        $this->inTenant($this->tenant, function () use ($balances) {
            foreach (['cash' => $balances['cash_book'], 'bank' => $balances['bank']] as $book => $expected) {
                $this->assertSame($expected, app(LedgerService::class)->netOfMovements($this->tenant, $book, $this->today(), $this->today()));
                $ledger = app(GeneralLedgerService::class)->account($this->tenant, $book, $this->today(), $this->today());
                $this->assertSame($expected, $ledger['closing']);
            }
        });
    }

    public function test_the_technician_sees_their_own_wallet_and_only_the_office_changes_it(): void
    {
        $other = $this->makeUser($this->tenant, Role::Technician);
        $this->as($this->tech)->getJson('/api/v1/my/expenses')->assertOk()->assertJsonPath('meta.wallet', null);
        $this->entry('topup', 27000)->assertCreated();
        $this->claim(5000);

        $this->as($this->tech)->getJson('/api/v1/my/expenses')->assertJsonPath('meta.wallet.available', 22000);
        $this->getJson('/api/v1/dashboard/technician')->assertOk()->assertJsonPath('data.wallet.available', 22000)->assertJsonPath('data.cash_in_hand', 0);
        // Asking for someone else's still gives their own.
        $this->getJson('/api/v1/accounts/wallet?technician_id='.$other->id)->assertOk()->assertJsonPath('data.technician.id', $this->tech->id);
        $body = ['technician_id' => $this->tech->id, 'type' => 'topup', 'amount' => 1000, 'entry_date' => $this->today(), 'method' => 'cash'];
        $this->postJson('/api/v1/accounts/wallet', $body)->assertForbidden();

        $this->as($this->accountant)->postJson('/api/v1/accounts/wallet', ['technician_id' => $this->accountant->id] + $body)->assertStatus(422)->assertJsonValidationErrors('technician_id');
        $this->postJson('/api/v1/accounts/wallet', ['entry_date' => now()->addDays(3)->toDateString()] + $body)->assertStatus(422)->assertJsonValidationErrors('entry_date');
        $overview = collect($this->getJson('/api/v1/accounts/overview')->assertOk()->json('data.technicians'))->keyBy('technician.id');
        $this->assertSame(22000, $overview[$this->tech->id]['wallet']['available']);
        $this->assertNull($overview[$other->id]['wallet']);

        // A closed office day can't take one.
        $this->as($this->admin)->postJson('/api/v1/books/day-close', ['date' => $this->today(), 'opening_cash' => 27000, 'counted_cash' => 0])->assertCreated();
        $this->entry('topup', 1000)->assertStatus(422)->assertJsonValidationErrors('entry_date');
    }

    public function test_another_company_cannot_touch_it(): void
    {
        $id = $this->entry('topup', 27000)->json('data.id');
        ['admin' => $stranger] = $this->makeTenant('other');
        $this->as($stranger)->getJson('/api/v1/accounts/wallet?technician_id='.$this->tech->id)->assertNotFound();
        $this->deleteJson("/api/v1/accounts/wallet/{$id}")->assertNotFound();
        $this->postJson('/api/v1/accounts/wallet', ['technician_id' => $this->tech->id, 'type' => 'topup', 'amount' => 1000, 'entry_date' => $this->today(), 'method' => 'cash'])
            ->assertStatus(422);
        $this->assertSame(27000, $this->wallet()['balance']);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => ExpenseClaim::count()));
    }
}
