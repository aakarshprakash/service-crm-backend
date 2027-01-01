<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AttendanceRequest;
use App\Models\EmployeeProfile;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryRevision;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll from attendance:
 *   per-day rate = gross ÷ calendar days in the month
 *   loss of pay (LOP) days = absent + unpaid leave + days before joining / after leaving
 *   net = gross + bonus − fixed deductions − LOP − other deductions − salary advance taken back
 * The company's pay rules add lines of their own (late arrivals cut, overtime), worked out again on every recalculation.
 * The salary used is the one in force that month, so a later raise never changes it.
 * Weekly offs, holidays and paid leave are paid. Paying a run records one
 * "Salaries & wages" expense per payslip, so salaries show up in the books.
 */
class PayrollService
{
    public function __construct(private AttendanceService $attendance, private SalaryAdvanceService $advances, private EmployeeService $employees, private NotificationService $notifications) {}

    public function generate(Tenant $tenant, string $month, User $by): PayrollRun
    {
        $start = CarbonImmutable::parse($month.'-01', $tenant->timezone);
        $end = $start->endOfMonth();
        $today = CarbonImmutable::now($tenant->timezone);
        if ($end->toDateString() > $today->toDateString()) {
            throw ValidationException::withMessages(['month' => 'Payroll can be run once the month is over (from '.$end->format('d M Y').').']);
        }
        if (PayrollRun::where('month', $month)->exists()) {
            throw ValidationException::withMessages(['month' => 'Payroll for '.$start->format('F Y').' already exists. Open it, or delete the draft to start again.']);
        }

        if (! $this->eligible($month)) {
            throw ValidationException::withMessages(['month' => 'No staff have a monthly salary set. Add salaries under HR → Employees first.']);
        }

        return DB::transaction(function () use ($month, $by) {
            $run = PayrollRun::create(['month' => $month, 'status' => 'draft', 'created_by' => $by->id]);
            $this->fill($run);

            return $run;
        });
    }

