<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The office can make more than one invoice for a job. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // First, as the foreign key needs an index on job_id at all times.
            $table->index('job_id');
            $table->dropUnique(['job_id']);
        });
    }

    /** Fails if a job already has several invoices: those have to be dealt with by hand first. */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unique('job_id');
            $table->dropIndex(['job_id']);
        });
    }
};
