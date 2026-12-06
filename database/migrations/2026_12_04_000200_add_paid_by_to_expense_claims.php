<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the bill itself was paid (cash, UPI, cheque, bank transfer), when the office records a technician's expense.
 * For the record only: the expense goes on the technician's balance either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_claims', function (Blueprint $table) {
            $table->string('paid_by', 20)->nullable()->after('paid_from');
        });
    }

    public function down(): void
    {
        Schema::table('expense_claims', fn (Blueprint $table) => $table->dropColumn('paid_by'));
    }
};
