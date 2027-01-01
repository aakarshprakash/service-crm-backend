<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\CashClose;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\BookYears;
use App\Support\Money;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a financial year: everything in it must be settled, the next year gets its opening cash and bank, and the
 * year is locked (see LockedByClosedYear and OfficeDayCloseService). The latest closed year can be reopened.
 */
class FinancialYearService
{
    public function __construct(private LedgerService $ledger, private GeneralLedgerService $accounts, private BooksService $books) {}

    private function tenant(): Tenant
    {
        return app(TenantContext::class)->tenant();
    }

    /** Every year, newest first, with its opening and closing cash and bank. Only the oldest open year can be closed. */
    public function list(): array
    {
        $tenant = $this->tenant();
        $closed = collect(BookYears::closedYears($tenant))->keyBy('to');
        $names = User::inTenant()->whereIn('id', $closed->pluck('closed_by')->filter())->pluck('name', 'id');
        $years = BookYears::years($tenant);
        $openings = BookYears::openings($tenant);
        $through = BookYears::closedThrough($tenant);
        $oldestOpen = collect($years)->where('closed', false)->last();

        return array_map(function (array $y) use ($closed, $names, $openings, $through, $oldestOpen) {
            $record = $closed[$y['to']] ?? null;
            $opening = collect($openings)->first(fn ($o) => $o['date'] >= $y['from'] && $o['date'] <= $y['to']);

            return $y + [
                'opening' => $this->balances($y['from'], 'opening'),
                // Where the books start, when that is not the first day of the year.
                'opening_date' => $opening['date'] ?? $y['from'],
                'closing' => $y['current'] ? null : $this->balances($y['to'], 'closing'),
                'closed_at' => $record['closed_at'] ?? null,
                'closed_by' => $names[$record['closed_by'] ?? 0] ?? null,
                'can_close' => ! $y['current'] && $y['from'] === ($oldestOpen['from'] ?? null),
                'can_reopen' => $y['to'] === $through,
            ];
        }, $years);
    }

    /**
     * What closing a year would do: what must be settled first, what to know, and the next year's opening balances.
     *
     * @return array{year: array, blockers: list<array>, warnings: list<array>, closing: array{cash: int, bank: int}, next: array}
     */
    public function check(string $from): array
    {
        $tenant = $this->tenant();
        $year = $this->closable($from);
        $nextFrom = CarbonImmutable::parse($year['to'])->addDay()->toDateString();
        $closing = $this->balances($year['to'], 'closing');
        $set = collect(BookYears::openings($tenant))->firstWhere('date', $nextFrom);

        return [
            'year' => $year,
            'blockers' => $this->blockers($year),
            'warnings' => $this->warnings($year),
            'closing' => $closing,
            // Already started with its own figures: those; otherwise what this year closes at.
            'next' => BookYears::yearOf($tenant, $nextFrom) + ['cash' => $set['cash'] ?? $closing['cash'], 'bank' => $set['bank'] ?? $closing['bank']],
        ];
    }

    public function close(string $from, int $cash, int $bank, User $by): array
    {
        return DB::transaction(function () use ($from, $cash, $bank, $by) {
            $this->lock();
            $check = $this->check($from);
            if ($check['blockers']) {
                throw ValidationException::withMessages(['year' => 'Settle these first: '.implode(' ', array_column($check['blockers'], 'text'))]);
            }
            $year = $check['year'];
            $this->saveOpening($check['next']['from'], $check['next']['to'], $cash, $bank);
            $closed = [...BookYears::closedYears($this->tenant()), ['from' => $year['from'], 'to' => $year['to'], 'closed_at' => now()->toIso8601String(), 'closed_by' => $by->id]];
            BookYears::save($this->tenant(), ['closed_years' => $closed]);
            Audit::log('financial_year.closed', $this->tenant(), ['year' => $year['label'], 'closing' => $check['closing'], 'next_opening' => ['cash' => $cash, 'bank' => $bank]], $this->tenant()->id);

            return $year;
        });
    }

    /** Undo the latest close. The next year keeps the opening balances it was given. */
    public function reopen(string $from, string $reason): array
    {
        return DB::transaction(function () use ($from, $reason) {
            $this->lock();
            $closed = BookYears::closedYears($this->tenant());
            $latest = array_pop($closed);
            if (! $latest || $latest['from'] !== $from) {
                throw ValidationException::withMessages(['year' => $latest
                    ? 'Reopen '.BookYears::yearOf($this->tenant(), $latest['from'])['label'].' first. Years are reopened latest first.'
                    : 'This year is not closed.']);
            }
            $year = BookYears::yearOf($this->tenant(), $from);
            BookYears::save($this->tenant(), ['closed_years' => $closed]);
            Audit::log('financial_year.reopened', $this->tenant(), ['year' => $year['label'], 'reason' => $reason], $this->tenant()->id);

            return $year;
        });
    }

    /** Correct an open year's opening cash and bank. $date: the day the books start, asked only the first time. */
    public function setOpening(string $from, int $cash, int $bank, ?string $date = null): array
    {
        return DB::transaction(function () use ($from, $cash, $bank, $date) {
            $this->lock();
            $tenant = $this->tenant();
            $year = BookYears::yearOf($tenant, $from);
            if (BookYears::isClosed($tenant, $year['to'])) {
                throw ValidationException::withMessages(['cash' => BookYears::closedMessage($tenant, $year['to'])]);
            }
            $this->saveOpening($year['from'], $year['to'], $cash, $bank, $date);

            return $year;
        });
    }

