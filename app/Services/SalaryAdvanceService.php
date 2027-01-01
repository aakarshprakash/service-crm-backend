<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\SalaryAdvanceRecovery;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Salary advances: asked for by the employee (or entered by the office), approved, paid, and taken back from the
 * next salaries. In the books the advance is paid out under "Salary advance", and the salary it comes off is paid
 * that much lower, so the two together are the full salary cost.
 */
class SalaryAdvanceService
{
    public const MAX_MONTHS = 24;

    public function __construct(private NotificationService $notifications) {}

    public function request(User $user, int $amount, ?string $reason, int $months): SalaryAdvance
    {
        return DB::transaction(function () use ($user, $amount, $reason, $months) {
            User::whereKey($user->id)->lockForUpdate()->first();
            if (SalaryAdvance::where('user_id', $user->id)->where('status', 'requested')->exists()) {
                throw ValidationException::withMessages(['amount' => 'You already have a request waiting. Cancel it to ask for a different amount.']);
            }
            $advance = SalaryAdvance::create([
                'user_id' => $user->id, 'requested_amount' => $amount, 'reason' => $reason, 'months' => $months, 'status' => 'requested', 'requested_by' => $user->id,
            ]);
            DB::afterCommit(fn () => $this->notifications->notifyRoles(['admin', 'accountant', 'hr_executive'], 'salary_advance_requested', 'Salary advance request',
                "{$user->name} asked for a salary advance of {$this->money($advance, $amount)}.", ['salary_advance_id' => $advance->id]));

            return $advance;
        });
    }

    /**
     * Approving hands the money over: the advance is approved and paid in one step, on the day it is approved, so it
     * shows in the daily register that day.
     *
     * @param  array{amount: int, months: int, recover_from: string, note?: ?string, payment_method: string, paid_on: string, reference_no?: ?string}  $data
     */
    public function approve(SalaryAdvance $advance, array $data, User $by): SalaryAdvance
    {
        $advance = DB::transaction(function () use ($advance, $data, $by) {
            $advance = $this->locked($advance, ['requested'], 'This request is already decided.');
            $this->assertNotOwn($advance, $by);
            $advance->update([
                'status' => 'approved', 'amount' => $data['amount'], 'months' => $data['months'], 'monthly_amount' => self::installment($data['amount'], $data['months']),
                'recover_from' => $data['recover_from'], 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null,
            ]);
            $this->book($advance, $data, $by);

            return $advance;
        });
        $this->tell($advance, 'Salary advance approved and paid', "Your salary advance of {$this->money($advance, $advance->amount)} is approved and paid.".($advance->amount !== $advance->requested_amount ? " You asked for {$this->money($advance, $advance->requested_amount)}." : '').' '.$this->recoveryNote($advance));

        return $advance;
    }

    public function reject(SalaryAdvance $advance, string $note, User $by): SalaryAdvance
    {
        $advance = DB::transaction(function () use ($advance, $note, $by) {
            // An approved one can still be turned down until the money is paid.
            $advance = $this->locked($advance, ['requested', 'approved'], 'This request can no longer be rejected.');
            $this->assertNotOwn($advance, $by);
            $advance->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            return $advance;
        });
        $this->tell($advance, 'Salary advance not approved', "Your request for {$this->money($advance, $advance->requested_amount)} was not approved. {$note}");

        return $advance;
    }

    public function cancel(SalaryAdvance $advance): SalaryAdvance
    {
        return DB::transaction(function () use ($advance) {
            $advance = $this->locked($advance, ['requested'], 'Only a request that is still waiting can be cancelled.');
            $advance->update(['status' => 'cancelled']);

            return $advance;
        });
    }

    /**
     * Entered by the office: no request to decide, and the money is given now.
     *
     * @param  array{amount: int, months: int, recover_from: string, reason?: ?string, payment_method: string, paid_on: string, reference_no?: ?string}  $data
     */
    public function create(User $employee, array $data, User $by): SalaryAdvance
    {
        if ($employee->id === $by->id && $by->role !== Role::Admin) {
            throw ValidationException::withMessages(['user_id' => 'Someone else must enter your own advance. You can ask for one under My HR.']);
        }

        return DB::transaction(function () use ($employee, $data, $by) {
            $advance = SalaryAdvance::create([
                'user_id' => $employee->id, 'requested_amount' => $data['amount'], 'amount' => $data['amount'], 'reason' => $data['reason'] ?? null,
                'months' => $data['months'], 'monthly_amount' => self::installment($data['amount'], $data['months']), 'recover_from' => $data['recover_from'],
                'status' => 'approved', 'requested_by' => $by->id, 'decided_by' => $by->id, 'decided_at' => now(),
            ]);
            $this->book($advance, $data, $by);

            return $advance;
        });
    }

