<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A punch correction a staff member asked for, or the office's decision on a day's overtime. */
class AttendanceRequest extends Model
{
    use Auditable, BelongsToTenant;

    public const REASONS = ['forgot_out', 'forgot_in', 'field_work', 'wrong_time', 'other'];

    protected $fillable = ['user_id', 'date', 'kind', 'in_time', 'out_time', 'minutes', 'reason', 'status', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'decided_at' => 'datetime', 'minutes' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
