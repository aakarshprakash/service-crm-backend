<?php

namespace App\Services;

use App\Models\CashAdvance;
use App\Models\CashDeposit;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\Income;
use App\Models\FundTransfer;
use App\Models\Invoice;
use App\Models\OfficeDayClose;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletEntry;
use App\Support\BookYears;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Accounts module (v2.1), on a simple cash basis:
 *  - Cash book: cash receipts, cash expenses and contra transfers.
 *  - Bank book: UPI / cheque / bank transfer / online receipts, non-cash expenses and transfers.
 *  - Receivables with aging, a period overview and a profit & loss statement.
 * Opening balances live in the tenant settings under `books.*` (see BookYears: starting new books keeps the earlier ones).
 */
class LedgerService
{
    public const BOOKS = ['cash', 'bank'];

    public function __construct(private BooksService $books) {}

    /** Payment methods that land in each book (credit is not money received). */
    public static function methodsFor(string $book): array
    {
        return $book === 'cash' ? ['cash'] : ['upi', 'cheque', 'bank_transfer', 'online'];
    }

    /** The newest opening balances. @return array{date: ?string, cash: int, bank: int} */
    public function opening(Tenant $tenant): array
    {
        return [
            'date' => $tenant->setting('books.opening_date'),
            'cash' => (int) $tenant->setting('books.opening_cash', 0),
            'bank' => (int) $tenant->setting('books.opening_bank', 0),
        ];
    }

    /**
     * Cash book or bank book for local dates from..to with opening and closing balances.
     *
     * @return array{book: string, from: string, to: string, opening: int, entries: list<array>, total_in: int, total_out: int, closing: int}
     */
    public function ledger(Tenant $tenant, string $book, string $from, string $to): array
    {
        $opening = BookYears::openingFor($tenant, $from);
        $since = $opening['date'];

        // Balance brought forward = opening balance + every movement after the opening date and before `from`.
        $before = CarbonImmutable::parse($from)->subDay()->toDateString();
        $carried = $opening[$book];
        if (! $since || $since <= $before) {
            $carried += $this->netBetween($tenant, $book, $since ?? '2000-01-01', $before);
        }

        $start = $since && $since > $from ? $since : $from;
        $entries = $start <= $to ? $this->movements($tenant, $book, $start, $to) : collect();
        foreach (BookYears::restarts($tenant, $start, $to) as $new) {
            $entries = $this->withRestart($entries, $new, $book, $carried);
        }
        $balance = $carried;
        $rows = $entries->map(function (array $e) use (&$balance) {
            $balance += $e['in'] - $e['out'];

            return $e + ['balance' => $balance];
        })->values()->all();

        $in = (int) $entries->sum('in');
        $out = (int) $entries->sum('out');

        return [
            'book' => $book, 'from' => $from, 'to' => $to, 'opening' => $carried, 'entries' => $rows,
            'total_in' => $in, 'total_out' => $out, 'closing' => $carried + $in - $out,
        ];
    }

    /** New books started inside the period: an entry that takes the balance to the new opening figure. */
    private function withRestart(Collection $entries, array $new, string $book, int $carried): Collection
    {
        [$old, $later] = $entries->partition(fn (array $e) => substr($e['at'], 0, 10) < $new['date']);
        $change = $new[$book] - ($carried + $this->net($old));
        $entry = [
            'at' => $new['date'].' 00:00', 'type' => 'adjustment', 'ref' => null, 'particulars' => 'New books started: opening balance',
            'method' => '', 'link' => ['opening' => true], 'in' => max(0, $change), 'out' => max(0, -$change),
        ];

        return $old->concat($change ? [$entry] : [])->concat($later)->values();
    }

    /** Current balance of a book (as of today, company timezone). */
    public function balance(Tenant $tenant, string $book): int
    {
        $today = CarbonImmutable::now($tenant->timezone)->toDateString();
        $opening = BookYears::openingFor($tenant, $today);
        $since = $opening['date'] ?? '2000-01-01';

        return $opening[$book] + ($since <= $today ? $this->netBetween($tenant, $book, $since, $today) : 0);
    }