    /**
     * Pay an advance that was approved without being paid (before approving paid it at once, or after a payment was
     * undone).
     *
     * @param  array{payment_method: string, paid_on: string, reference_no?: ?string}  $data
     */
    public function pay(SalaryAdvance $advance, array $data, User $by): SalaryAdvance
    {
        $advance = DB::transaction(function () use ($advance, $data, $by) {
            $advance = $this->locked($advance, ['approved'], $advance->status === 'requested' ? 'Approve the request first.' : 'This advance is already paid or closed.');
            $this->assertNotOwn($advance, $by);
            $this->book($advance, $data, $by);

            return $advance;
        });
        $this->tell($advance, 'Salary advance paid', "{$this->money($advance, $advance->amount)} was paid. ".$this->recoveryNote($advance));

        return $advance;
    }

    /**
     * Book the payment: an expense under "Salary advance" on the day the money was given (the daily register shows it
     * that day), and the advance becomes paid. Call inside a transaction, with the advance approved and locked.
     *
     * @param  array{payment_method: string, paid_on: string, reference_no?: ?string}  $data
     */
    public function book(SalaryAdvance $advance, array $data, User $by): void
    {
        $employee = User::findOrFail($advance->user_id);
        $expense = new Expense([
            'expense_date' => $data['paid_on'], 'expense_category_id' => ExpenseCategory::firstOrCreate(['name' => 'Salary advance'], ['is_active' => true])->id,
            'amount' => $advance->amount, 'payment_method' => $data['payment_method'], 'paid_to' => $employee->name, 'reference_no' => $data['reference_no'] ?? null,
            'description' => 'Salary advance', 'branch_id' => $employee->branch_id, 'user_id' => $employee->id, 'created_by' => $by->id,
        ]);
        // Their own salary, not job money: it must not come off what a technician hands over.
        $expense->forceFill(['on_balance' => false])->save();
        $advance->update(['status' => 'paid', 'expense_id' => $expense->id, 'paid_on' => $data['paid_on'], 'payment_method' => $data['payment_method'], 'reference_no' => $data['reference_no'] ?? null]);
    }

    private function recoveryNote(SalaryAdvance $advance): string
    {
        return "{$this->money($advance, $advance->monthly_amount)} comes off your salary each month from ".CarbonImmutable::parse($advance->recover_from.'-01')->format('F Y').'.';
    }

    /** Paid by mistake: the payment leaves the books and the advance is waiting to be paid again. */
    public function undoPayment(SalaryAdvance $advance): SalaryAdvance
    {
        return DB::transaction(function () use ($advance) {
            $advance = $this->locked($advance, ['paid'], 'This advance is not paid.');
            if ($advance->recoveries()->exists()) {
                throw ValidationException::withMessages(['status' => 'Part of it is already taken back, or is on a payroll draft. It can’t be undone.']);
            }
            $expense = $advance->expense_id ? Expense::find($advance->expense_id) : null;
            if ($expense) {
                app(OfficeDayCloseService::class)->assertOpen($expense->expense_date->toDateString(), 'status');
            }
            $advance->update(['status' => 'approved', 'expense_id' => null, 'paid_on' => null, 'payment_method' => null, 'reference_no' => null]);
            $expense?->delete();

            return $advance;
        });
    }

    /** @param  array{amount: int, payment_method: string, paid_on: string, reference_no?: ?string}  $data */
    public function repay(SalaryAdvance $advance, array $data, User $by): SalaryAdvance
    {
        return DB::transaction(function () use ($advance, $data, $by) {
            $advance = $this->locked($advance, ['paid'], 'There is nothing to pay back.');
            $free = $this->free($advance);
            if ($data['amount'] > $free) {
                throw ValidationException::withMessages(['amount' => $free < $advance->outstanding
                    ? "Only {$this->money($advance, $free)} can be paid back: the rest is on a payroll draft."
                    : "Only {$this->money($advance, $free)} is left to pay back."]);
            }
            $employee = User::findOrFail($advance->user_id);
            $income = Income::create([
                'income_date' => $data['paid_on'], 'income_category_id' => IncomeCategory::firstOrCreate(['name' => 'Salary advance returned'], ['is_active' => true])->id,
                'amount' => $data['amount'], 'payment_method' => $data['payment_method'], 'received_from' => $employee->name, 'reference_no' => $data['reference_no'] ?? null,
                'description' => 'Salary advance paid back', 'branch_id' => $employee->branch_id, 'created_by' => $by->id,
            ]);
            $advance->recoveries()->create(['income_id' => $income->id, 'amount' => $data['amount'], 'recovered_on' => $data['paid_on'], 'created_by' => $by->id]);
            Audit::log('salary_advance.repaid', $advance, ['amount' => $data['amount']]);

            return $this->settle($advance);
        });
    }

