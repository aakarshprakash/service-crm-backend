<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bill heads (Settings): named charges with a usual amount, e.g. Service charge 800, picked when billing a visit.
 * visit_charges: the lines of a visit's bill that don't come from stock: bill heads, charges typed in, and spare
 * parts typed in by name. Parts from stock stay in job_inventory_usage.
 * invoices.is_prebill: made by the office before the visit. The visit takes the bill over when it closes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedBigInteger('amount')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('visit_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_id')->constrained('service_jobs')->cascadeOnDelete();
            $table->foreignId('job_visit_id')->constrained('job_visits')->cascadeOnDelete();
            $table->string('type', 10); // service | part
            $table->foreignId('bill_head_id')->nullable()->constrained('bill_heads')->nullOnDelete();
            // The stock item a part from a pre-made invoice names, when there was none in stock to take.
            $table->foreignId('item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            // The part ordered for the job it was filled in from.
            $table->foreignId('job_part_id')->nullable()->constrained('job_parts')->nullOnDelete();
            $table->string('description', 200);
            $table->decimal('quantity', 12, 3)->default(1);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('total_price')->default(0);
            $table->boolean('under_warranty')->default(false);
            $table->timestamps();
            $table->index(['job_visit_id', 'type']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('is_prebill')->default(false)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('is_prebill'));
        Schema::dropIfExists('visit_charges');
        Schema::dropIfExists('bill_heads');
    }
};
