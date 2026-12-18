<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of a salary advance taken back: from a payslip, or paid back by the employee. */
class SalaryAdvanceRecovery extends Model
{
    use BelongsToTenant;

    protected $fillable = ['salary_advance_id', 'payslip_id', 'income_id', 'amount', 'recovered_on', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'recovered_on' => 'date:Y-m-d'];
    }

    public function advance(): BelongsTo
    {
        return $this->belongsTo(SalaryAdvance::class, 'salary_advance_id');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }
}