    /** Change how much comes off each salary, for what is still owed. */
    public function replan(SalaryAdvance $advance, int $monthly, string $from): SalaryAdvance
    {
        if (! in_array($advance->status, ['approved', 'paid'], true)) {
            throw ValidationException::withMessages(['monthly_amount' => 'This advance is closed.']);
        }
        $left = $advance->amount - $advance->recovered;
        if ($monthly > $left) {
            throw ValidationException::withMessages(['monthly_amount' => "Only {$this->money($advance, $left)} is left."]);
        }
        $months = (int) ceil($left / $monthly);
        if ($months > 60) {
            throw ValidationException::withMessages(['monthly_amount' => "That would take {$months} months. Take back more each month."]);
        }
        $advance->update(['monthly_amount' => $monthly, 'months' => $months, 'recover_from' => $from]);

        return $advance;
    }

    // ---- Payroll ------------------------------------------------------------------

    /** Puts this month's instalments on a draft payslip. $all: their last salary, so everything left comes off. */
    public function planFor(Payslip $slip, string $month, bool $all = false): void
    {
        $slip->recoveries()->delete();
        $slip->advance_recovery = 0;
        $slip->recalculate();
        $room = $slip->net_pay;
        $total = 0;
        foreach ($this->owedBy($slip->user_id)->filter(fn (SalaryAdvance $a) => ! $a->recover_from || $a->recover_from <= $month) as $advance) {
            $take = min($all ? PHP_INT_MAX : max(1, $advance->monthly_amount), $this->free($advance), $room);
            if ($take <= 0) {
                continue;
            }
            $slip->recoveries()->create(['salary_advance_id' => $advance->id, 'amount' => $take]);
            $room -= $take;
            $total += $take;
        }
        $slip->advance_recovery = $total;
        $slip->recalculate();
        $slip->save();
    }

    /** The office sets how much comes off this payslip: taken from the oldest advance first. */
    public function setOnSlip(Payslip $slip, int $amount): void
    {
        $slip->recoveries()->delete();
        $left = $amount;
        foreach ($this->owedBy($slip->user_id) as $advance) {
            $take = min($left, $this->free($advance));
            if ($take > 0) {
                $slip->recoveries()->create(['salary_advance_id' => $advance->id, 'amount' => $take]);
                $left -= $take;
            }
        }
        if ($left > 0) {
            throw ValidationException::withMessages(['advance_recovery' => $amount === $left ? 'They have no salary advance to take back.' : 'They only owe '.Money::format($amount - $left, Tenant::cached($slip->tenant_id)->currency).' in salary advances.']);
        }
        $slip->advance_recovery = $amount;
    }

    /** After a payroll is finalized or reopened: what its payslips took back counts, or stops counting. */
    public function settleFor(iterable $slipIds): void
    {
        $ids = SalaryAdvanceRecovery::whereIn('payslip_id', $slipIds)->distinct()->pluck('salary_advance_id');
        SalaryAdvance::whereIn('id', $ids)->lockForUpdate()->get()->each(fn (SalaryAdvance $a) => $this->settle($a));
    }

    /** What someone still owes that no payslip has taken yet. */
    public function owed(int $userId): int
    {
        return (int) $this->owedBy($userId)->sum(fn (SalaryAdvance $a) => $this->free($a));
    }

    private function owedBy(int $userId)
    {
        return SalaryAdvance::where('user_id', $userId)->owed()->orderBy('paid_on')->orderBy('id')->get();
    }

    private function settle(SalaryAdvance $advance): SalaryAdvance
    {
        $recovered = (int) $advance->recoveries()->where(fn ($q) => $q->whereNull('payslip_id')->orWhereHas('payslip.run', fn ($r) => $r->where('status', '!=', 'draft')))->sum('amount');
        $advance->update(['recovered' => $recovered, 'status' => $recovered >= $advance->amount ? 'closed' : 'paid']);

        return $advance;
    }

    /** What isn't taken back yet, not even on a payroll draft. */
    private function free(SalaryAdvance $advance): int
    {
        return max(0, $advance->amount - (int) $advance->recoveries()->sum('amount'));
    }

    public static function installment(int $amount, int $months): int
    {
        // Whole rupees; the last month takes what is left.
        return min($amount, (int) (ceil($amount / max(1, $months) / 100) * 100));
    }

    private function locked(SalaryAdvance $advance, array $statuses, string $message): SalaryAdvance
    {
        $advance = SalaryAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
        if (! in_array($advance->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $advance;
    }

    private function assertNotOwn(SalaryAdvance $advance, User $by): void
    {
        if ($advance->user_id === $by->id && $by->role !== Role::Admin) {
            throw ValidationException::withMessages(['status' => 'Someone else must decide and pay your own advance.']);
        }
    }

    private function tell(SalaryAdvance $advance, string $title, string $message): void
    {
        $this->notifications->notifyUser(User::findOrFail($advance->user_id), 'salary_advance_decided', $title, trim($message), ['salary_advance_id' => $advance->id, 'mine' => true]);
    }

    private function money(SalaryAdvance $advance, int $amount): string
    {
        return Money::format($amount, Tenant::cached($advance->tenant_id)->currency ?? 'INR');
    }
}
