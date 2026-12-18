<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payslip extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'payroll_run_id', 'user_id', 'days_in_month', 'working_days', 'present_days', 'paid_leave_days', 'unpaid_leave_days',
        'absent_days', 'holidays', 'weekly_offs', 'lop_days', 'gross', 'earnings', 'deductions', 'lop_amount', 'bonus',
        'other_deduction', 'net_pay', 'note', 'expense_id', 'adjustments', 'advance_recovery', 'advance_manual', 'lop_manual',
    ];

    protected function casts(): array
    {
        return [
            'working_days' => 'float',
            'present_days' => 'float',
            'paid_leave_days' => 'float',
            'unpaid_leave_days' => 'float',
            'absent_days' => 'float',
            'holidays' => 'float',
            'weekly_offs' => 'float',
            'lop_days' => 'float',
            'gross' => 'integer',
            'earnings' => 'array',
            'deductions' => 'array',
            'lop_amount' => 'integer',
            'bonus' => 'integer',
            'other_deduction' => 'integer',
            'net_pay' => 'integer',
            'adjustments' => 'array',
            'advance_recovery' => 'integer',
            'advance_manual' => 'boolean',
            'lop_manual' => 'boolean',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recoveries(): HasMany
    {
        return $this->hasMany(SalaryAdvanceRecovery::class);
    }

    public function totalDeductions(): int
    {
        return (int) array_sum(array_column($this->deductions ?? [], 'amount')) + $this->lop_amount + $this->other_deduction + (int) $this->advance_recovery;
    }

    /**
     * Extras and cuts for this month only, one line each. Payslips from before lines were kept have just the totals.
     *
     * @return list<array{name: string, type: string, amount: int}>
     */
    public function adjustmentLines(): array
    {
        return $this->adjustments ?? array_values(array_filter([
            $this->bonus > 0 ? ['name' => 'Bonus / incentive', 'type' => 'earning', 'amount' => $this->bonus] : null,
            $this->other_deduction > 0 ? ['name' => 'Other deductions', 'type' => 'deduction', 'amount' => $this->other_deduction] : null,
        ]));
    }

    /** @param  list<array{name: string, type: string, amount: int}>  $lines */
    public function setAdjustments(array $lines): void
    {
        $this->adjustments = $lines;
        $this->bonus = (int) collect($lines)->where('type', 'earning')->sum('amount');
        $this->other_deduction = (int) collect($lines)->where('type', 'deduction')->sum('amount');
    }

    /** Net = gross + bonus − fixed deductions − loss of pay − other deductions − salary advance, never below zero. */
    public function recalculate(): void
    {
        $this->net_pay = max(0, $this->gross + $this->bonus - $this->totalDeductions());
    }
}
