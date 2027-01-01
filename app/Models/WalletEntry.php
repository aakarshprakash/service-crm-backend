<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LockedByClosedYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money put into a technician's office wallet, or given back from it. See WalletService. */
class WalletEntry extends Model
{
    use Auditable, BelongsToTenant, LockedByClosedYear;

    /** See LockedByClosedYear. */
    private const YEAR_LOCK = ['date' => 'entry_date', 'fields' => ['amount', 'method', 'type']];

    public const TYPES = ['topup', 'return'];

    public const METHODS = CashAdvance::METHODS;

    protected $fillable = ['technician_id', 'type', 'entry_date', 'amount', 'method', 'reference_no', 'note', 'recorded_by'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'amount' => 'integer',
        ];
    }

    public function isTopup(): bool
    {
        return $this->type === 'topup';
    }

    /** "Wallet advance to Ravi", for a line in the books. */
    public function particulars(): string
    {
        return ($this->isTopup() ? 'Wallet advance to ' : 'Wallet money returned by ').($this->technician?->name ?? 'technician');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
