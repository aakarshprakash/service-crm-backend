<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parts the office orders for a job (usually one waiting as "part pending"): what was ordered,
 * from whom, when it is expected and how many have arrived. A tracker only: it never moves
 * Inventory stock, and releasing the job stays a separate "Part received" action.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_id')->constrained('service_jobs')->cascadeOnDelete();
            $table->string('part_name', 150);
            $table->decimal('quantity_needed', 10, 2)->nullable();
            $table->decimal('quantity_ordered', 10, 2)->nullable();
            $table->decimal('quantity_received', 10, 2)->nullable();
            $table->date('ordered_on')->nullable();
            $table->date('expected_on')->nullable();
            $table->string('supplier', 150)->nullable();
            $table->string('reference', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'job_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_parts');
    }
};