    /**
     * Works the draft out again from today's attendance, salaries and advances. What was typed on a payslip stays:
     * adjustments, the note, and loss of pay or advance set by hand. People left out stay out.
     */
    public function recalculate(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = $this->lockDraft($run);
            $this->fill($run);

            return $run;
        });
    }

    private function fill(PayrollRun $run): void
    {
        $tenant = Tenant::cached($run->tenant_id);
        $start = CarbonImmutable::parse($run->month.'-01', $tenant->timezone);
        $end = $start->endOfMonth()->toDateString();
        $profiles = array_diff_key($this->eligible($run->month), array_flip($run->left_out ?? []));
        $users = User::inTenant()->whereIn('id', array_keys($profiles))->get();
        $days = $this->attendance->days($tenant, $users, $start->toDateString(), $end);
        $old = $run->payslips()->get()->keyBy('user_id');
        $old->except($users->modelKeys())->each->delete();

        foreach ($users as $user) {
            $slip = $this->buildSlip($run, $user, $profiles[$user->id], $days[$user->id], $start->daysInMonth, $tenant);
            $byHand = null;
            if ($was = $old->get($user->id)) {
                $byHand = $was->advance_manual ? $was->advance_recovery : null;
                // Frees the advance it had taken, so it can be planned again.
                $was->recoveries()->delete();
                // Lines typed by hand stay; lines from the pay rules are worked out again.
                $slip->setAdjustments([...array_filter($was->adjustmentLines(), fn (array $l) => empty($l['rule'])), ...$slip->adjustmentLines()]);
                $slip->fill(['note' => $was->note, 'lop_manual' => $was->lop_manual, 'advance_recovery' => 0] + ($was->lop_manual ? $this->lop($slip, $was->lop_days) : []));
                $slip = $was->setRawAttributes(array_merge($was->getAttributes(), $slip->getAttributes()));
            }
            $slip->recalculate();
            $slip->save();
            if ($byHand !== null) {
                $this->advances->setOnSlip($slip, min($byHand, $this->roomForAdvance($slip), $this->advances->owed($user->id)));
                $slip->recalculate();
                $slip->save();
            } else {
                $left = $profiles[$user->id]->date_of_leaving;
                $this->advances->planFor($slip, $run->month, $left && $left->toDateString() <= $end);
            }
        }
        $run->refreshTotals();
    }

    /**
     * Everyone employed at some point in the month with a salary, with the salary in force that month.
     *
     * @return array<int, EmployeeProfile> keyed by user id
     */
    private function eligible(string $month): array
    {
        $this->employees->applyDue();
        $start = CarbonImmutable::parse($month.'-01');
        $staff = User::inTenant()->where('role', '!=', Role::Customer->value)->pluck('id');
        $profiles = EmployeeProfile::whereIn('user_id', $staff)
            ->where(fn ($q) => $q->whereNull('date_of_joining')->orWhere('date_of_joining', '<=', $start->endOfMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('date_of_leaving')->orWhere('date_of_leaving', '>=', $start->toDateString()))
            ->get()->keyBy('user_id');
        $revisions = SalaryRevision::whereIn('user_id', $profiles->keys())->orderBy('effective_from')->get()->groupBy('user_id');

        return $profiles->map(function (EmployeeProfile $p) use ($revisions, $start) {
            $mine = $revisions->get($p->user_id);
            // Before their first dated salary, the first one counts.
            if ($r = $mine?->last(fn (SalaryRevision $r) => $r->effective_from->lte($start)) ?? $mine?->first()) {
                $p->fill(['basic_salary' => $r->basic_salary, 'monthly_salary' => $r->monthly_salary, 'components' => $r->components]);
            }

            return $p;
        })->filter(fn (EmployeeProfile $p) => $p->monthly_salary > 0)->all();
    }

    /**
     * People who worked that month but are not on this payroll, and why.
     *
     * @return list<array{user_id: int, name: string, reason: string}>
     */
    public function missing(PayrollRun $run): array
    {
        $start = CarbonImmutable::parse($run->month.'-01');
        $eligible = $this->eligible($run->month);
        $on = $run->payslips()->pluck('user_id')->all();
        $out = $run->left_out ?? [];

        return User::inTenant()->where('role', '!=', Role::Customer->value)->whereNotIn('id', $on)->with('employeeProfile')->orderBy('name')->get()
            ->filter(function (User $u) use ($start, $eligible, $out) {
                if (isset($eligible[$u->id]) || in_array($u->id, $out, true)) {
                    return true;
                }
                $p = $u->employeeProfile;

                // Without HR details we can't tell, so only people whose login is in use are listed.
                return $p?->date_of_joining || $p?->date_of_leaving
                    ? (! $p->date_of_joining || $p->date_of_joining->lte($start->endOfMonth())) && (! $p->date_of_leaving || $p->date_of_leaving->gte($start))
                    : $u->status === 'active' && $u->created_at?->lte($start->endOfMonth());
            })
            ->map(fn (User $u) => ['user_id' => $u->id, 'name' => $u->name, 'reason' => in_array($u->id, $out, true) ? 'left_out' : (isset($eligible[$u->id]) ? 'new' : 'no_salary')])->values()->all();
    }

    /** Leaves one person out of this payroll (or puts them back). */
    public function leaveOut(PayrollRun $run, int $userId, bool $out): PayrollRun
    {
        return DB::transaction(function () use ($run, $userId, $out) {
            $run = $this->lockDraft($run);
            $ids = array_values(array_diff($run->left_out ?? [], [$userId]));
            if ($out) {
                if ($run->payslips()->where('user_id', '!=', $userId)->doesntExist()) {
                    throw ValidationException::withMessages(['user_id' => 'They are the only one on this payroll. Delete the draft instead.']);
                }
                $ids[] = $userId;
                $run->payslips()->where('user_id', $userId)->get()->each->delete();
            }
            $run->update(['left_out' => $ids ?: null]);
            $out ? $run->refreshTotals() : $this->fill($run);

            return $run;
        });
    }

    /** @return array{lop_days: float, lop_amount: int} Loss of pay for this many days, at the slip's daily rate. */
    private function lop(Payslip $slip, float $days): array
    {
        $days = min($days, $slip->days_in_month);

        return ['lop_days' => $days, 'lop_amount' => min($slip->gross, (int) round($slip->gross / $slip->days_in_month * $days))];
    }

    /** The most a salary advance can take from this payslip. */
    private function roomForAdvance(Payslip $slip): int
    {
        return max(0, $slip->gross + $slip->bonus - ($slip->totalDeductions() - (int) $slip->advance_recovery));
    }

    /**
     * Payslip lines from the company's pay rules: a cut for late arrivals, and overtime.
     *
     * @return list<array{name: string, type: string, amount: int, rule: string}>
     */
    private function ruleLines(Tenant $tenant, array $days, int $lateDays, int $gross, int $daysInMonth, array $approvedOvertime = []): array
    {
        $daily = $gross / $daysInMonth;
        $lines = [];
        $every = (int) $tenant->setting('attendance.late_count', 0);
        if ($every > 0 && $lateDays >= $every) {
            $cut = intdiv($lateDays, $every) * (float) $tenant->setting('attendance.late_cut_days', 0.5);
            $lines[] = ['name' => "Late {$lateDays} days: ".rtrim(rtrim(number_format($cut, 1), '0'), '.').' day pay cut', 'type' => 'deduction', 'amount' => (int) round($daily * $cut), 'rule' => 'late'];
        }
        if ($tenant->setting('attendance.overtime_pay', false)) {
            $after = (int) $tenant->setting('attendance.overtime_after', 30);
            $rate = (float) $tenant->setting('attendance.overtime_rate', 1);
            // With approval on, only the days the office approved count, up to the minutes it approved.
            $approved = $tenant->setting('attendance.overtime_approval', true) ? $approvedOvertime : null;
            [$minutes, $amount] = [0, 0.0];
            foreach ($days as $date => $day) {
                $extra = $day['extra_minutes'] ?? 0;
                $shift = $day['shift'] ?? null;
                if ($approved !== null) {
                    $extra = isset($approved[$date]) ? min($extra, $approved[$date]) : 0;
                }
                if ($extra <= 0 || ($extra < $after && ! ($day['off_day'] ?? false)) || ! $shift) {
                    continue;
                }
                // Hourly rate = a day's pay over the shift's length.
                $length = (strtotime($shift['end']) - strtotime($shift['start'])) / 60;
                if ($length > 0) {
                    $minutes += $extra;
                    $amount += $daily / $length * $extra * $rate;
                }
            }
            if ($amount >= 1) {
                $label = intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m'.($rate != 1 ? " at {$rate}×" : '');
                $lines[] = ['name' => "Overtime {$label}", 'type' => 'earning', 'amount' => (int) round($amount), 'rule' => 'overtime'];
            }
        }

        return $lines;
    }

    private function buildSlip(PayrollRun $run, User $user, EmployeeProfile $profile, array $days, int $daysInMonth, Tenant $tenant): Payslip
    {
        $s = $this->attendance->summarize($days);
        $lopDays = $s['absent'] + $s['unpaid_leave'] + $s['not_joined'];
        $gross = $profile->monthly_salary;
        $breakup = $profile->salaryBreakup();
        $lop = (int) round($gross / $daysInMonth * $lopDays);

        $slip = new Payslip([
            'payroll_run_id' => $run->id,
            'user_id' => $user->id,
            'days_in_month' => $daysInMonth,
            'working_days' => $daysInMonth - $s['holidays'] - $s['weekly_offs'],
            'present_days' => $s['present'],
            'paid_leave_days' => $s['paid_leave'],
            'unpaid_leave_days' => $s['unpaid_leave'],
            'absent_days' => $s['absent'] + $s['not_joined'],
            'holidays' => $s['holidays'],
            'weekly_offs' => $s['weekly_offs'],
            'lop_days' => $lopDays,
            'gross' => $gross,
            'earnings' => $breakup['earnings'],
            'deductions' => $breakup['deductions'],
            'lop_amount' => min($gross, $lop),
            'bonus' => 0,
            'other_deduction' => 0,
            'net_pay' => 0,
        ]);
        $month = CarbonImmutable::parse($run->month.'-01');
        $approved = AttendanceRequest::where('user_id', $user->id)->where('kind', 'overtime')->where('status', 'approved')
            ->whereBetween('date', [$month->toDateString(), $month->endOfMonth()->toDateString()])->get(['date', 'minutes'])
            ->mapWithKeys(fn (AttendanceRequest $r) => [$r->date->toDateString() => (int) $r->minutes])->all();
        $slip->setAdjustments($this->ruleLines($tenant, $days, $s['late_days'], $gross, $daysInMonth, $approved));
        $slip->recalculate();

        return $slip;
    }

    /**
     * @param  array{adjustments?: list<array>, bonus?: int, other_deduction?: int, lop_days?: ?float, advance_recovery?: ?int, note?: ?string}  $data
     *   lop_days or advance_recovery null: back to what payroll works out
     */
    public function adjust(Payslip $slip, array $data): Payslip
    {
        return DB::transaction(function () use ($slip, $data) {
            $run = $this->lockDraft($slip->run);
            $slip = Payslip::whereKey($slip->id)->lockForUpdate()->firstOrFail()->setRelation('run', $run);
            $lines = $data['adjustments'] ?? $slip->adjustmentLines();
            // Older screens send one total for each side.
            foreach (['bonus' => ['earning', 'Bonus / incentive'], 'other_deduction' => ['deduction', 'Other deductions']] as $field => [$type, $name]) {
                if (array_key_exists($field, $data) && ! isset($data['adjustments'])) {
                    $lines = array_values(array_filter($lines, fn ($l) => $l['type'] !== $type));
                    if ($data[$field] > 0) {
                        $lines[] = ['name' => $name, 'type' => $type, 'amount' => (int) $data[$field]];
                    }
                }
            }
            $slip->setAdjustments(array_values($lines));
            if (array_key_exists('note', $data)) {
                $slip->note = $data['note'];
            }
            if (array_key_exists('lop_days', $data)) {
                $slip->lop_manual = $data['lop_days'] !== null;
                $slip->fill($this->lop($slip, (float) ($data['lop_days'] ?? $slip->absent_days + $slip->unpaid_leave_days)));
            }
            $room = $this->roomForAdvance($slip);
            $cuts = $slip->totalDeductions() - $slip->advance_recovery;
            if ($cuts > $slip->gross + $slip->bonus && isset($data['adjustments'])) {
                throw ValidationException::withMessages(['adjustments' => 'Deductions are more than this month’s salary.']);
            }
            if (array_key_exists('advance_recovery', $data)) {
                $slip->advance_manual = $data['advance_recovery'] !== null;
            }
            if (! $slip->advance_manual) {
                // Follows the plan again: what is left of the salary may have grown or shrunk.
                $slip->save();
                $leaving = EmployeeProfile::where('user_id', $slip->user_id)->value('date_of_leaving');
                $this->advances->planFor($slip, $run->month, $leaving && substr((string) $leaving, 0, 7) <= $run->month);
            } elseif (isset($data['advance_recovery'])) {
                if ($data['advance_recovery'] > $room) {
                    throw ValidationException::withMessages(['advance_recovery' => 'That is more than is left of this month’s salary ('.Money::format($room, Tenant::cached($slip->tenant_id)->currency).').']);
                }
                $this->advances->setOnSlip($slip, $data['advance_recovery']);
            } elseif ($slip->advance_recovery > $room) {
                $this->advances->setOnSlip($slip, $room);
            }
            $slip->recalculate();
            $slip->save();
            $run->refreshTotals();

            return $slip;
        });
    }

    public function finalize(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = $this->lockDraft($run);
            $run->update(['status' => 'finalized', 'finalized_at' => now()]);
            $slips = $run->payslips()->with('user')->get();
            $this->advances->settleFor($slips->modelKeys());
            $label = CarbonImmutable::parse($run->month.'-01')->format('F Y');
            $currency = Tenant::cached($run->tenant_id)->currency;
            DB::afterCommit(fn () => $slips->filter(fn (Payslip $s) => $s->user?->status === 'active')
                ->each(fn (Payslip $s) => $this->notifications->notifyUser($s->user, 'payslip_ready', "Payslip for $label", 'Net pay '.Money::format($s->net_pay, $currency).'. Open My HR to see it.', ['payslip_id' => $s->id])));

            return $run;
        });
    }

    /** Back to a draft to correct something. The advances it took back are owed again until it is finalized. */
    public function reopen(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'finalized') {
                throw ValidationException::withMessages(['status' => $run->status === 'paid' ? 'Undo the payment first.' : 'This payroll is still a draft.']);
            }
            $run->update(['status' => 'draft', 'finalized_at' => null]);
            $this->advances->settleFor($run->payslips()->pluck('id'));

            return $run;
        });
    }

    /** Salaries marked paid by mistake: their expenses leave the books and the payroll is finalized, not paid. */
    public function undoPay(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'paid') {
                throw ValidationException::withMessages(['status' => 'This payroll is not paid.']);
            }
            $expenses = Expense::whereIn('id', $run->payslips()->whereNotNull('expense_id')->pluck('expense_id'))->get();
            foreach ($expenses->map(fn (Expense $e) => $e->expense_date->toDateString())->unique() as $date) {
                app(OfficeDayCloseService::class)->assertOpen($date, 'status');
            }
            $run->payslips()->update(['expense_id' => null]);
            $expenses->each->delete();
            $run->update(['status' => 'finalized', 'paid_at' => null, 'payment_method' => null]);

            return $run;
        });
    }

    /** Mark salaries paid: one "Salaries & wages" expense per payslip, dated the pay date. */
    public function pay(PayrollRun $run, string $method, string $paidOn, User $by): PayrollRun
    {
        return DB::transaction(function () use ($run, $method, $paidOn, $by) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'finalized') {
                throw ValidationException::withMessages(['status' => $run->status === 'paid' ? 'This payroll is already paid.' : 'Finalize the payroll before paying it.']);
            }
            $category = ExpenseCategory::firstOrCreate(['name' => 'Salaries & wages'], ['is_active' => true]);
            $label = CarbonImmutable::parse($run->month.'-01')->format('M Y');
            foreach ($run->payslips()->with('user:id,name,branch_id')->get() as $slip) {
                if ($slip->net_pay <= 0) {
                    continue;
                }
                $expense = Expense::create([
                    'expense_date' => $paidOn, 'expense_category_id' => $category->id, 'amount' => $slip->net_pay,
                    'payment_method' => $method, 'paid_to' => $slip->user?->name, 'description' => "Salary for $label",
                    'branch_id' => $slip->user?->branch_id, 'user_id' => $slip->user_id, 'created_by' => $by->id,
                    'reference_no' => 'PAYROLL-'.$run->month,
                ]);
                $slip->update(['expense_id' => $expense->id]);
            }
            $run->update(['status' => 'paid', 'paid_at' => now(), 'payment_method' => $method]);

            return $run;
        });
    }

    public function payslipPdf(Payslip $slip): \Barryvdh\DomPDF\PDF
    {
        $slip->loadMissing(['run', 'user.branch']);
        $tenant = Tenant::cached($slip->tenant_id);
        $profile = EmployeeProfile::where('user_id', $slip->user_id)->first();
        $money = fn (int $v) => Money::format($v, $tenant->currency);
        $month = CarbonImmutable::parse($slip->run->month.'-01')->format('F Y');

        return Pdf::loadView('pdf.payslip', compact('slip', 'tenant', 'profile', 'money', 'month'))->setPaper('a4');
    }

    private function lockDraft(PayrollRun $run): PayrollRun
    {
        $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
        if ($run->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'This payroll is '.$run->status.' and can no longer be changed.']);
        }

        return $run;
    }
}
