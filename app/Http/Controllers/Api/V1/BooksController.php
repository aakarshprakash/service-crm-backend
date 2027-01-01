<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashClose;
use App\Models\FundTransfer;
use App\Models\User;
use App\Services\BooksService;
use App\Services\CashCloseService;
use App\Services\GeneralLedgerService;
use App\Services\LedgerService;
use App\Services\OfficeDayCloseService;
use App\Services\WalletService;
use App\Support\BookYears;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Mini accounts: income vs expenses and a day book (all money in and out). */
class BooksController extends Controller
{
    public function __construct(private BooksService $books) {}

    public function summary(Request $request): JsonResponse
    {
        [$from, $to, $branch] = $this->period($request);

        return $this->ok($this->books->summary($from, $to, $this->tz(), $branch));
    }

    public function dayBook(Request $request): JsonResponse
    {
        [$from, $to, $branch] = $this->period($request);
        $rows = $this->books->dayBook($from, $to, $this->tz(), $branch);

        return $this->ok($rows, '', 200, [
            'in' => array_sum(array_column($rows, 'in')),
            'out' => array_sum(array_column($rows, 'out')),
        ]);
    }

    /** Accounts home: this month at a glance, balances, receivables and a 6-month trend. */
    public function overview(LedgerService $ledger, CashCloseService $cash, WalletService $wallet): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $now = CarbonImmutable::now($tenant->timezone);
        $month = $this->books->summary($now->startOfMonth()->toDateString(), $now->toDateString(), $tenant->timezone);
        $lastStart = $now->startOfMonth()->subMonth();
        $last = $this->books->summary($lastStart->toDateString(), $lastStart->endOfMonth()->toDateString(), $tenant->timezone);
        $receivables = $ledger->receivables();
        // By approved expenses, like the cash book: a waiting claim must not look like cash in the office.
        $withTechnicians = array_sum($cash->cashHeldFor(User::inTenant()->technicians()->where('status', 'active')->pluck('id')));
        $inWallets = $wallet->total();
        // Newest 8 entries of the last 30 days (the whole window is read, so a busy month can't push them out).
        $recent = array_slice(array_reverse($this->books->dayBook($now->subDays(30)->toDateString(), $now->toDateString(), $tenant->timezone)), 0, 8);

