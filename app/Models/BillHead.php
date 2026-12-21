<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A named charge with its usual amount (Settings → Master data), picked when billing a visit. */
class BillHead extends Model
{
    use Auditable, BelongsToTenant;

    protected $fillable = ['name', 'amount', 'is_active'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'is_active' => 'boolean'];
    }
}
