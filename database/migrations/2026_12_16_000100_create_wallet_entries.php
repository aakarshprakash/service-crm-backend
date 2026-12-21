<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The office wallet: money the office gives a technician only to spend on job expenses, kept apart from the cash
 * they collect and hand over. wallet_entries holds what was put in and given back; what was spent from it is the
 * wallet_amount of their expense claims, so the balance is always worked out, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('technician_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 10); // topup: the office puts money in. return: the technician gives some back.
            $table->date('entry_date');
            $table->bigInteger('amount');
            // cash: the office drawer. upi / bank_transfer / cheque: the bank.
            $table->string('method', 20);
            $table->string('reference_no', 100)->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'technician_id', 'entry_date']);
            $table->index(['tenant_id', 'entry_date']);
        });

        Schema::table('expense_claims', function (Blueprint $table) {
            // The part paid from the wallet; only the rest comes off what they hand over.
            $table->bigInteger('wallet_amount')->default(0)->after('amount');
            // The day that part was taken from the wallet.
            $table->date('wallet_on')->nullable()->after('wallet_amount');
        });
    }

    public function down(): void
    {
        Schema::table('expense_claims', fn (Blueprint $table) => $table->dropColumn(['wallet_amount', 'wallet_on']));
        Schema::dropIfExists('wallet_entries');
    }
};
