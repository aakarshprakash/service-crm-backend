<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Financial years: a year that starts in any month, and new books that keep the earlier ones viewable. */
class FinancialYearTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'from=2026-12-01&to=2026-12-31';

    private const NEW = 'from=2027-01-01&to=2027-01-31';

    private const ACROSS = 'from=2026-12-01&to=2027-01-31';

    private Tenant $tenant;

    private User $admin;

    private ExpenseCategory $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->tenant->forceFill(['gstin' => '32BGKPA0180J1ZT', 'state' => 'Kerala'])->save();
        $this->actingAsUser($this->admin);
        $this->fuel = $this->inTenant($this->tenant, fn () => ExpenseCategory::where('name', 'Fuel & travel')->firstOrFail());

        // Books from 1 September 2026 at zero. December: a ₹1,180 GST bill with ₹800 paid, ₹300 fuel, ₹400 banked.
        $this->travelTo('2026-12-10 06:30:00');
        $this->putJson('/api/v1/books/opening', ['date' => '2026-09-01', 'cash' => 0, 'bank' => 0])->assertOk();
        $this->entries(118000, 80000, 30000, 'Asha', '9811122233');
        $this->postJson('/api/v1/books/transfers', ['transfer_date' => '2026-12-10', 'direction' => 'cash_to_bank', 'amount' => 40000])->assertCreated();
        // January: a ₹590 bill paid in full, ₹100 fuel.
        $this->travelTo('2027-01-05 06:30:00');
        $this->entries(59000, 59000, 10000, 'Binu', '9811122244');
    }

    private function entries(int $bill, int $paid, int $fuel, string $name, string $phone): void
    {
        $this->postJson('/api/v1/walk-in-bills', [
            'customer' => ['name' => $name, 'phone' => $phone], 'is_gst' => true,
            'items' => [['type' => 'service', 'description' => 'Gas top-up', 'quantity' => 1, 'unit_price' => $bill]],
            'payment_method' => 'cash', 'amount_paid' => $paid,
        ])->assertCreated();
        $this->postJson('/api/v1/expenses', ['expense_date' => now('Asia/Kolkata')->toDateString(), 'expense_category_id' => $this->fuel->id, 'amount' => $fuel, 'payment_method' => 'cash', 'paid_to' => 'HP pump'])->assertCreated();
    }

    private function startNewBooks(int $cash = 0, int $bank = 0): void
    {
        $this->putJson('/api/v1/books/opening', ['date' => '2027-01-01', 'cash' => $cash, 'bank' => $bank, 'start_new' => true])->assertOk();
    }

    private function read(string $path): array
    {
        return $this->getJson("/api/v1/books/{$path}")->assertOk()->json('data');
    }

    private function account(array $tb, string $code): array
    {
        return collect($tb['accounts'])->firstWhere('code', $code) ?? ['opening' => 0, 'debit' => 0, 'credit' => 0, 'closing' => 0];
    }

    public function test_starting_new_books_leaves_the_old_year_exactly_as_it_was(): void
    {
        $paths = ['accounts?'.self::OLD, 'accounts/customers?'.self::OLD, 'ledger?book=cash&'.self::OLD, 'ledger?book=bank&'.self::OLD,
            'register?'.self::OLD, 'accounts/ledger?account=cash&'.self::OLD, 'accounts/ledger?account=gst&'.self::OLD];
        $tidy = fn (array $d) => array_diff_key($d, ['opening_date' => 1, 'opening_settings' => 1]);
        $before = array_map(fn ($p) => $tidy($this->read($p)), $paths);
        $this->assertSame(10000, $before[2]['closing']);

        $this->startNewBooks();

        foreach ($paths as $i => $p) {
            $this->assertSame($before[$i], $tidy($this->read($p)), $p);
        }
    }

    public function test_new_books_start_from_their_own_opening_and_carry_what_customers_owe(): void
    {
        $this->startNewBooks(5000, 7000);
        $tb = $this->read('accounts?'.self::NEW);

        $this->assertSame($tb['totals']['closing_dr'], $tb['totals']['closing_cr']);
        $this->assertSame(5000 + 59000 - 10000, $this->account($tb, 'cash')['closing']);
        $this->assertSame(7000, $this->account($tb, 'bank')['closing']);
        $this->assertSame(38000, $this->account($tb, 'debtors')['closing']);
        $this->assertSame(-50000, $this->account($tb, 'sales_walkin')['closing']);
        $this->assertSame(-9000, $this->account($tb, 'gst')['closing']);
        $this->assertSame(['income' => 50000, 'expenses' => 10000], $tb['profit']);

        $this->assertSame(5000, $this->read('ledger?book=cash&'.self::NEW)['opening']);
        $this->assertSame(54000, $this->read('overview')['balances']['cash_book']);

        $register = $this->read('register?from=2026-12-31&to=2027-01-05');
        $this->assertSame(['cash' => 10000, 'bank' => 40000], $register['days'][0]['closing']);
        $this->assertSame(['cash' => 5000, 'bank' => 7000], $register['days'][1]['opening']);
        $this->assertSame(['cash' => 54000, 'bank' => 7000], $register['closing']);
    }

    public function test_a_period_across_the_new_start_still_balances(): void
    {
        $this->startNewBooks();
        $tb = $this->read('accounts?'.self::ACROSS);
        $new = $this->read('accounts?'.self::NEW);

        $this->assertSame($tb['totals']['debit'], $tb['totals']['credit']);
        $this->assertSame($tb['totals']['closing_dr'], $tb['totals']['closing_cr']);
        // Income and expenses of both parts count; balances end where the new books say.
        $this->assertSame(['income' => 150000, 'expenses' => 40000], $tb['profit']);
        foreach (['cash', 'bank', 'debtors', 'gst'] as $code) {
            $this->assertSame($this->account($new, $code)['closing'], $this->account($tb, $code)['closing'], $code);
        }
        // Each account's own ledger ends at its trial balance figure, and the cash and bank books agree.
        foreach (collect($tb['accounts'])->filter(fn ($a) => $a['debit'] || $a['credit']) as $a) {
            $this->assertSame($a['closing'], $this->read("accounts/ledger?account={$a['code']}&".self::ACROSS)['closing'], $a['code']);
        }
        foreach (['cash', 'bank'] as $book) {
            $this->assertSame($this->account($tb, $book)['closing'], $this->read("ledger?book={$book}&".self::ACROSS)['closing']);
        }
    }

    public function test_a_new_financial_year_carries_balances_forward_and_restarts_income_and_expenses(): void
    {
        $this->putJson('/api/v1/books/years', ['start_month' => 1])->assertOk();
        $tb = $this->read('accounts?'.self::NEW);

        $this->assertSame(10000, $this->account($tb, 'cash')['opening']);
        $this->assertSame(40000, $this->account($tb, 'bank')['opening']);
        $this->assertSame(38000, $this->account($tb, 'debtors')['opening']);
        $this->assertSame(0, $this->account($tb, 'sales_walkin')['opening']);
        $this->assertSame(0, $this->account($tb, "expense:{$this->fuel->id}")['opening']);
        // ₹1,000 of sales less ₹300 of fuel, a credit.
        $this->assertSame(-70000, $this->account($tb, 'retained')['opening']);
        $this->assertSame($tb['totals']['opening_dr'], $tb['totals']['opening_cr']);
        $this->assertSame($tb['totals']['closing_dr'], $tb['totals']['closing_cr']);
        $this->assertSame(-70000, $this->read('accounts/ledger?account=retained&'.self::NEW)['closing']);

        // April to March: January is in the same year, so income keeps adding up.
        $this->putJson('/api/v1/books/years', ['start_month' => 4])->assertOk();
        $tb = $this->read('accounts?'.self::NEW);
        $this->assertSame(-100000, $this->account($tb, 'sales_walkin')['opening']);
        $this->assertSame(0, $this->account($tb, 'retained')['opening']);
    }

    public function test_the_years_to_choose_from_follow_the_start_month(): void
    {
        $this->assertSame([['label' => '2026-27', 'from' => '2026-04-01', 'to' => '2027-03-31', 'current' => true, 'closed' => false]], $this->read('years')['years']);

        $this->putJson('/api/v1/books/years', ['start_month' => 1])->assertOk()->assertJsonPath('data.start_month', 1)->assertJsonPath('data.years', [
            ['label' => '2027', 'from' => '2027-01-01', 'to' => '2027-12-31', 'current' => true, 'closed' => false],
            ['label' => '2026', 'from' => '2026-01-01', 'to' => '2026-12-31', 'current' => false, 'closed' => false],
        ]);
        $this->putJson('/api/v1/books/years', ['start_month' => 13])->assertStatus(422);

        // Saving opening balances keeps the chosen month.
        $this->startNewBooks();
        $this->assertSame(1, $this->read('years')['start_month']);
        $this->assertSame(['2026-09-01', '2027-01-01'], array_column($this->read('years')['openings'], 'date'));
    }

    public function test_new_books_can_be_undone_and_must_start_after_the_earlier_ones(): void
    {
        $before = $this->read('accounts?'.self::NEW);
        $this->putJson('/api/v1/books/opening', ['date' => '2026-08-01', 'cash' => 0, 'bank' => 0, 'start_new' => true])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->startNewBooks();
        // Correcting the new opening keeps the earlier one, and can't be moved before it.
        $this->putJson('/api/v1/books/opening', ['date' => '2026-09-01', 'cash' => 0, 'bank' => 0])->assertStatus(422);
        $this->putJson('/api/v1/books/opening', ['date' => '2027-01-01', 'cash' => 2000, 'bank' => 0])->assertOk();
        $this->assertCount(2, $this->read('years')['openings']);

        $this->deleteJson('/api/v1/books/opening')->assertOk();
        $this->assertSame($before, $this->read('accounts?'.self::NEW));
        $this->deleteJson('/api/v1/books/opening')->assertStatus(422);
    }

    public function test_only_staff_who_manage_expenses_change_the_year(): void
    {
        $this->forgetGuards();
        $this->actingAsUser($this->makeUser($this->tenant, Role::Technician));
        $this->getJson('/api/v1/books/years')->assertForbidden();
        $this->putJson('/api/v1/books/years', ['start_month' => 1])->assertForbidden();
        $this->deleteJson('/api/v1/books/opening')->assertForbidden();
    }
}
