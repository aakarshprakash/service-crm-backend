<?php

use App\Models\SalaryAdvance;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SalaryAdvanceService;
use App\Support\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Approving a salary advance now pays it at once. Advances approved before that were never marked paid, so they
 * never reached the daily register: record each one as paid in cash on the day it was approved (the office can
 * undo the payment and pay it again by UPI or bank if that's how it was given).
 *
 * Runs once per advance: a paid advance is no longer "approved".
 */
return new class extends Migration
{
    public function up(): void
    {
        $context = app(TenantContext::class);
        $rows = $context->withoutScope(fn () => SalaryAdvance::where('status', 'approved')->whereNull('expense_id')->orderBy('id')->get());

        foreach ($rows->groupBy('tenant_id') as $tenantId => $advances) {
            $tenant = Tenant::find($tenantId);
            if (! $tenant) {
                continue;
            }
            $context->runAs($tenant->id, function () use ($advances, $tenant) {
                foreach ($advances as $advance) {
                    $by = User::find($advance->decided_by ?? $advance->requested_by);
                    if (! $by) {
                        continue;
                    }
                    $paidOn = ($advance->decided_at ?? $advance->created_at)->copy()->timezone($tenant->timezone)->toDateString();
                    DB::transaction(function () use ($advance, $paidOn, $by) {
                        $locked = SalaryAdvance::whereKey($advance->id)->lockForUpdate()->first();
                        if ($locked?->status === 'approved' && ! $locked->expense_id) {
                            app(SalaryAdvanceService::class)->book($locked, ['payment_method' => 'cash', 'paid_on' => $paidOn, 'reference_no' => null], $by);
                        }
                    });
                }
            });
        }
    }

    public function down(): void
    {
        // Payments stay in the books; undo one from HR → Salary advances if needed.
    }
};
