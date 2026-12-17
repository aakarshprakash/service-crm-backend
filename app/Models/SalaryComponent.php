<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** An allowance or deduction the company uses in salaries, with its usual amount or percentage. */
class SalaryComponent extends Model
{
    use Auditable, BelongsToTenant;

    public const CALCS = ['fixed', 'percent_basic', 'percent_gross'];

    protected $fillable = ['name', 'type', 'calc', 'amount', 'percent', 'is_active'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'percent' => 'float', 'is_active' => 'boolean'];
    }
}
