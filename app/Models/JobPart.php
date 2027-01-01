<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A part ordered for a job. Its status is chosen by the office; when it isn't, it is worked out from the quantities. */
class JobPart extends Model
{
    use Auditable, BelongsToTenant;

    public const STATUSES = ['to_order', 'ordered', 'reordered', 'partly_received', 'received', 'returned', 'cancelled'];

    public const ARRIVED = ['partly_received', 'received'];

    /** Ordered (again) and not here yet. */
    public const ON_ORDER = ['ordered', 'reordered'];

    /** No longer coming: the job doesn't wait for these, and they don't count in the job list's part badge. */
    public const CLOSED = ['returned', 'cancelled'];

    public const COVERAGES = ['warranty', 'non_warranty'];

    protected $fillable = [
        'job_id', 'part_name', 'part_code', 'status', 'coverage', 'quantity_needed', 'quantity_ordered', 'quantity_received', 'cost',
        'ordered_on', 'expected_on', 'received_on', 'supplier', 'reference', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'cost' => 'integer',
            'quantity_needed' => 'float',
            'quantity_ordered' => 'float',
            'quantity_received' => 'float',
            'ordered_on' => 'date:Y-m-d',
            'expected_on' => 'date:Y-m-d',
            'received_on' => 'date:Y-m-d',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ServiceJob::class, 'job_id');
    }

    /** to_order → ordered → partly_received → received. With no quantity needed, any arrival counts as all of it. */
    public function statusFromQuantities(): string
    {
        $received = (float) $this->quantity_received;
        if ($received > 0) {
            return $this->quantity_needed > 0 && $received < $this->quantity_needed ? 'partly_received' : 'received';
        }

        return $this->quantity_ordered > 0 || $this->ordered_on !== null ? 'ordered' : 'to_order';
    }
}
