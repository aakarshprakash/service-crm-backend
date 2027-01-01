<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\Expense;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Services\OfficeDayCloseService;
use App\Services\SalaryAdvanceService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Salary advances: every staff member can ask for one under /my; payroll staff decide, pay and take them back. */
class SalaryAdvanceController extends Controller
{
    private const MAX = 100000000;

    public function __construct(private SalaryAdvanceService $advances) {}

    // ---- Self service ---------------------------------------------------------------

    public function mine(Request $request): JsonResponse
    {
        $rows = SalaryAdvance::where('user_id', $request->user()->id)
            ->with(['decider:id,name', 'recoveries' => fn ($q) => $q->with('payslip:id,payroll_run_id', 'payslip.run:id,month,status')])->latest('id')->limit(50)->get();

        return $this->ok($rows->map(fn (SalaryAdvance $a) => $this->present($a)), meta: [
            'outstanding' => (int) $rows->sum('outstanding'), 'max_months' => 12, 'can_request' => ! $rows->contains('status', 'requested'),
        ]);
    }

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:10000', 'max:'.self::MAX],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'months' => ['nullable', 'integer', 'between:1,12'],
        ], ['amount.min' => 'Enter an amount of at least 100.', 'amount.max' => 'That amount is too high.', 'reason.required' => 'Say what it is for.', 'reason.min' => 'Say what it is for.']);
        $advance = $this->advances->request($request->user(), $data['amount'], $data['reason'], $data['months'] ?? 1);

        return $this->created($advance, 'Request sent. You will be told when it is decided.');
    }

    public function cancelMine(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->advances->cancel(SalaryAdvance::where('user_id', $request->user()->id)->findOrFail($id)), 'Request cancelled.');
    }

    // ---- Office ---------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'string', 'max:60'], 'user_id' => ['nullable', 'integer'], 'id' => ['nullable', 'integer']]);
        $rows = SalaryAdvance::query()
            ->when($request->filled('id'), fn ($q) => $q->whereKey($request->integer('id')))
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', (string) $request->string('status'))))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('search'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', $this->like($request->string('search')))))
            ->with(['user:id,name,role,branch_id', 'user.branch:id,name', 'decider:id,name', 'recoveries' => fn ($q) => $q->with('payslip:id,payroll_run_id', 'payslip.run:id,month,status')])
            ->orderByRaw("FIELD(status, 'requested', 'approved', 'paid', 'closed', 'rejected', 'cancelled')")->latest('id')->paginate($this->perPage($request));
        $salaries = EmployeeProfile::whereIn('user_id', collect($rows->items())->pluck('user_id'))->pluck('monthly_salary', 'user_id');
        $counts = SalaryAdvance::groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return $this->paginated($rows, fn (SalaryAdvance $a) => $this->present($a) + ['monthly_salary' => (int) ($salaries[$a->user_id] ?? 0)], [
            'counts' => collect(['requested', 'approved', 'paid', 'closed', 'rejected', 'cancelled'])->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            'to_pay' => (int) SalaryAdvance::where('status', 'approved')->sum('amount'),
            'outstanding' => (int) SalaryAdvance::owed()->get()->sum('outstanding'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:500']] + $this->planRules(), $this->messages());
        $employee = User::inTenant()->where('role', '!=', Role::Customer->value)->where('status', '!=', 'inactive')->find($data['user_id']);
        if (! $employee) {
            throw ValidationException::withMessages(['user_id' => 'Choose an employee.']);
        }

        return $this->created($this->advances->create($employee, $data + $this->paidToday($request), $request->user())->load('user:id,name,role'), 'Advance added and paid. It is in today’s expenses.');
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $advance = SalaryAdvance::findOrFail($id);
        $status = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])]])['status'];
        if ($status === 'rejected') {
            $data = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Give a reason: the employee sees it.']);

            return $this->ok($this->advances->reject($advance, $data['note'], $request->user()), 'Request rejected.');
        }
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']] + $this->planRules(), $this->messages());

        return $this->ok($this->advances->approve($advance, $data + $this->paidToday($request), $request->user()), 'Approved and paid. It is in today’s expenses.');
    }

    /**
     * Approving (or entering) an advance pays it today. Apps from before this change send no method: cash, the usual
     * way an advance is handed over.
     *
     * @return array{payment_method: string, paid_on: string, reference_no: ?string}
     */
    private function paidToday(Request $request): array
    {
        $data = $request->validate([
            'payment_method' => ['nullable', Rule::in(Expense::METHODS)],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ]);
        $today = $this->now()->toDateString();
        app(OfficeDayCloseService::class)->assertOpen($today, 'status');

        return ['payment_method' => $data['payment_method'] ?? 'cash', 'paid_on' => $today, 'reference_no' => $data['reference_no'] ?? null];
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $data = $this->payment($request);

        return $this->ok($this->advances->pay(SalaryAdvance::findOrFail($id), $data, $request->user()), 'Payment recorded and added to expenses.');
    }

    public function undoPayment(int $id): JsonResponse
    {
        return $this->ok($this->advances->undoPayment(SalaryAdvance::findOrFail($id)), 'Payment removed from the books.');
    }

    public function repay(Request $request, int $id): JsonResponse
    {
        $data = $this->payment($request) + $request->validate(['amount' => ['required', 'integer', 'min:100', 'max:'.self::MAX]], ['amount.min' => 'Enter the amount paid back.']);

        return $this->ok($this->advances->repay(SalaryAdvance::findOrFail($id), $data, $request->user()), 'Repayment recorded.');
    }

    public function replan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'monthly_amount' => ['required', 'integer', 'min:100', 'max:'.self::MAX],
            'recover_from' => ['required', 'date_format:Y-m'],
        ], ['monthly_amount.min' => 'Enter how much comes off each salary.']);

        return $this->ok($this->advances->replan(SalaryAdvance::findOrFail($id), $data['monthly_amount'], $data['recover_from']), 'Repayment plan changed.');
    }

    private function planRules(): array
    {
        return [
            'amount' => ['required', 'integer', 'min:100', 'max:'.self::MAX],
            'months' => ['required', 'integer', 'between:1,'.SalaryAdvanceService::MAX_MONTHS],
            'recover_from' => ['required', 'date_format:Y-m', 'after_or_equal:'.$this->now()->subMonthNoOverflow()->format('Y-m'), 'before:'.$this->now()->addYears(2)->format('Y-m')],
        ];
    }

    private function messages(): array
    {
        return ['amount.min' => 'Enter the amount.', 'months.between' => 'Choose 1 to '.SalaryAdvanceService::MAX_MONTHS.' months.', 'recover_from.after_or_equal' => 'Start from last month’s salary or later.'];
    }

    private function payment(Request $request): array
    {
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(Expense::METHODS)],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->now()->toDateString()],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ]);
        app(OfficeDayCloseService::class)->assertOpen($data['paid_on'], 'paid_on');

        return $data;
    }

    private function present(SalaryAdvance $a): array
    {
        return ['recoveries' => $a->recoveries->map(fn ($r) => [
            'id' => $r->id, 'amount' => $r->amount, 'recovered_on' => $r->recovered_on?->toDateString(), 'month' => $r->payslip?->run?->month,
            'payroll_run_id' => $r->payslip?->payroll_run_id, 'draft' => $r->payslip?->run?->status === 'draft',
        ])->values()] + $a->toArray();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(app(TenantContext::class)->tenant()->timezone);
    }
}
