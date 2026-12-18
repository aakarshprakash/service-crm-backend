<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The bill a visit is on, now that a job can have several. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_visits', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->after('job_id')->constrained()->nullOnDelete();
        });
        // Until now a job had one bill at most, and every closed visit counted as billed on it.
        DB::statement("update job_visits set invoice_id = (select min(invoices.id) from invoices where invoices.job_id = job_visits.job_id) where status <> 'in_progress'");
    }

    public function down(): void
    {
        Schema::table('job_visits', fn (Blueprint $table) => $table->dropConstrainedForeignId('invoice_id'));
    }
};