    /**
     * What a book gained or lost between local dates (inclusive), added up by the database.
     *
     * The same figure as net(movements()), which reads every entry into memory: fine for the page being shown,
     * far too slow for "everything since the books opened", which every balance needs.
     */
    public function netBetween(Tenant $tenant, string $book, string $from, string $to): int
    {
        [$start, $end] = $this->books->bounds($from, $to, $tenant->timezone);
        $methods = self::methodsFor($book);

        $receipts = (int) Payment::query()->where('payments.status', 'success')->whereIn('payments.method', $methods)
            ->whereBetween('payments.paid_at', [$start, $end])
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')->sum('payments.amount');
        $income = (int) Income::query()->whereIn('payment_method', $methods)->whereBetween('income_date', [$from, $to])->sum('amount');
        $expenses = (int) Expense::query()->whereIn('payment_method', $methods)->whereBetween('expense_date', [$from, $to])->sum('amount');
        // Contra entries: into the bank from cash, or the other way round.
        $toBank = (int) FundTransfer::query()->where('direction', 'cash_to_bank')->whereBetween('transfer_date', [$from, $to])->sum('amount')
            + (int) CashDeposit::query()->where('deposited_to', 'bank')->whereBetween('deposit_date', [$from, $to])->sum('amount');
        $toCash = (int) FundTransfer::query()->where('direction', 'bank_to_cash')->whereBetween('transfer_date', [$from, $to])->sum('amount')
            + (int) CashAdvance::query()->where('method', '!=', 'cash')->whereBetween('given_on', [$from, $to])->sum('amount')
            // Wallet money paid from the bank, less what was returned to it.
            + (int) WalletEntry::query()->where('method', '!=', 'cash')->whereBetween('entry_date', [$from, $to])
                ->sum(DB::raw("CASE WHEN type = 'topup' THEN amount ELSE -amount END"));
        $moved = $book === 'bank' ? $toBank - $toCash : $toCash - $toBank;
        // Office cash counts that came out short or extra are posted to the cash book.
        $counts = $book === 'cash' ? (int) OfficeDayClose::query()->whereBetween('close_date', [$from, $to])->sum('difference') : 0;

        return $receipts + $income - $expenses + $moved + $counts;
    }

    /** The slow, entry-by-entry sum: kept so tests can hold netBetween() to it. */
    public function netOfMovements(Tenant $tenant, string $book, string $from, string $to): int
    {
        return $this->net($this->movements($tenant, $book, $from, $to));
    }

    private function net(Collection $movements): int
    {
        return (int) ($movements->sum('in') - $movements->sum('out'));
    }

