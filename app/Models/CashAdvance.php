<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LockedByClosedYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money the office paid a technician (for job expenses, or to settle what it owed them). Not an expense: it goes on
 * their running balance, against their collections and approved expenses, and is settled at the cash close.
 */
class CashAdvance extends Model
{
    use Auditable, BelongsToTenant, LockedByClosedYear;

    /** See LockedByClosedYear. */
    private const YEAR_LOCK = ['date' => 'given_on', 'fields' => ['amount', 'method']];

    public const METHODS = ['cash', 'upi', 'bank_transfer', 'cheque'];

    protected $fillable = ['technician_id', 'given_on', 'amount', 'method', 'reference_no', 'note', 'cash_close_id', 'given_by'];

    protected function casts(): array
    {
        return [
            'given_on' => 'date:Y-m-d',
            'amount' => 'integer',
        ];
    }

    /** Paid out of the bank (anything but cash): in the books it moves money from the bank into cash. */
    public function fromBank(): bool
    {
        return $this->method !== 'cash';
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by');
    }

    public function cashClose(): BelongsTo
    {
        return $this->belongsTo(CashClose::class);
    }
}
