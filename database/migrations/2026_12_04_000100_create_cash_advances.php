<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A technician's running balance with the company: collections + money the office paid them − approved expenses.
 * cash_advances holds what the office paid them (not an expense; their claims are the expenses). Expenses no longer
 * say whose money paid them, so a technician's claims still waiting move onto that balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('technician_id')->constrained('users')->cascadeOnDelete();
            $table->date('given_on');
            $table->bigInteger('amount');
            // cash: from the office drawer. upi / bank_transfer / cheque: from the bank.
            $table->string('method', 20);
            $table->string('reference_no', 100)->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('cash_close_id')->nullable()->constrained('cash_closes')->nullOnDelete();
            $table->foreignId('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'technician_id', 'cash_close_id']);
            $table->index(['tenant_id', 'given_on']);
        });

        Schema::table('cash_closes', function (Blueprint $table) {
            $table->bigInteger('total_advances')->default(0)->after('total_digital_collected');
        });

        // Cash advances paid out of the office drawer: one of the drawer's flows.
        Schema::table('office_day_closes', function (Blueprint $table) {
            $table->bigInteger('advances')->default(0)->after('to_bank');
        });

        // Technicians' claims waiting as "own money" now go on their balance like every other expense of theirs.
        DB::table('expense_claims')->where('status', 'pending')->where('paid_from', 'own_money')->whereNull('cash_close_id')
            ->whereIn('user_id', DB::table('users')->where('role', 'technician')->select('id'))
            ->update(['paid_from' => 'cash_in_hand']);
    }

    public function down(): void
    {
        Schema::table('office_day_closes', fn (Blueprint $table) => $table->dropColumn('advances'));
        Schema::table('cash_closes', fn (Blueprint $table) => $table->dropColumn('total_advances'));
        Schema::dropIfExists('cash_advances');
    }
};