    /** All movements in a book between local dates (inclusive), oldest first. */
    private function movements(Tenant $tenant, string $book, string $from, string $to): Collection
    {
        $tz = $tenant->timezone;
        [$start, $end] = $this->books->bounds($from, $to, $tz);
        $methods = self::methodsFor($book);

        $receipts = Payment::query()->where('payments.status', 'success')->whereIn('payments.method', $methods)
            ->whereBetween('payments.paid_at', [$start, $end])
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->get(['payments.id', 'payments.paid_at', 'payments.receipt_number', 'payments.reference_no', 'payments.method', 'payments.amount',
                'invoices.id as invoice_id', 'invoices.invoice_number', 'customers.name as customer'])
            ->map(fn ($p) => [
                'at' => CarbonImmutable::parse($p->paid_at)->timezone($tz)->format('Y-m-d H:i'),
                'type' => 'receipt',
                'ref' => $p->receipt_number ?? $p->reference_no,
                'particulars' => trim(($p->customer ?? 'Customer').' · '.$p->invoice_number),
                'method' => $p->method,
                'link' => ['invoice_id' => $p->invoice_id],
                'in' => (int) $p->amount,
                'out' => 0,
            ]);

        $expenses = Expense::query()->whereIn('payment_method', $methods)->whereBetween('expense_date', [$from, $to])
            ->with('category:id,name')->get()
            ->map(fn (Expense $e) => [
                'at' => $e->expense_date->format('Y-m-d').' 23:59',
                'type' => 'expense',
                'ref' => $e->reference_no,
                'particulars' => trim(($e->category?->name ?? 'Expense').($e->paid_to ? ' · '.$e->paid_to : '')),
                'method' => $e->payment_method,
                'link' => ['expense_id' => $e->id],
                'in' => 0,
                'out' => (int) $e->amount,
            ]);

        $transfers = FundTransfer::query()->whereBetween('transfer_date', [$from, $to])->get()
            ->map(function (FundTransfer $t) use ($book) {
                $intoThisBook = ($t->direction === 'cash_to_bank') === ($book === 'bank');

                return [
                    'at' => $t->transfer_date->format('Y-m-d').' 12:00',
                    'type' => 'transfer',
                    'ref' => $t->reference_no,
                    'particulars' => $t->direction === 'cash_to_bank' ? 'Cash deposited in bank' : 'Cash withdrawn from bank',
                    'method' => 'contra',
                    'link' => ['transfer_id' => $t->id],
                    'in' => $intoThisBook ? (int) $t->amount : 0,
                    'out' => $intoThisBook ? 0 : (int) $t->amount,
                ];
            });

        $manual = Income::query()->whereIn('payment_method', $methods)->whereBetween('income_date', [$from, $to])
            ->with('category:id,name')->get()
            ->map(fn (Income $i) => [
                'at' => $i->income_date->format('Y-m-d').' 12:00',
                'type' => 'income',
                'ref' => $i->reference_no,
                'particulars' => trim(($i->category?->name ?? 'Other income').($i->received_from ? ' · '.$i->received_from : '')),
                'method' => $i->payment_method,
                'link' => ['income_id' => $i->id],
                'in' => (int) $i->amount,
                'out' => 0,
            ]);

        // A technician paying collected cash straight into the bank: it leaves the cash book and enters the bank book.
        // Cash handed over at the office stays in the cash book, so it moves nothing.
        $deposits = $this->bankDeposits($from, $to)->map(fn (CashDeposit $d) => [
            'at' => $d->deposit_date->format('Y-m-d').' 18:00',
            'type' => 'transfer',
            'ref' => $d->reference_no,
            'particulars' => 'Cash deposited in bank by '.($d->technician?->name ?? 'technician'),
            'method' => 'contra',
            'link' => ['cash_close_id' => $d->cash_close_id],
            'in' => $book === 'bank' ? (int) $d->amount : 0,
            'out' => $book === 'cash' ? (int) $d->amount : 0,
        ]);

        // An advance paid to a technician from the bank: it leaves the bank and becomes cash they hold. A cash advance
        // stays in the cash book (the drawer to the technician), so it moves nothing.
        $advances = $this->bankAdvances($from, $to)->map(fn (CashAdvance $a) => [
            'at' => $a->given_on->format('Y-m-d').' 12:30',
            'type' => 'transfer',
            'ref' => $a->reference_no,
            'particulars' => 'Paid to '.($a->technician?->name ?? 'technician'),
            'method' => 'contra',
            'link' => ['technician_id' => $a->technician_id],
            'in' => $book === 'cash' ? (int) $a->amount : 0,
            'out' => $book === 'bank' ? (int) $a->amount : 0,
        ]);

        // The same for a technician's office wallet: from the bank it becomes cash they hold, and back when returned to it.
        $wallet = $this->bankWalletEntries($from, $to)->map(fn (WalletEntry $w) => [
            'at' => $w->entry_date->format('Y-m-d').' 12:30',
            'type' => 'transfer',
            'ref' => $w->reference_no,
            'particulars' => $w->particulars(),
            'method' => 'contra',
            'link' => ['technician_id' => $w->technician_id],
            'in' => $w->isTopup() === ($book === 'cash') ? $w->amount : 0,
            'out' => $w->isTopup() === ($book === 'cash') ? 0 : $w->amount,
        ]);

        // A short or extra office cash count is posted to the cash book, so the book keeps agreeing with the drawer.
        $counts = $book !== 'cash' ? collect() : $this->countDifferences($from, $to)->map(fn (OfficeDayClose $c) => [
            'at' => $c->close_date->format('Y-m-d').' 23:59',
            'type' => 'adjustment',
            'ref' => null,
            'particulars' => self::countParticulars($c),
            'method' => 'cash',
            'link' => ['office_close_date' => $c->close_date->format('Y-m-d')],
            'in' => max(0, $c->difference),
            'out' => max(0, -$c->difference),
        ]);

        return $receipts->concat($manual)->concat($expenses)->concat($transfers)->concat($deposits)->concat($advances)->concat($wallet)->concat($counts)->sortBy('at')->values();
    }

    /** Office day closes whose count didn't match, between local dates. */
    private function countDifferences(string $from, string $to): Collection
    {
        return OfficeDayClose::query()->where('difference', '!=', 0)->whereBetween('close_date', [$from, $to])->orderBy('close_date')->get();
    }

    private static function countParticulars(OfficeDayClose $c): string
    {
        return 'Office cash count '.($c->difference < 0 ? 'short' : 'extra').($c->remarks ? ': '.$c->remarks : '');
    }

    /** Advances paid to technicians from the bank (UPI, transfer, cheque), between local dates. */
    private function bankAdvances(string $from, string $to): Collection
    {
        return CashAdvance::query()->where('method', '!=', 'cash')->whereBetween('given_on', [$from, $to])
            ->with('technician:id,name')->orderBy('given_on')->orderBy('id')->get();
    }

    /** Wallet money paid from the bank or returned to it, between local dates. */
    private function bankWalletEntries(string $from, string $to): Collection
    {
        return WalletEntry::query()->where('method', '!=', 'cash')->whereBetween('entry_date', [$from, $to])
            ->with('technician:id,name')->orderBy('entry_date')->orderBy('id')->get();
    }

    /** Technicians' cash-close deposits made straight into the bank, between local dates. */
    private function bankDeposits(string $from, string $to): Collection
    {
        return CashDeposit::query()->where('deposited_to', 'bank')->whereBetween('deposit_date', [$from, $to])
            ->with('technician:id,name')->orderBy('deposit_date')->orderBy('id')->get();
    }

