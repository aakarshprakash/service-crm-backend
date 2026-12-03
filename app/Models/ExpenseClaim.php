<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToTenant;
use App\Support\SignedUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An expense a staff member paid in the field (fuel, parking, a part bought locally…).
 * It becomes a real Expense only when the office approves it. A technician's goes on their running balance with
 * the company ("cash_in_hand"), settled at the daily cash close; anyone else's is paid back on approval.
 */
class ExpenseClaim extends Model
{
    use BelongsToTenant;

    public const PAID_FROM = ['cash_in_hand', 'own_money'];

    /** Never chosen by anyone: it follows from who the expense is for. */
    public static function paidFromFor(?User $user): string
    {
        return $user?->role === Role::Technician ? 'cash_in_hand' : 'own_money';
    }

    protected $fillable = [
        'user_id', 'job_id', 'expense_category_id', 'claim_date', 'amount', 'paid_from', 'paid_by', 'description', 'receipt_path',
        'status', 'decided_by', 'decided_at', 'decision_note', 'expense_id', 'cash_close_id',
    ];

    protected $hidden = ['receipt_path'];

    protected $appends = ['receipt_url'];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date:Y-m-d',
            'amount' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function getReceiptUrlAttribute(): ?string
    {
        return $this->id && $this->receipt_path
            ? SignedUrl::stable('files.receipt', ['claim' => $this->id], 30)
            : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'job_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function cashClose(): BelongsTo
    {
        return $this->belongsTo(CashClose::class);
    }
}
