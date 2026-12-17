<?php

use App\Services\TenantProvisioningService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR from joining to leaving: a master list of salary components, dated salary changes, personal details and
 * documents, the joining and leaving checklists, and salary advances taken back through payroll.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('type', 10); // earning | deduction
            $table->string('calc', 20)->default('fixed'); // fixed | percent_basic | percent_gross
            $table->unsignedBigInteger('amount')->default(0); // usual amount, when fixed
            $table->decimal('percent', 6, 3)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->string('stage', 15)->default('active')->after('user_id'); // onboarding | active | notice | exited
            $table->string('employment_type', 20)->nullable()->after('department');
            $table->date('probation_ends_on')->nullable()->after('date_of_joining');
            // Null: salary entered before basic pay was kept apart; only the gross is known.
            $table->bigInteger('basic_salary')->nullable()->after('monthly_salary');
            $table->date('date_of_birth')->nullable();
            $table->string('personal_email', 150)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->string('emergency_name', 100)->nullable();
            $table->string('emergency_relation', 50)->nullable();
            $table->string('emergency_phone', 20)->nullable();
            $table->string('esi_no', 30)->nullable();
            $table->date('resigned_on')->nullable();
            $table->string('exit_type', 20)->nullable(); // resigned | terminated | contract_ended | absconded | other
            $table->string('exit_reason', 500)->nullable();
            $table->json('checklist')->nullable(); // {item: {at, by}} for items ticked by hand
        });

        // A salary from a month onwards. Payroll uses the one in force that month, so a raise never changes past months.
        Schema::create('salary_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from'); // first day of a month
            $table->bigInteger('basic_salary')->nullable();
            $table->bigInteger('monthly_salary');
            $table->json('components')->nullable();
            $table->string('reason', 200)->nullable();
            $table->boolean('applied')->default(false); // copied to the employee's current salary
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'effective_from']);
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('title', 100)->nullable();
            $table->date('expires_on')->nullable();
            $table->string('path');
            $table->string('filename', 200);
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'type']);
        });

        Schema::create('salary_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('requested_amount');
            $table->bigInteger('amount')->default(0); // approved
            $table->string('reason', 500)->nullable();
            $table->string('status', 15)->default('requested'); // requested | approved | rejected | cancelled | paid | closed
            $table->unsignedTinyInteger('months')->default(1); // taken back over this many salaries
            $table->bigInteger('monthly_amount')->default(0);
            $table->string('recover_from', 7)->nullable(); // YYYY-MM
            $table->bigInteger('recovered')->default(0); // taken back by finalized payrolls and repayments
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->date('paid_on')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('reference_no', 100)->nullable();
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('salary_advance_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('salary_advance_id')->constrained()->cascadeOnDelete();
            // From a salary, or paid back by the employee (then it is in the books as income).
            $table->foreignId('payslip_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('income_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('amount');
            $table->date('recovered_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('payslips', function (Blueprint $table) {
            // [{name, type, amount}]: bonus and other_deduction are their totals.
            $table->json('adjustments')->nullable()->after('other_deduction');
            $table->bigInteger('advance_recovery')->default(0)->after('adjustments');
            $table->boolean('advance_manual')->default(false)->after('advance_recovery'); // set by hand: recalculating keeps it
            $table->boolean('lop_manual')->default(false)->after('lop_days');
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->json('left_out')->nullable(); // user ids taken off this payroll by hand
        });

        $now = now();
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::table('salary_components')->insertOrIgnore(array_map(fn ($c) => $c + [
                'tenant_id' => $tenantId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ], TenantProvisioningService::DEFAULT_SALARY_COMPONENTS));
        }
        // People with a last working day already behind them have left.
        DB::table('employee_profiles')->where('date_of_leaving', '<', now()->toDateString())->update(['stage' => 'exited']);
        DB::table('employee_profiles')->where('date_of_leaving', '>=', now()->toDateString())->update(['stage' => 'notice']);
    }

    public function down(): void
    {
        Schema::table('payslips', fn (Blueprint $table) => $table->dropColumn(['adjustments', 'advance_recovery', 'advance_manual', 'lop_manual']));
        Schema::table('payroll_runs', fn (Blueprint $table) => $table->dropColumn('left_out'));
        Schema::dropIfExists('salary_advance_recoveries');
        Schema::dropIfExists('salary_advances');
        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('salary_revisions');
        Schema::table('employee_profiles', fn (Blueprint $table) => $table->dropColumn([
            'stage', 'employment_type', 'probation_ends_on', 'basic_salary', 'date_of_birth', 'personal_email', 'address', 'blood_group',
            'emergency_name', 'emergency_relation', 'emergency_phone', 'esi_no', 'resigned_on', 'exit_type', 'exit_reason', 'checklist',
        ]));
        Schema::dropIfExists('salary_components');
    }
};