    /**
     * Office wallet money the register has already counted as paid but the cash book still holds as the company's
     * cash, between local dates: top-ups less returns, less the wallet part of claims approved (booked) in that time.
     */
    private function walletUnspentBetween(string $from, string $to): int
    {
        $given = (int) WalletEntry::query()->whereBetween('entry_date', [$from, $to])
            ->sum(DB::raw("CASE WHEN type = 'topup' THEN amount ELSE -amount END"));
        $spent = (int) ExpenseClaim::query()->where('expense_claims.wallet_amount', '>', 0)
            ->join('expenses', 'expenses.id', '=', 'expense_claims.expense_id')
            ->whereBetween('expenses.expense_date', [$from, $to])->sum('expense_claims.wallet_amount');

        return $given - $spent;
    }

    /**
     * Daily cash transaction register: the cash book and bank book side by side, a day at a time, the way a
     * handwritten register is kept. Money in is grouped by who brought it ("From" a technician, the office counter
     * or online), each line a customer with their phone; money out by who it went to ("To" a person or supplier).
     * Every amount sits in a Cash or a Bank / UPI column, and each day carries its opening and closing balances.
     *
     * Office wallets are kept the way the office keeps them on paper: money put in a technician's wallet is paid out
     * on the day it is given, and money they give back is received. What they later spend from it was already paid,
     * so an approved claim shows only the part the wallet didn't cover. The register's cash is therefore the cash
     * book less what sits in wallets (the expense reports still count each claim in full, under its category).
     *
     * @return array{from: string, to: string, opening: array{cash: int, bank: int}, days: list<array>, totals: array<string, int>, closing: array{cash: int, bank: int}}
     */
    public function register(Tenant $tenant, string $from, string $to): array
    {
        $tz = $tenant->timezone;
        $since = BookYears::openingFor($tenant, $from)['date'];
        $balance = [
            'cash' => $this->ledger($tenant, 'cash', $from, $from)['opening'],
            'bank' => $this->ledger($tenant, 'bank', $from, $from)['opening'],
        ];
        // Wallet money given before this period was paid out then, though the cash book still counts it as cash.
        $before = CarbonImmutable::parse($from)->subDay()->toDateString();
        if (! $since || $since <= $before) {
            $balance['cash'] -= $this->walletUnspentBetween($since ?? '2000-01-01', $before);
        }
        // Entries before the opening date are already inside the opening balances.
        $start = $since && $since > $from ? $since : $from;
        $restarts = array_column(BookYears::restarts($tenant, $start, $to), null, 'date');
        $book = fn (string $method) => $method === 'cash' ? 'cash' : 'bank';

        $receipts = collect();
        $expenses = collect();
        $transfers = collect();
        $deposits = collect();
        $handovers = collect();
        $advances = collect();
        $wallets = collect();
        $counts = collect();
        if ($start <= $to) {
            [$utcStart, $utcEnd] = $this->books->bounds($start, $to, $tz);
            // Invoice payments and manual income become the same kind of line: who paid, and who brought it in.
            $paid = Payment::query()->where('payments.status', 'success')
                ->whereIn('payments.method', [...self::methodsFor('cash'), ...self::methodsFor('bank')])
                ->whereBetween('payments.paid_at', [$utcStart, $utcEnd])
                ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
                ->leftJoin('service_jobs', 'service_jobs.id', '=', 'invoices.job_id')
                ->leftJoin('users', 'users.id', '=', 'payments.collected_by')
                ->leftJoin('users as enterers', 'enterers.id', '=', 'payments.entered_by')
                ->orderBy('payments.paid_at')->orderBy('payments.id')
                ->get(['payments.id', 'payments.paid_at', 'payments.method', 'payments.amount', 'payments.receipt_number', 'payments.reference_no', 'payments.collected_by', 'payments.created_at', 'enterers.name as entered_by',
                    'invoices.id as invoice_id', 'invoices.invoice_number', 'invoices.source', 'customers.name as customer', 'customers.phone',
                    'service_jobs.id as job_id', 'service_jobs.crm_call_id', 'users.name as collector'])
                ->map(function ($p) use ($tz, $book) {
                    $at = CarbonImmutable::parse($p->paid_at)->timezone($tz);
                    $typed = CarbonImmutable::parse($p->created_at)->timezone($tz)->toDateString();

                    return [
                        'date' => $at->toDateString(),
                        'group' => $p->collected_by ? 'u'.$p->collected_by : ($p->method === 'online' ? 'online' : 'office'),
                        'collector' => $p->collector,
                        'line' => [
                            'at' => $at->format('H:i'),
                            'customer' => $p->customer ?? 'Customer',
                            'phone' => $p->phone,
                            'invoice_id' => $p->invoice_id,
                            'invoice_number' => $p->invoice_number,
                            'income_id' => null,
                            'category' => null,
                            'job' => $p->crm_call_id,
                            'job_id' => $p->job_id,
                            'ref' => $p->receipt_number ?? $p->reference_no,
                            'method' => $p->method,
                            'book' => $book($p->method),
                            'amount' => (int) $p->amount,
                            // Typed in on a later day than the money was received, and by whom.
                            'entered_on' => $typed > $at->toDateString() ? $typed : null,
                            'entered_by' => $p->entered_by,
                        ],
                    ];
                });

            $manual = Income::query()->whereBetween('income_date', [$start, $to])
                ->with(['category:id,name', 'user:id,name'])->orderBy('income_date')->orderBy('id')->get()
                ->map(fn (Income $i) => [
                    'date' => $i->income_date->format('Y-m-d'),
                    'group' => $i->user_id ? 'u'.$i->user_id : 'office',
                    'collector' => $i->user?->name,
                    'line' => [
                        'at' => null,
                        'customer' => $i->received_from ?: ($i->category?->name ?? 'Other income'),
                        'phone' => $i->phone,
                        'invoice_id' => null,
                        'invoice_number' => null,
                        'income_id' => $i->id,
                        'category' => $i->category?->name ?? 'Other income',
                        'job' => null,
                        'job_id' => null,
                        'ref' => $i->reference_no,
                        'method' => $i->payment_method,
                        'book' => $book($i->payment_method),
                        'amount' => (int) $i->amount,
                    ],
                ]);

            $receipts = $paid->concat($manual)->groupBy('date');

            $expenses = Expense::query()->whereBetween('expense_date', [$start, $to])
                ->with(['category:id,name', 'user:id,name'])->orderBy('expense_date')->orderBy('id')->get()
                ->groupBy(fn (Expense $e) => $e->expense_date->format('Y-m-d'));

            $transfers = FundTransfer::query()->whereBetween('transfer_date', [$start, $to])->orderBy('id')->get()
                ->groupBy(fn (FundTransfer $t) => $t->transfer_date->format('Y-m-d'));

            $deposits = $this->bankDeposits($start, $to)->groupBy(fn (CashDeposit $d) => $d->deposit_date->format('Y-m-d'));
            // Cash technicians handed to the office: it stays cash, so it is shown for information and changes no total.
            $handovers = CashDeposit::query()->where('deposited_to', 'office')->whereBetween('deposit_date', [$start, $to])
                ->with('technician:id,name')->orderBy('id')->get()->groupBy(fn (CashDeposit $d) => $d->deposit_date->format('Y-m-d'));
            // Advances to technicians: from the bank they move money into cash; in cash they only change hands.
            $advances = CashAdvance::query()->whereBetween('given_on', [$start, $to])->with('technician:id,name')->orderBy('id')->get()
                ->groupBy(fn (CashAdvance $a) => $a->given_on->format('Y-m-d'));
            // Money put in or taken out of their office wallets: paid out when given, received when given back.
            $wallets = WalletEntry::query()->whereBetween('entry_date', [$start, $to])->with('technician:id,name')->orderBy('id')->get()
                ->groupBy(fn (WalletEntry $w) => $w->entry_date->format('Y-m-d'));
            $counts = $this->countDifferences($start, $to)->keyBy(fn (OfficeDayClose $c) => $c->close_date->format('Y-m-d'));
        }

        // The office's own end-of-day count for each day, and how far the office has closed (those days are locked).
        $dayCloses = app(OfficeDayCloseService::class);
        $latestClose = $dayCloses->latest();
        $closedThrough = $latestClose?->close_date->format('Y-m-d');
        $closes = OfficeDayClose::with('closer:id,name')->whereBetween('close_date', [$from, $to])->get()
            ->keyBy(fn (OfficeDayClose $c) => $c->close_date->format('Y-m-d'))
            ->map(fn (OfficeDayClose $c) => $dayCloses->present($c, $latestClose));

        // The staff claim an expense was approved from, so the register can open it, and the part its wallet paid.
        $claims = ExpenseClaim::whereIn('expense_id', collect($expenses)->flatten(1)->pluck('id'))->get(['id', 'expense_id', 'wallet_amount'])->keyBy('expense_id');
        // Paid from an office wallet: already paid out when the money went into the wallet.
        $fromWallet = fn (Expense $e) => min((int) $e->amount, (int) ($claims[$e->id]->wallet_amount ?? 0));
        $sum = fn ($rows, string $b) => (int) collect($rows)->where('book', $b)->sum('amount');
        $opening = $balance;
        $grand = ['cash_in' => 0, 'bank_in' => 0, 'cash_out' => 0, 'bank_out' => 0];
        $days = [];

        foreach (\Carbon\CarbonPeriod::create($from, $to) as $day) {
            $d = $day->format('Y-m-d');
            // New books start with their own opening balances, whatever the day before closed at.
            if ($new = $restarts[$d] ?? null) {
                $balance = ['cash' => $new['cash'], 'bank' => $new['bank']];
            }
            $dayOpening = $balance;

            $in = collect($receipts[$d] ?? [])->groupBy('group')
                ->map(function ($rows, $key) use ($sum) {
                    $lines = $rows->pluck('line')->values();

                    return [
                        'party' => $key === 'online' ? 'Paid online' : ($key === 'office' ? 'Office counter' : ($rows->first()['collector'] ?? 'Staff')),
                        'kind' => $key === 'online' || $key === 'office' ? $key : 'staff',
                        'user_id' => str_starts_with((string) $key, 'u') ? (int) substr((string) $key, 1) : null,
                        'lines' => $lines->all(),
                        'cash' => $sum($lines, 'cash'),
                        'bank' => $sum($lines, 'bank'),
                    ];
                })->sortBy(fn ($g) => [$g['kind'] === 'staff' ? 0 : 1, $g['party']])->values();

            $out = collect($expenses[$d] ?? [])->reject(fn (Expense $e) => $e->amount - $fromWallet($e) <= 0)
                ->groupBy(fn (Expense $e) => mb_strtolower(trim($e->paid_to ?: ($e->user?->name ?? ''))) ?: '~')
                ->map(function ($rows) use ($book, $sum, $claims, $fromWallet) {
                    $first = $rows->first();
                    $lines = $rows->map(fn (Expense $e) => [
                        'expense_id' => $e->id,
                        'claim_id' => $claims[$e->id]->id ?? null,
                        'user_id' => $e->user_id,
                        'user' => $e->user?->name,
                        'category' => $e->category?->name ?? 'Expense',
                        'description' => $e->description,
                        'ref' => $e->reference_no,
                        'method' => $e->payment_method,
                        'book' => $book($e->payment_method),
                        'amount' => (int) $e->amount - $fromWallet($e),
                        // The rest of the bill, paid from their office wallet: not shown again.
                        'wallet_amount' => $fromWallet($e),
                    ])->values();

                    return [
                        'party' => trim($first->paid_to ?: ($first->user?->name ?? '')) ?: 'Not named',
                        'lines' => $lines->all(),
                        'cash' => $sum($lines, 'cash'),
                        'bank' => $sum($lines, 'bank'),
                    ];
                })->sortBy('party')->values();

            // Contra: money moved between the two columns, in on one side and out on the other.
            $contra = collect($transfers[$d] ?? [])->map(fn (FundTransfer $t) => [
                'transfer_id' => $t->id,
                'particulars' => $t->direction === 'cash_to_bank' ? 'Cash deposited in bank' : 'Cash withdrawn from bank',
                'ref' => $t->reference_no,
                'cash_in' => $t->direction === 'bank_to_cash' ? (int) $t->amount : 0,
                'bank_in' => $t->direction === 'cash_to_bank' ? (int) $t->amount : 0,
                'cash_out' => $t->direction === 'cash_to_bank' ? (int) $t->amount : 0,
                'bank_out' => $t->direction === 'bank_to_cash' ? (int) $t->amount : 0,
            ])->concat(collect($deposits[$d] ?? [])->map(fn (CashDeposit $dep) => [
                'transfer_id' => null,
                'technician_id' => $dep->technician_id,
                'technician' => $dep->technician?->name,
                'particulars' => 'Cash deposited in bank by '.($dep->technician?->name ?? 'technician'),
                'ref' => $dep->reference_no,
                'cash_in' => 0,
                'bank_in' => (int) $dep->amount,
                'cash_out' => (int) $dep->amount,
                'bank_out' => 0,
            ]))->concat(collect($advances[$d] ?? [])->filter(fn (CashAdvance $a) => $a->fromBank())->map(fn (CashAdvance $a) => [
                'transfer_id' => null,
                'technician_id' => $a->technician_id,
                'technician' => $a->technician?->name,
                'particulars' => 'Paid to '.($a->technician?->name ?? 'technician'),
                'ref' => $a->reference_no,
                'cash_in' => (int) $a->amount,
                'bank_in' => 0,
                'cash_out' => 0,
                'bank_out' => (int) $a->amount,
            ]))->values();

            // Office wallet money, in whichever column it was paid from or returned to.
            $wallet = collect($wallets[$d] ?? [])->map(fn (WalletEntry $w) => [
                'id' => $w->id,
                'type' => $w->type,
                'technician_id' => $w->technician_id,
                'technician' => $w->technician?->name ?? 'Technician',
                'amount' => $w->amount,
                'method' => $w->method,
                'book' => $book($w->method),
                'ref' => $w->reference_no,
                'note' => $w->note,
            ])->values();
            $walletSum = fn (string $type, string $b) => (int) $wallet->where('type', $type)->where('book', $b)->sum('amount');

            // The office cash count's shortfall or excess: cash only, nothing moves in the bank.
            $count = $counts[$d] ?? null;
            $adjustments = $count ? [[
                'particulars' => self::countParticulars($count),
                'cash_in' => max(0, $count->difference),
                'cash_out' => max(0, -$count->difference),
            ]] : [];

            $totals = [
                'cash_in' => (int) $in->sum('cash') + (int) $contra->sum('cash_in') + (int) collect($adjustments)->sum('cash_in') + $walletSum('return', 'cash'),
                'bank_in' => (int) $in->sum('bank') + (int) $contra->sum('bank_in') + $walletSum('return', 'bank'),
                'cash_out' => (int) $out->sum('cash') + (int) $contra->sum('cash_out') + (int) collect($adjustments)->sum('cash_out') + $walletSum('topup', 'cash'),
                'bank_out' => (int) $out->sum('bank') + (int) $contra->sum('bank_out') + $walletSum('topup', 'bank'),
            ];
            $balance = [
                'cash' => $balance['cash'] + $totals['cash_in'] - $totals['cash_out'],
                'bank' => $balance['bank'] + $totals['bank_in'] - $totals['bank_out'],
            ];
            foreach ($totals as $k => $v) {
                $grand[$k] += $v;
            }

            $days[] = [
                'date' => $d,
                'opening' => $dayOpening,
                'receipts' => $in->all(),
                'payments' => $out->all(),
                'transfers' => $contra->all(),
                'adjustments' => $adjustments,
                // Cash advances from the drawer: they change hands inside the cash book, so they change no total.
                'advances' => collect($advances[$d] ?? [])->reject(fn (CashAdvance $a) => $a->fromBank())->map(fn (CashAdvance $a) => [
                    'technician_id' => $a->technician_id,
                    'technician' => $a->technician?->name ?? 'Technician',
                    'amount' => (int) $a->amount,
                    'note' => $a->note,
                ])->values()->all(),
                // Money put in a technician's office wallet (paid) or given back from it (received).
                'wallet' => $wallet->all(),
                'handovers' => collect($handovers[$d] ?? [])->groupBy('technician_id')->map(fn ($rows) => [
                    'technician_id' => $rows->first()->technician_id,
                    'technician' => $rows->first()->technician?->name ?? 'Technician',
                    'amount' => (int) $rows->sum('amount'),
                ])->values()->all(),
                'totals' => $totals,
                'closing' => $balance,
                'empty' => $in->isEmpty() && $out->isEmpty() && $contra->isEmpty() && $wallet->isEmpty() && ! $adjustments,
                'office_close' => $closes[$d] ?? null,
                'locked' => $closedThrough !== null && $d <= $closedThrough,
            ];
        }

        return ['from' => $from, 'to' => $to, 'opening' => $opening, 'days' => $days, 'totals' => $grand, 'closing' => $balance, 'closed_through' => $closedThrough];
    }

