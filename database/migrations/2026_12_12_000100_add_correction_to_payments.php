<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts can correct a receipt (method, amount, who collected it, its date) instead of deleting it and entering it
 * again. The latest correction is kept on the payment so the screens can show it; every change is in the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('corrected_at')->nullable()->after('remarks');
            $table->foreignId('corrected_by')->nullable()->after('corrected_at')->constrained('users')->nullOnDelete();
            $table->string('correction_note', 500)->nullable()->after('corrected_by');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['corrected_by']);
            $table->dropColumn(['corrected_at', 'corrected_by', 'correction_note']);
        });
    }
};
