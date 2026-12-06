<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An expense the office enters for a technician is money given to them: it goes on their running balance, and a
 * cash close takes it in (cash_close_id), like a payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->boolean('on_balance')->default(true)->after('user_id');
            $table->foreignId('cash_close_id')->nullable()->after('on_balance')->constrained('cash_closes')->nullOnDelete();
            $table->index(['tenant_id', 'user_id', 'cash_close_id']);
        });

        // Entered before this rule, when they didn't change a hand-over: nobody is asked for them now.
        DB::table('expenses')->where('created_at', '<', now()->startOfDay())->update(['on_balance' => false]);
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['cash_close_id']);
            $table->dropIndex(['tenant_id', 'user_id', 'cash_close_id']);
            $table->dropColumn(['on_balance', 'cash_close_id']);
        });
    }
};