    /**
     * Money owed by customers, one row per customer, with aging buckets by invoice age.
     *
     * @return array{rows: list<array>, totals: array<string, int>, customers: int}
     */
    public function receivables(?string $search = null, ?int $branchId = null): array
    {
        $like = $search ? '%'.addcslashes($search, '%_\\').'%' : null;
        $invoices = Invoice::query()->where('balance_amount', '>', 0)
            ->with('customer:id,name,phone')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($like, fn ($q) => $q->whereHas('customer', fn ($c) => $c->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('phone', 'like', $like))))
            ->get(['id', 'customer_id', 'invoice_number', 'generated_at', 'balance_amount', 'is_credit']);

        $bucket = fn (int $days) => match (true) {
            $days <= 30 => 'd0_30', $days <= 60 => 'd31_60', $days <= 90 => 'd61_90', default => 'd90_plus'
        };
        $totals = ['total' => 0, 'd0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];

        $rows = $invoices->groupBy('customer_id')->map(function (Collection $group) use ($bucket, &$totals) {
            $row = ['total' => 0, 'd0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
            $oldest = 0;
            foreach ($group as $inv) {
                $days = (int) $inv->generated_at->diffInDays(now());
                $oldest = max($oldest, $days);
                $row[$bucket($days)] += $inv->balance_amount;
                $row['total'] += $inv->balance_amount;
            }
            foreach ($row as $k => $v) {
                $totals[$k] += $v;
            }
            $customer = $group->first()->customer;

            return $row + [
                'customer' => ['id' => $customer?->id, 'name' => $customer?->name ?? 'Deleted customer', 'phone' => $customer?->phone],
                'invoices' => $group->count(),
                'credit' => $group->contains('is_credit', true),
                'oldest_days' => $oldest,
            ];
        })->sortByDesc('total')->values()->all();

        return ['rows' => $rows, 'totals' => $totals, 'customers' => count($rows)];
    }

    /**
     * Profit & loss statement for a period, compared with the period of the same length just before it.
     */
    public function profitLoss(Tenant $tenant, string $from, string $to, ?int $branchId = null): array
    {
        $tz = $tenant->timezone;
        $f = CarbonImmutable::parse($from);
        $t = CarbonImmutable::parse($to);
        $days = $f->diffInDays($t) + 1;
        $prevTo = $f->subDay();
        $prevFrom = $prevTo->subDays($days - 1);

        $current = $this->books->summary($from, $to, $tz, $branchId);
        $previous = $this->books->summary($prevFrom->toDateString(), $prevTo->toDateString(), $tz, $branchId);

        $categories = collect(array_keys($current['expense_by_category']->all()))
            ->merge(array_keys($previous['expense_by_category']->all()))->unique()->values();

        $line = fn (string $label, int $cur, int $prev) => ['label' => $label, 'current' => $cur, 'previous' => $prev];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'previous_period' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString()],
            'income' => [
                $line('Service income (jobs)', $current['income_by_source']['job'], $previous['income_by_source']['job']),
                $line('Walk-in sales', $current['income_by_source']['walk_in'], $previous['income_by_source']['walk_in']),
                $line('Other income (no invoice)', $current['income_by_source']['other'], $previous['income_by_source']['other']),
            ],
            'expenses' => $categories->map(fn ($c) => $line($c, (int) ($current['expense_by_category'][$c] ?? 0), (int) ($previous['expense_by_category'][$c] ?? 0)))
                ->sortByDesc('current')->values()->all(),
            'total_income' => ['current' => $current['income'], 'previous' => $previous['income']],
            // GST inside the receipts belongs to the government: shown separately and left out of profit.
            'gst' => ['current' => $current['gst'], 'previous' => $previous['gst']],
            'net_income' => ['current' => $current['income'] - $current['gst'], 'previous' => $previous['income'] - $previous['gst']],
            'total_expense' => ['current' => $current['expense'], 'previous' => $previous['expense']],
            'net' => ['current' => $current['net'], 'previous' => $previous['net']],
            'margin' => [
                'current' => $current['income'] - $current['gst'] ? round($current['net'] / ($current['income'] - $current['gst']) * 100, 1) : null,
                'previous' => $previous['income'] - $previous['gst'] ? round($previous['net'] / ($previous['income'] - $previous['gst']) * 100, 1) : null,
            ],
        ];
    }

    /** Monthly income vs expenses for the last N months (oldest first), for the overview chart. */
    public function monthlyTrend(Tenant $tenant, int $months = 6): array
    {
        $tz = $tenant->timezone;
        $now = CarbonImmutable::now($tz);
        $first = $now->startOfMonth()->subMonths($months - 1);
        $from = $first->toDateString();
        $to = $now->toDateString();
        [$start, $end] = $this->books->bounds($from, $to, $tz);
        $offset = $now->format('P');

        // The same figures as BooksService::summary() for each month, added up by month in one query per source
        // instead of a full summary per month.
        $paid = Payment::query()->where('payments.status', 'success')->whereBetween('payments.paid_at', [$start, $end])
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->selectRaw("DATE_FORMAT(CONVERT_TZ(payments.paid_at, '+00:00', ?), '%Y-%m') as m, SUM(payments.amount) as t", [$offset])
            ->groupBy('m')->pluck('t', 'm');
        $manual = Income::query()->whereBetween('income_date', [$from, $to])
            ->selectRaw("DATE_FORMAT(income_date, '%Y-%m') as m, SUM(amount) as t")->groupBy('m')->pluck('t', 'm');
        $spent = Expense::query()->whereBetween('expense_date', [$from, $to])
            ->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') as m, SUM(amount) as t")->groupBy('m')->pluck('t', 'm');
        $gst = [];
        foreach ($this->books->gstByDay($start, $end, $tz) as $day => $tax) {
            $gst[substr($day, 0, 7)] = ($gst[substr($day, 0, 7)] ?? 0) + $tax;
        }

        return collect(range($months - 1, 0))->map(function (int $back) use ($now, $paid, $manual, $spent, $gst) {
            $m = $now->startOfMonth()->subMonths($back)->format('Y-m');
            $income = (int) ($paid[$m] ?? 0) + (int) ($manual[$m] ?? 0);
            $expense = (int) ($spent[$m] ?? 0);

            return ['month' => $m, 'income' => $income, 'expense' => $expense, 'net' => $income - (int) ($gst[$m] ?? 0) - $expense];
        })->all();
    }
}
