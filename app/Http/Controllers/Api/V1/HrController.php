<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AttendanceAdjustment;
use App\Models\EmployeeProfile;
use App\Models\Expense;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PunchLog;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Services\TripService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * HR module (v2.1): attendance (geo-fenced punches + register), leave and payroll.
 * Routes under /my/* are self-service for every staff member, technicians included.
 */
class HrController extends Controller
{
    public function __construct(private AttendanceService $attendance, private LeaveService $leaves, private PayrollService $payroll) {}

    // ---- Self service ------------------------------------------------------

    public function punch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out'])],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'source' => ['nullable', Rule::in(['web', 'mobile'])],
        ]);
        $log = $this->attendance->punch($request->user(), $data);
        $user = $request->user();
        $message = $data['type'] === 'in' ? 'Punched in. Have a great day!' : 'Punched out.';
        if ($log->within_fence === false) {
            $message .= " You were {$log->distance_m} m from the office; this punch is flagged.";
        }
        if ($data['type'] === 'in' && $log->shift_start) {
            // Only the day's first punch in counts, and only on a working day: the day's own record decides.
            $tenant = $this->tenant();
            $today = CarbonImmutable::now($tenant->timezone)->toDateString();
            $late = $this->attendance->days($tenant, collect([$user]), $today, $today)[$user->id][$today]['late_minutes'];
            $isFirst = PunchLog::where('user_id', $user->id)->where('type', 'in')->where('id', '!=', $log->id)
                ->where('created_at', '>=', CarbonImmutable::now($tenant->timezone)->startOfDay()->utc())->doesntExist();
            if ($late > 0 && $isFirst) {
                $by = $late < 60 ? "{$late} min" : intdiv($late, 60).'h'.($late % 60 ? ' '.($late % 60).'m' : '');
                $message = "Punched in. You are {$by} late (shift starts {$log->shift_start}).";
            }
        }

        return $this->ok([
            'punch_status' => $user->punch_status, 'punched_at' => $user->punched_at,
            'within_fence' => $log->within_fence, 'distance_m' => $log->distance_m,
        ], $message);
    }

    /** On duty or not, since when, and where this person may punch in (office staff and technicians). */
    public function myPunch(Request $request): JsonResponse
    {
        $user = $request->user()->fresh();

        return $this->ok([
            'punch_status' => $user->punch_status,
            'punched_at' => $user->punched_at,
            'attendance' => $this->attendance->rules($user),
        ]);
    }

    public function myAttendance(Request $request): JsonResponse
    {
        [$from, $to, $month] = $this->month($request);
        $user = User::inTenant()->findOrFail($request->user()->id);
        $days = $this->attendance->days($this->tenant(), collect([$user]), $from, $to)[$user->id];

        return $this->ok([
            'month' => $month,
            'days' => collect($days)->map(fn ($d, $date) => ['date' => $date] + $d)->values(),
            'summary' => $this->attendance->summarize($days),
            'punch_status' => $user->punch_status,
            'punched_at' => $user->punched_at,
        ]);
    }

    public function myLeaves(Request $request): JsonResponse
    {
        $year = $request->integer('year') ?: (int) CarbonImmutable::now($this->tenant()->timezone)->year;
        $requests = LeaveRequest::with(['type:id,name,code', 'decider:id,name'])->where('user_id', $request->user()->id)
            ->orderByDesc('from_date')->limit(100)->get();

        return $this->ok(['year' => $year, 'balances' => $this->leaves->balances($request->user(), $year), 'requests' => $requests]);
    }

    public function applyLeave(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('tenant_id', app(TenantContext::class)->id())->where('is_active', true)],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'half_day' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        abort_if(CarbonImmutable::parse($data['from_date'])->diffInDays(CarbonImmutable::parse($data['to_date'])) > 90, 422, 'A single request can cover at most 90 days.');

        return $this->created($this->leaves->apply($request->user(), $data)->load('type:id,name,code'), 'Leave request sent for approval.');
    }

    public function cancelLeave(Request $request, int $id): JsonResponse
    {
        $leave = LeaveRequest::where('user_id', $request->user()->id)->findOrFail($id);
        $today = CarbonImmutable::now($this->tenant()->timezone)->toDateString();
        $cancellable = $leave->status === 'pending' || ($leave->status === 'approved' && $leave->from_date->toDateString() > $today);
        if (! $cancellable) {
            throw ValidationException::withMessages(['status' => 'Only pending leave, or approved leave that hasn’t started, can be cancelled.']);
        }
        $leave->update(['status' => 'cancelled']);

        return $this->ok($leave, 'Leave cancelled.');
    }

    public function myPayslips(Request $request): JsonResponse
    {
        $slips = Payslip::with('run:id,month,status,paid_at')->where('user_id', $request->user()->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['finalized', 'paid']))
            ->orderByDesc('id')->limit(36)->get();

        return $this->ok($slips);
    }

    public function myPayslipPdf(Request $request, int $id): Response
    {
        $slip = Payslip::where('user_id', $request->user()->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['finalized', 'paid']))->findOrFail($id);

        return $this->payroll->payslipPdf($slip)->download("payslip-{$slip->run->month}.pdf");
    }

    // ---- Attendance (managers) ------------------------------------------------

    /** Who is in today: one row per active staff member for a date. */
    public function daily(Request $request): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'branch_id' => ['nullable', 'integer']]);
        $tenant = $this->tenant();
        $date = $request->input('date') ?? CarbonImmutable::now($tenant->timezone)->toDateString();
        $users = $this->staff($request);
        $days = $this->attendance->days($tenant, $users, $date, $date);
        [$start, $end] = [CarbonImmutable::parse($date, $tenant->timezone)->startOfDay()->utc(), CarbonImmutable::parse($date, $tenant->timezone)->endOfDay()->utc()];
        $punches = PunchLog::whereIn('user_id', $users->pluck('id'))->whereBetween('created_at', [$start, $end])->orderBy('created_at')
            ->get(['id', 'user_id', 'type', 'lat', 'lng', 'accuracy', 'distance_m', 'within_fence', 'source', 'created_at'])->groupBy('user_id');

        $rows = $users->map(fn (User $u) => [
            'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role->value, 'branch' => $u->branch?->name, 'punch_status' => $u->punch_status],
            'day' => $days[$u->id][$date],
            'punches' => $punches[$u->id] ?? [],
        ])->values();
        $count = fn (array $statuses) => $rows->filter(fn ($r) => in_array($r['day']['status'], $statuses, true))->count();

        return $this->ok($rows, '', 200, [
            'date' => $date,
            'present' => $count(['present', 'half_day']),
            'on_leave' => $count(['leave', 'unpaid_leave']),
            'absent' => $count(['absent']),
            'on_duty_now' => $users->where('punch_status', 'in')->count(),
            'outside_fence' => $rows->filter(fn ($r) => $r['day']['outside'])->count(),
            'late' => $rows->filter(fn ($r) => $r['day']['late_minutes'] > 0)->count(),
        ]);
    }

    /**
     * Technicians' days on the road for a period: where they went, how far and for how long,
     * rebuilt from punches and visits. One row per technician per day, with totals per technician.
     */
    public function trips(Request $request, TripService $trips): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'user_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ]);
        $tenant = $this->tenant();
        $today = CarbonImmutable::now($tenant->timezone)->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 92) {
            throw ValidationException::withMessages(['to' => 'Choose a period of up to three months.']);
        }
        $technicians = User::inTenant()->technicians()->where('status', '!=', 'invited')
            ->when($request->filled('user_id'), fn ($q) => $q->where('id', $request->integer('user_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->orderBy('name')->get(['id', 'name']);

        return $this->ok($trips->summary($tenant, $technicians, $from, $to), '', 200, ['from' => $from, 'to' => $to]);
    }

    /** One technician's day, stop by stop. */
    public function tripDay(Request $request, TripService $trips, int $userId): JsonResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $tenant = $this->tenant();
        $technician = User::inTenant()->technicians()->findOrFail($userId);

        return $this->ok($trips->day($tenant, $technician, $data['date'] ?? CarbonImmutable::now($tenant->timezone)->toDateString()));
    }

    /** Monthly register: staff × days with status codes and totals. */
    public function register(Request $request): JsonResponse
    {
        [$from, $to, $month] = $this->month($request);
        $users = $this->staff($request);
        $days = $this->attendance->days($this->tenant(), $users, $from, $to);

        return $this->ok([
            'month' => $month,
            'dates' => array_keys($days[$users->first()?->id] ?? []),
            'rows' => $users->map(fn (User $u) => [
                'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role->value, 'branch' => $u->branch?->name],
                'days' => collect($days[$u->id])->map(fn ($d) => ['code' => $d['code'], 'status' => $d['status'], 'in' => $d['in'], 'out' => $d['out'], 'minutes' => $d['minutes'], 'outside' => $d['outside'], 'adjusted' => $d['adjusted'], 'note' => $d['note'] ?? $d['leave_type'] ?? $d['holiday'], 'late_minutes' => $d['late_minutes'], 'early_minutes' => $d['early_minutes'], 'extra_minutes' => $d['extra_minutes'], 'short_day' => $d['short_day'], 'off_day' => $d['off_day'], 'corrected' => $d['corrected'], 'auto_out' => $d['auto_out']]),
                'summary' => $this->attendance->summarize($days[$u->id]),
            ])->values(),
        ]);
    }

    public function adjust(Request $request): JsonResponse
    {
        $tenantId = app(TenantContext::class)->id();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now($this->tenant()->timezone)->toDateString()],
            'status' => ['nullable', Rule::in(AttendanceAdjustment::STATUSES)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $this->assertNotPaid($data['date']);
        if (empty($data['status'])) {
            AttendanceAdjustment::where('user_id', $data['user_id'])->whereDate('date', $data['date'])->delete();

            return $this->ok(null, 'Manual entry removed; attendance follows punches again.');
        }
        $adj = AttendanceAdjustment::updateOrCreate(
            ['user_id' => $data['user_id'], 'date' => $data['date']],
            ['status' => $data['status'], 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id],
        );

        return $this->ok($adj, 'Attendance updated.');
    }

    // ---- Leave (approvers) -----------------------------------------------------

    public function leaveRequests(Request $request): JsonResponse
    {
        $rows = LeaveRequest::with(['user:id,name,role', 'type:id,name,code', 'decider:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->string('status'))))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('to_date', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->where('from_date', '<=', $request->input('to')))
            ->orderByRaw("status = 'pending' desc")->orderByDesc('from_date')
            ->paginate($this->perPage($request));

        return $this->paginated($rows, null, ['pending' => LeaveRequest::where('status', 'pending')->count()]);
    }

    public function decideLeave(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:status,rejected'],
        ], ['note.required_if' => 'Give a reason for rejecting.']);
        $leave = $this->leaves->decide(LeaveRequest::findOrFail($id), $data['status'], $data['note'] ?? null, $request->user());

        return $this->ok($leave->load(['user:id,name', 'type:id,name', 'decider:id,name']), 'Leave '.$data['status'].'.');
    }

    public function leaveBalances(Request $request): JsonResponse
    {
        $year = $request->integer('year') ?: (int) CarbonImmutable::now($this->tenant()->timezone)->year;
        $staff = $this->staff($request);
        $balances = $this->leaves->balancesFor($staff, $year);
        $rows = $staff->map(fn (User $u) => [
            'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role->value],
            'balances' => $balances[$u->id],
        ])->values();

        return $this->ok(['year' => $year, 'rows' => $rows]);
    }

    // ---- Payroll -----------------------------------------------------------------

    public function payrollRuns(Request $request): JsonResponse
    {
        return $this->paginated(PayrollRun::withCount('payslips')->with('creator:id,name')->orderByDesc('month')->paginate($this->perPage($request)));
    }

    public function generatePayroll(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $run = $this->payroll->generate($this->tenant(), $data['month'], $request->user());

        return $this->created($run, 'Payroll draft created for '.CarbonImmutable::parse($data['month'].'-01')->format('F Y').'. Review it, then finalize.');
    }

    public function payrollRun(int $id): JsonResponse
    {
        return $this->ok($this->runDetail($id));
    }

    private function runDetail(int $id): array
    {
        $run = PayrollRun::with(['creator:id,name', 'payslips' => fn ($q) => $q->with('user:id,name,role,branch_id', 'user.branch:id,name', 'recoveries.advance')->orderBy('id')])->findOrFail($id);
        $people = $run->payslips->pluck('user_id');
        $profiles = EmployeeProfile::whereIn('user_id', $people)->get(['user_id', 'employee_code', 'designation', 'bank_account', 'ifsc', 'date_of_leaving'])->keyBy('user_id');
        $owed = SalaryAdvance::whereIn('user_id', $people)->owed()->get()->groupBy('user_id')->map->sum('outstanding');

        return [
            'payslips' => $run->payslips->map(fn (Payslip $s) => [
                'adjustments' => $s->adjustmentLines(), 'advance_outstanding' => (int) ($owed[$s->user_id] ?? 0),
                'employee_code' => $profiles[$s->user_id]?->employee_code ?? null, 'designation' => $profiles[$s->user_id]?->designation ?? null,
                'no_bank' => empty($profiles[$s->user_id]?->bank_account), 'last_salary' => ($profiles[$s->user_id]?->date_of_leaving?->format('Y-m')) === $run->month,
            ] + $s->toArray())->values(),
            'missing' => $run->status === 'draft' ? $this->payroll->missing($run) : [],
        ] + $run->toArray();
    }

    public function adjustPayslip(Request $request, int $id, int $slipId): JsonResponse
    {
        $data = $request->validate([
            'adjustments' => ['sometimes', 'array', 'max:20'],
            'adjustments.*.name' => ['required', 'string', 'max:60'],
            'adjustments.*.type' => ['required', Rule::in(['earning', 'deduction'])],
            'adjustments.*.amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'adjustments.*.rule' => ['nullable', Rule::in(['late', 'overtime'])],
            'bonus' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'other_deduction' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            // Null puts back what payroll works out from attendance, or from the advance's plan.
            'lop_days' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:31'],
            'advance_recovery' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['adjustments.*.name.required' => 'Say what it is for.', 'adjustments.*.amount.min' => 'Enter an amount.']);
        $slip = Payslip::where('payroll_run_id', $id)->findOrFail($slipId);

        return $this->ok($this->payroll->adjust($slip, $data), 'Payslip updated.');
    }

    public function recalculatePayroll(int $id): JsonResponse
    {
        $this->payroll->recalculate(PayrollRun::findOrFail($id));

        return $this->ok($this->runDetail($id), 'Payroll worked out again from attendance, salaries and advances.');
    }

    public function leaveOut(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer'], 'out' => ['required', 'boolean']]);
        $this->payroll->leaveOut(PayrollRun::findOrFail($id), $data['user_id'], (bool) $data['out']);

        return $this->ok($this->runDetail($id), $data['out'] ? 'Left out of this payroll.' : 'Added to this payroll.');
    }

    public function reopenPayroll(int $id): JsonResponse
    {
        return $this->ok($this->payroll->reopen(PayrollRun::findOrFail($id)), 'Payroll is a draft again. Staff can’t see it until you finalize.');
    }

    public function undoPayroll(int $id): JsonResponse
    {
        return $this->ok($this->payroll->undoPay(PayrollRun::findOrFail($id)), 'Payment undone. The salaries are out of expenses.');
    }

    public function finalizePayroll(int $id): JsonResponse
    {
        return $this->ok($this->payroll->finalize(PayrollRun::findOrFail($id)), 'Payroll finalized. Staff can now see their payslips.');
    }

    public function payPayroll(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(Expense::METHODS)],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now($this->tenant()->timezone)->toDateString()],
        ]);
        app(\App\Services\OfficeDayCloseService::class)->assertOpen($data['paid_on'], 'paid_on');
        $run = $this->payroll->pay(PayrollRun::findOrFail($id), $data['payment_method'], $data['paid_on'], $request->user());

        return $this->ok($run, 'Salaries marked as paid and added to expenses.');
    }

    public function deletePayroll(int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id);
        if ($run->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Only a draft payroll can be deleted.']);
        }
        $run->delete();

        return $this->ok(null, 'Draft payroll deleted.');
    }

    public function payslipPdf(int $id): Response
    {
        $slip = Payslip::findOrFail($id);

        return $this->payroll->payslipPdf($slip)->download("payslip-{$slip->run->month}-{$slip->user_id}.pdf");
    }

    // ---- Helpers ---------------------------------------------------------------

    private function tenant()
    {
        return app(TenantContext::class)->tenant();
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function month(Request $request): array
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $request->input('month') ?? CarbonImmutable::now($this->tenant()->timezone)->format('Y-m');
        $start = CarbonImmutable::parse($month.'-01');

        return [$start->toDateString(), $start->endOfMonth()->toDateString(), $month];
    }

    /** Active staff (technicians included) for attendance views. */
    private function staff(Request $request): Collection
    {
        return User::inTenant()->where('role', '!=', Role::Customer->value)->where('status', 'active')->with('branch:id,name')
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('id', $request->integer('user_id')))
            ->orderBy('name')->get();
    }

    /** Attendance of a month that has been paid is locked. */
    private function assertNotPaid(string $date): void
    {
        if (PayrollRun::where('month', substr($date, 0, 7))->where('status', '!=', 'draft')->exists()) {
            throw ValidationException::withMessages(['date' => 'Payroll for this month is finalized, so its attendance is locked.']);
        }
    }
}
