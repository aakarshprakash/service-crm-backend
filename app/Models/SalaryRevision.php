<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An employee's salary from a month onwards. */
class SalaryRevision extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'effective_from', 'basic_salary', 'monthly_salary', 'components', 'reason', 'applied', 'created_by'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'basic_salary' => 'integer',
            'monthly_salary' => 'integer',
            'components' => 'array',
            'applied' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
