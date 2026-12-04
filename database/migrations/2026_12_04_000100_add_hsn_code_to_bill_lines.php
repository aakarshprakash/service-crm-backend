<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Typed on the line for a part; null: the price-list item's HSN code.
        foreach (['invoice_items', 'estimate_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('hsn_code', 8)->nullable()->after('description'));
        }
    }

    public function down(): void
    {
        foreach (['invoice_items', 'estimate_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('hsn_code'));
        }
    }
};