        return $this->ok([
            'month' => [
                'income' => $month['income'], 'gst' => $month['gst'], 'expense' => $month['expense'], 'net' => $month['net'],
                'income_by_source' => $month['income_by_source'], 'expense_by_category' => $month['expense_by_category'],
            ],
            'last_month' => ['income' => $last['income'], 'gst' => $last['gst'], 'expense' => $last['expense'], 'net' => $last['net']],
            // The cash book counts a technician's collection as cash on the day the customer paid, so the office's
            // share is the book less what technicians still hold; otherwise that cash would be counted twice. Money in
            // their office wallets is company cash too, until an expense paid from it is approved.
            'balances' => [
                'cash' => $ledger->balance($tenant, 'cash') - (int) $withTechnicians - $inWallets,
                'cash_book' => $ledger->balance($tenant, 'cash'),
                'bank' => $ledger->balance($tenant, 'bank'),
                'with_technicians' => (int) $withTechnicians,
                'in_wallets' => $inWallets,
            ],
            'receivables' => ['total' => $receivables['totals']['total'], 'customers' => $receivables['customers'], 'buckets' => $receivables['totals']],
            'pending_cash_closes' => CashClose::where('status', 'submitted')->count(),
            'trend' => $ledger->monthlyTrend($tenant),
            'recent' => $recent,
            'opening' => $ledger->opening($tenant),
        ]);
    }

    /** Cash book or bank book with running balance. */
    public function ledger(Request $request, LedgerService $ledger): JsonResponse
    {
        $request->validate(['book' => ['required', Rule::in(LedgerService::BOOKS)]]);
        [$from, $to] = $this->period($request);

        $tenant = app(TenantContext::class)->tenant();

        return $this->ok($ledger->ledger($tenant, $request->string('book'), $from, $to) + ['opening_settings' => $ledger->opening($tenant)]);
    }

    /** Daily cash transaction register: a day (or up to a month) of money in and out, by person, cash and bank side by side. */
    public function register(Request $request, LedgerService $ledger): JsonResponse
    {
        [$from, $to] = $this->period($request);
        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 31, 422, 'Choose up to 31 days for the register.');

        $tenant = app(TenantContext::class)->tenant();
        $register = $ledger->register($tenant, $from, $to);
        // Asked for a period that reaches today: also say where the cash is at this moment.
        if ($to >= now($tenant->timezone)->toDateString()) {
            $register['cash_now'] = app(\App\Services\OfficeDayCloseService::class)->position();
        }

        return $this->ok($register);
    }

    /** Every ledger account with its opening, debits, credits and closing for the period (the trial balance). */
    public function accounts(Request $request, GeneralLedgerService $gl): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return $this->ok($gl->trialBalance(app(TenantContext::class)->tenant(), $from, $to));
    }

    /** One ledger account, entry by entry, with the running balance. */
    public function accountLedger(Request $request, GeneralLedgerService $gl): JsonResponse
    {
        $request->validate(['account' => ['required', 'string', 'max:40', 'regex:/^(cash|bank|debtors|gst|capital|retained|sales_job|sales_walkin|cash_diff|income:\d+|expense:\d+|customer:\d+)$/']],
            ['account.regex' => 'Choose an account from the list.']);
        [$from, $to] = $this->period($request);
        $code = (string) $request->input('account');
        if (preg_match('/^customer:(\d+)$/', $code, $m)) {
            \App\Models\Customer::withTrashed()->findOrFail((int) $m[1]);
        }

        return $this->ok($gl->account(app(TenantContext::class)->tenant(), $code, $from, $to));
    }

    /** Each customer's account for the period: owed at the start, billed, paid, owed at the end. */
    public function customerAccounts(Request $request, GeneralLedgerService $gl): JsonResponse
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        [$from, $to] = $this->period($request);

        return $this->ok($gl->customers(app(TenantContext::class)->tenant(), $from, $to, $request->input('search')));
    }

    public function receivables(Request $request, LedgerService $ledger): JsonResponse
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'branch_id' => ['nullable', 'integer']]);

        return $this->ok($ledger->receivables($request->input('search'), $request->integer('branch_id') ?: null));
    }

    public function profitLoss(Request $request, LedgerService $ledger): JsonResponse
    {
        [$from, $to, $branch] = $this->period($request);

        return $this->ok($ledger->profitLoss(app(TenantContext::class)->tenant(), $from, $to, $branch));
    }

    /** The financial years to choose from, the month they start in, and the opening balances (newest last). */
    public function years(): JsonResponse
    {
        $tenant = app(TenantContext::class)->tenant();

        return $this->ok(['start_month' => BookYears::startMonth($tenant), 'years' => BookYears::years($tenant), 'openings' => BookYears::openings($tenant)]);
    }

    /** The month the company's financial year starts in. It only changes how reports are split, never an entry. */
    public function updateYear(Request $request): JsonResponse
    {
        $data = $request->validate(['start_month' => ['required', 'integer', 'between:1,12']]);
        $this->saveBooks(['fy_start_month' => $data['start_month']]);

        return $this->years();
    }

    /**
     * Opening cash & bank balances the books start from. `start_new` begins new books on a later date and keeps the
     * earlier ones, so the time before it can still be viewed; without it the current opening balances are corrected.
     */
    public function updateOpening(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'cash' => ['required', 'integer', 'min:-10000000000', 'max:10000000000'],
            'bank' => ['required', 'integer', 'min:-10000000000', 'max:10000000000'],
            'start_new' => ['sometimes', 'boolean'],
        ]);
        $tenant = app(TenantContext::class)->tenant();
        $openings = BookYears::openings($tenant);
        $current = array_pop($openings);
        $startNew = $current && ($data['start_new'] ?? false);
        // Moving the opening balances rewrites every closed day's figures.
        $days = app(OfficeDayCloseService::class);
        $days->assertOpen($data['date'], 'date');
        if ($current && ! $startNew) {
            $days->assertOpen($current['date'], 'date');
        }
        if ($startNew) {
            $openings[] = $current;
        }
        $last = end($openings);
        if ($last && $data['date'] <= $last['date']) {
            throw ValidationException::withMessages(['date' => 'Choose a date after '.CarbonImmutable::parse($last['date'])->format('j M Y').', when the earlier books start.']);
        }
        $this->saveBooks(['opening_date' => $data['date'], 'opening_cash' => $data['cash'], 'opening_bank' => $data['bank'], 'previous' => $openings]);

        return $this->ok(['date' => $data['date'], 'cash' => $data['cash'], 'bank' => $data['bank']], $startNew ? 'New books started. The earlier ones are kept.' : 'Opening balances saved.');
    }

    /** Undo the last "start new books": the earlier opening balances carry on, as if it never happened. */
    public function undoOpening(): JsonResponse
    {
        $openings = BookYears::openings(app(TenantContext::class)->tenant());
        abort_if(count($openings) < 2, 422, 'There are no earlier books to go back to.');
        $undone = array_pop($openings);
        app(OfficeDayCloseService::class)->assertOpen($undone['date'], 'date');
        $back = array_pop($openings);
        $this->saveBooks(['opening_date' => $back['date'], 'opening_cash' => $back['cash'], 'opening_bank' => $back['bank'], 'previous' => $openings]);

        return $this->ok($back, 'The earlier books carry on.');
    }

    private function saveBooks(array $changes): void
    {
        $tenant = app(TenantContext::class)->tenant();
        $settings = $tenant->mergedSettings();
        $settings['books'] = array_merge($settings['books'] ?? [], $changes);
        $tenant->update(['settings' => $settings]);
    }

    public function transfers(Request $request): JsonResponse
    {
        $rows = FundTransfer::with('creator:id,name')
            ->when($request->filled('from'), fn ($q) => $q->where('transfer_date', '>=', $request->date('from')->toDateString()))
            ->when($request->filled('to'), fn ($q) => $q->where('transfer_date', '<=', $request->date('to')->toDateString()))
            ->orderByDesc('transfer_date')->orderByDesc('id')->paginate($this->perPage($request));

        return $this->paginated($rows);
    }

    public function storeTransfer(Request $request): JsonResponse
    {
        $today = CarbonImmutable::now($this->tz())->toDateString();
        $data = $request->validate([
            'transfer_date' => ['required', 'date', 'before_or_equal:'.$today],
            'direction' => ['required', Rule::in(FundTransfer::DIRECTIONS)],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        app(OfficeDayCloseService::class)->assertOpen($data['transfer_date'], 'transfer_date');
        $transfer = FundTransfer::create($data + ['created_by' => $request->user()->id]);

        return $this->created($transfer, $transfer->direction === 'cash_to_bank' ? 'Cash deposit recorded.' : 'Cash withdrawal recorded.');
    }

    public function destroyTransfer(int $id): JsonResponse
    {
        $transfer = FundTransfer::findOrFail($id);
        app(OfficeDayCloseService::class)->assertOpen($transfer->transfer_date->toDateString(), 'transfer_date');
        $transfer->delete();

        return $this->ok(null, 'Transfer deleted.');
    }

    /** @return array{0: string, 1: string, 2: ?int} */
    private function period(Request $request): array
    {
        $tenantId = app(TenantContext::class)->id();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ]);
        $today = CarbonImmutable::now($this->tz());
        $from = $data['from'] ?? $today->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366, 422, 'Choose a period of one year or less.');

        return [$from, $to, $data['branch_id'] ?? null];
    }

    private function tz(): string
    {
        return app(TenantContext::class)->tenant()->timezone;
    }
}
