<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LockedByClosedYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use Auditable, BelongsToTenant, LockedByClosedYear;

    /** See LockedByClosedYear. */
    private const YEAR_LOCK = ['date' => 'expense_date', 'fields' => ['amount', 'payment_method', 'expense_category_id']];

    public const METHODS = ['cash', 'upi', 'cheque', 'bank_transfer'];

    protected $fillable = [
        'expense_date', 'expense_category_id', 'amount', 'payment_method', 'paid_to', 'reference_no',
        'description', 'branch_id', 'user_id', 'created_by', 'cash_close_id',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'amount' => 'integer',
        ];
    }

    /** Why this can't be changed as an ordinary expense: it is a salary or an advance, undone where it was paid. */
    public function salaryLock(): ?string
    {
        return match (true) {
            Payslip::where('expense_id', $this->id)->exists() => 'This expense is a salary payment. Undo the payment under HR → Payroll instead.',
            SalaryAdvance::where('expense_id', $this->id)->exists() => 'This expense is a salary advance. Undo the payment under HR → Salary advances instead.',
            default => null,
        };
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