    /**
     * Give a year its opening figures. Figures equal to what the books carry forward need no entry of their own, so a
     * late correction in the year before still flows through.
     */
    private function saveOpening(string $from, string $to, int $cash, int $bank, ?string $date = null): void
    {
        $tenant = $this->tenant();
        $openings = BookYears::openings($tenant);
        $figures = ['cash' => $cash, 'bank' => $bank];
        $at = collect($openings)->search(fn ($o) => $o['date'] >= $from && $o['date'] <= $to);
        $current = $at === false ? null : $openings[$at];
        if ($date === null && $figures === ($current ? ['cash' => $current['cash'], 'bank' => $current['bank']] : $this->balances($from, 'opening'))) {
            return;
        }
        $day = $date ?? $current['date'] ?? $from;
        // Moving opening balances rewrites the figures of office days already counted.
        app(OfficeDayCloseService::class)->assertOpen($day, 'cash');

        $openings = array_values(array_filter($openings, fn ($o) => $o !== $current));
        $years = BookYears::years($tenant);
        $first = end($years)['from'];
        if (! $openings && ! $current && $date === null && $day > $first) {
            // The books had no opening yet: keep the years before this one viewable, from zero.
            $openings[] = ['date' => $first, 'cash' => 0, 'bank' => 0];
        }
        $carried = null;
        if ($openings && $openings[0]['date'] < $day) {
            BookYears::saveOpenings($tenant, $openings);
            $carried = $this->balances(CarbonImmutable::parse($day)->subDay()->toDateString(), 'closing');
        }
        BookYears::saveOpenings($tenant, $carried === $figures ? $openings : [...$openings, ['date' => $day] + $figures]);
    }

    /** @return array{cash: int, bank: int} */
    private function balances(string $day, string $side): array
    {
        return array_map(fn (string $book) => (int) $this->ledger->ledger($this->tenant(), $book, $day, $day)[$side], ['cash' => 'cash', 'bank' => 'bank']);
    }

    private function closable(string $from): array
    {
        $years = BookYears::years($this->tenant());
        $year = collect($years)->firstWhere('from', $from);
        $oldest = collect($years)->where('closed', false)->last();
        $refuse = match (true) {
            ! $year => 'Choose a year from the list.',
            $year['closed'] => $year['label'].' is already closed.',
            $year['current'] => $year['label'].' is still running. It can be closed from '.CarbonImmutable::parse($year['to'])->addDay()->format('j M Y').'.',
            $year['from'] !== $oldest['from'] => 'Close '.$oldest['label'].' first.',
            default => null,
        };
        if ($refuse) {
            throw ValidationException::withMessages(['year' => $refuse]);
        }

        return $year;
    }

    /** @return list<array{key: string, text: string}> */
    private function blockers(array $year): array
    {
        $tenant = $this->tenant();
        [, $end] = $this->books->bounds($year['from'], $year['to'], $tenant->timezone);
        $out = [];

        $claims = ExpenseClaim::where('status', 'pending')->whereDate('claim_date', '<=', $year['to'])->get(['id', 'amount']);
        if ($claims->isNotEmpty()) {
            $out[] = ['key' => 'claims', 'text' => $claims->count().($claims->count() === 1 ? ' expense is' : ' expenses are')
                .' waiting for approval ('.$this->money((int) $claims->sum('amount')).').'];
        }

        // Cash or cheques a technician took in the year that no finished handover covers, and handovers still open.
        $holding = Payment::query()->where('payments.status', 'success')->whereIn('payments.method', ['cash', 'cheque'])->where('payments.paid_at', '<=', $end)
            ->join('users', 'users.id', '=', 'payments.collected_by')->where('users.role', Role::Technician->value)
            ->leftJoin('cash_closes', 'cash_closes.id', '=', 'payments.cash_close_id')
            ->where(fn ($q) => $q->whereNull('payments.cash_close_id')->orWhere('cash_closes.status', '!=', 'closed'))
            ->distinct()->pluck('users.name');
        $unchecked = CashClose::where('status', '!=', 'closed')->whereDate('close_date', '<=', $year['to'])->with('technician:id,name')->get()
            ->map(fn (CashClose $c) => $c->technician?->name);
        $names = $holding->merge($unchecked)->filter()->unique()->sort();
        if ($names->isNotEmpty()) {
            $out[] = ['key' => 'cash', 'text' => 'Cash not handed over and checked yet: '.$names->implode(', ').'.'];
        }

        $waiting = Invoice::where('is_prebill', true)->whereRaw('COALESCE(generated_at, created_at) <= ?', [$end->toDateTimeString()])->pluck('invoice_number');
        if ($waiting->isNotEmpty()) {
            $out[] = ['key' => 'prebills', 'text' => 'Invoices made before the visit and still waiting for it: '.$waiting->implode(', ').'.'];
        }

        return $out;
    }

    /** @return list<array{key: string, text: string}> */
    private function warnings(array $year): array
    {
        $owed = $this->accounts->customers($this->tenant(), $year['to'], $year['to'])['total'];

        return $owed > 0 ? [['key' => 'dues', 'text' => 'Customers still owe '.$this->money($owed).'. It carries forward to the new year.']] : [];
    }

    private function money(int $amount): string
    {
        return Money::format($amount, $this->tenant()->currency ?? 'INR');
    }

    /** One change to the years at a time, working from the saved settings. */
    private function lock(): void
    {
        Tenant::whereKey($this->tenant()->id)->lockForUpdate()->first();
        $this->tenant()->refresh();
    }
}
