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
 * Their office wallet pays first (wallet_amount), and only the rest goes on that balance.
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
        'user_id', 'job_id', 'expense_category_id', 'claim_date', 'amount', 'wallet_amount', 'wallet_on', 'paid_from', 'paid_by', 'description', 'receipt_path',
        'status', 'decided_by', 'decided_at', 'decision_note', 'expense_id', 'cash_close_id',
    ];

    protected $hidden = ['receipt_path'];

    protected $appends = ['receipt_url'];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date:Y-m-d',
            'amount' => 'integer',
            'wallet_amount' => 'integer',
            'wallet_on' => 'date:Y-m-d',
            'decided_at' => 'datetime',
        ];
    }

    /** The part not paid from the office wallet: what comes off the cash a technician hands over. */
    public function cashPart(): int
    {
        return $this->amount - (int) $this->wallet_amount;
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
