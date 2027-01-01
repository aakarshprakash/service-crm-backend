<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** HR details for a staff member: job info, salary structure, bank details, weekly offs. */
class EmployeeProfile extends Model
{
    use Auditable, BelongsToTenant;

    protected $fillable = [
        'user_id', 'stage', 'employee_code', 'designation', 'department', 'employment_type', 'date_of_joining', 'probation_ends_on', 'date_of_leaving',
        'monthly_salary', 'basic_salary', 'components', 'weekly_offs', 'shift_id', 'track_attendance', 'bank_name', 'bank_account', 'ifsc', 'pan', 'uan', 'esi_no',
        'date_of_birth', 'personal_email', 'address', 'blood_group', 'emergency_name', 'emergency_relation', 'emergency_phone',
        'resigned_on', 'exit_type', 'exit_reason', 'checklist',
    ];

    protected function casts(): array
    {
        return [
            'date_of_joining' => 'date:Y-m-d',
            'track_attendance' => 'boolean',
            'date_of_leaving' => 'date:Y-m-d',
            'date_of_birth' => 'date:Y-m-d',
            'probation_ends_on' => 'date:Y-m-d',
            'resigned_on' => 'date:Y-m-d',
            'monthly_salary' => 'integer',
            'basic_salary' => 'integer',
            'checklist' => 'array',
            'components' => 'array',
            'weekly_offs' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** ISO weekdays off (7 = Sunday). Defaults to Sunday. */
    /** Days off (ISO weekdays, 7 = Sunday): this person's own if set, else their shift's, else Sunday. */
    public function weeklyOffs(?Shift $shift = null): array
    {
        return array_map('intval', $this->weekly_offs ?? $shift?->weekly_offs ?? [7]);
    }

    /** @return array{earnings: list<array{name: string, amount: int}>, deductions: list<array{name: string, amount: int}>} */
    public function salaryBreakup(): array
    {
        $earnings = [];
        $deductions = [];
        foreach ($this->components ?? [] as $c) {
            $line = ['name' => (string) $c['name'], 'amount' => (int) $c['amount']];
            ($c['type'] ?? 'earning') === 'deduction' ? $deductions[] = $line : $earnings[] = $line;
        }
        $listed = array_sum(array_column($earnings, 'amount'));
        if ($this->basic_salary !== null) {
            array_unshift($earnings, ['name' => 'Basic salary', 'amount' => $this->basic_salary]);

            return compact('earnings', 'deductions');
        }
        // Whatever part of the gross isn't itemised is shown as "Basic / other".
        if ($this->monthly_salary > $listed) {
            array_unshift($earnings, ['name' => $listed ? 'Other allowances' : 'Basic salary', 'amount' => $this->monthly_salary - $listed]);
        }

        return compact('earnings', 'deductions');
    }
}
