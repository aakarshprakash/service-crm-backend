<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Salary paid early, taken back from the next salaries. Not a technician's job money (CashAdvance): it never
 * touches what they hand over.
 */
class SalaryAdvance extends Model
{
    use Auditable, BelongsToTenant;

    protected $fillable = [
        'user_id', 'requested_amount', 'amount', 'reason', 'status', 'months', 'monthly_amount', 'recover_from', 'recovered',
        'requested_by', 'decided_by', 'decided_at', 'decision_note', 'paid_on', 'payment_method', 'reference_no', 'expense_id',
    ];

    protected $attributes = ['amount' => 0, 'monthly_amount' => 0, 'recovered' => 0, 'status' => 'requested', 'recover_from' => null];

    protected $appends = ['outstanding'];

    protected function casts(): array
    {
        return [
            'requested_amount' => 'integer', 'amount' => 'integer', 'months' => 'integer', 'monthly_amount' => 'integer', 'recovered' => 'integer',
            'decided_at' => 'datetime', 'paid_on' => 'date:Y-m-d',
        ];
    }

    /** Still to be taken back. Nothing until it is paid out. */
    public function getOutstandingAttribute(): int
    {
        return $this->status === 'paid' ? max(0, $this->amount - $this->recovered) : 0;
    }

    public function scopeOwed(Builder $q): void
    {
        $q->where('status', 'paid')->whereColumn('recovered', '<', 'amount');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function recoveries(): HasMany
    {
        return $this->hasMany(SalaryAdvanceRecovery::class);
    }
}
