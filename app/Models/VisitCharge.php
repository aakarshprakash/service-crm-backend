<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a visit's bill that doesn't come from stock: a charge, or a spare part typed in by name. */
class VisitCharge extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'job_id', 'job_visit_id', 'type', 'bill_head_id', 'item_id', 'job_part_id', 'description', 'quantity', 'unit_price', 'total_price', 'under_warranty',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price' => 'integer',
            'total_price' => 'integer',
            'under_warranty' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $c) => $c->total_price = self::total((float) $c->quantity, (int) $c->unit_price));
    }

    public static function total(float $quantity, int $unitPrice): int
    {
        return (int) round($quantity * $unitPrice);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(JobVisit::class, 'job_visit_id');
    }
}
