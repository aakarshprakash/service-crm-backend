<?php

namespace App\Support;

use App\Models\Expense;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * When the company's books start, and how its time splits into financial years.
 *
 * Opening balances are kept as a list: starting new books (say on 1 January, from zero) adds to it and keeps the
 * earlier ones, so dates before the new start are still worked out from the opening they belong to. In the tenant
 * settings the newest is `books.opening_date/opening_cash/opening_bank` and the earlier ones are `books.previous`.
 * The month the financial year starts in is `books.fy_start_month`. Years that were closed, and are locked since, are
 * in `books.closed_years` (see FinancialYearService).
 */
class BookYears
{
    /** April to March, unless the company chooses otherwise. */
    public const DEFAULT_START_MONTH = 4;

    /** @return list<array{date: string, cash: int, bank: int}> oldest first; empty when none was ever set */
    public static function openings(Tenant $tenant): array
    {
        $date = $tenant->setting('books.opening_date');
        if (! $date) {
            return [];
        }

        return collect($tenant->setting('books.previous', []))
            ->push(['date' => $date, 'cash' => $tenant->setting('books.opening_cash', 0), 'bank' => $tenant->setting('books.opening_bank', 0)])
            ->map(fn ($o) => ['date' => (string) $o['date'], 'cash' => (int) $o['cash'], 'bank' => (int) $o['bank']])
            ->sortBy('date')->values()->all();
    }

    /**
     * The opening balances that hold for a date: the newest on or before it, or the first ones for earlier dates.
     *
     * @return array{date: ?string, cash: int, bank: int}
     */
    public static function openingFor(Tenant $tenant, string $date): array
    {
        $openings = self::openings($tenant);

        return collect($openings)->last(fn ($o) => $o['date'] <= $date) ?? $openings[0] ?? ['date' => null, 'cash' => 0, 'bank' => 0];
    }

    /**
     * New books started after $after, up to $to. The first opening is not one: nothing came before it.
     *
     * @return list<array{date: string, cash: int, bank: int}>
     */
    public static function restarts(Tenant $tenant, string $after, string $to): array
    {
        return array_values(array_filter(array_slice(self::openings($tenant), 1), fn ($o) => $o['date'] > $after && $o['date'] <= $to));
    }

    public static function startMonth(Tenant $tenant): int
    {
        return (int) $tenant->setting('books.fy_start_month', self::DEFAULT_START_MONTH);
    }

    /** First day of the financial year a date falls in. */
    public static function yearStart(Tenant $tenant, string $date): string
    {
        $month = self::startMonth($tenant);
        $d = CarbonImmutable::parse($date);

        return sprintf('%04d-%02d-01', $d->month >= $month ? $d->year : $d->year - 1, $month);
    }

    /**
     * Every financial year with records, newest first, up to the current one.
     *
     * @return list<array{label: string, from: string, to: string, current: bool, closed: bool}>
     */
    public static function years(Tenant $tenant): array
    {
        $today = CarbonImmutable::now($tenant->timezone)->toDateString();
        $local = fn ($at) => $at ? CarbonImmutable::parse($at)->timezone($tenant->timezone)->toDateString() : null;
        $first = collect([
            self::openings($tenant)[0]['date'] ?? null,
            $local(Invoice::query()->min('generated_at')),
            $local(Payment::query()->where('status', 'success')->min('paid_at')),
            Income::query()->min('income_date'),
            Expense::query()->min('expense_date'),
        ])->filter()->map(fn ($d) => substr((string) $d, 0, 10))->push($today)->min();

        $current = CarbonImmutable::parse(self::yearStart($tenant, $today));
        // A mistyped date far in the past must not fill the list.
        $oldest = max(self::yearStart($tenant, $first), $current->subYears(15)->toDateString());
        $years = [];
        for ($start = $current; $start->toDateString() >= $oldest; $start = $start->subYear()) {
            $year = self::yearOf($tenant, $start->toDateString());
            $years[] = $year + ['current' => $start->equalTo($current), 'closed' => self::isClosed($tenant, $year['to'])];
        }

        return $years;
    }

    /** @return array{label: string, from: string, to: string} the financial year a date falls in */
    public static function yearOf(Tenant $tenant, string $date): array
    {
        $start = CarbonImmutable::parse(self::yearStart($tenant, $date));
        $end = $start->addYear()->subDay();

        return [
            'label' => $start->year === $end->year ? (string) $start->year : $start->year.'-'.$end->format('y'),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ];
    }

    /** @return list<array{from: string, to: string, closed_at: string, closed_by: int}> oldest first */
    public static function closedYears(Tenant $tenant): array
    {
        return collect($tenant->setting('books.closed_years', []))->sortBy('to')->values()->all();
    }

    /** The last day of the latest closed year: nothing on or before it can be changed. Null when none is closed. */
    public static function closedThrough(Tenant $tenant): ?string
    {
        return collect($tenant->setting('books.closed_years', []))->max('to');
    }

    public static function isClosed(Tenant $tenant, string $date): bool
    {
        $through = self::closedThrough($tenant);

        return $through !== null && substr($date, 0, 10) <= $through;
    }

    public static function closedMessage(Tenant $tenant, string $date): string
    {
        return 'The financial year '.self::yearOf($tenant, $date)['label'].' is closed, so '.CarbonImmutable::parse($date)->format('j M Y')
            .' can’t be changed. An admin can reopen it under Accounts → Financial years.';
    }

    /** Closed years are counted from their start month, so it can't move under them. */
    public static function assertStartMonth(Tenant $tenant, int $month, string $field): void
    {
        if ($month !== self::startMonth($tenant) && self::closedThrough($tenant)) {
            throw ValidationException::withMessages([$field => 'A financial year is already closed. Reopen it before changing the month the year starts in.']);
        }
    }

    /** The given time, or the start of the first open year when it falls in a closed one: for bills dated by a visit. */
    public static function openMoment(Tenant $tenant, mixed $at): CarbonImmutable
    {
        $at = CarbonImmutable::parse($at);

        return self::isClosed($tenant, $at->timezone($tenant->timezone)->toDateString())
            ? CarbonImmutable::parse(self::closedThrough($tenant), $tenant->timezone)->addDay()->startOfDay()->utc()
            : $at;
    }

    /** @param list<array{date: string, cash: int, bank: int}> $openings */
    public static function saveOpenings(Tenant $tenant, array $openings): void
    {
        $openings = collect($openings)->sortBy('date')->values()->all();
        $last = array_pop($openings);
        self::save($tenant, ['opening_date' => $last['date'] ?? null, 'opening_cash' => $last['cash'] ?? 0, 'opening_bank' => $last['bank'] ?? 0, 'previous' => $openings]);
    }

    public static function save(Tenant $tenant, array $changes): void
    {
        $settings = $tenant->mergedSettings();
        $settings['books'] = array_merge($settings['books'] ?? [], $changes);
        $tenant->update(['settings' => $settings]);
    }
}
