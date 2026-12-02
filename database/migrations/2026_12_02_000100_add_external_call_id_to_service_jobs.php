<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The brand's own complaint number (External CRM call ID), kept apart from the company's job number
 * (crm_call_id, e.g. AJ26120251). Searchable from the job list; brand spares link to jobs by it.
 * Existing jobs that were booked under the brand's number are moved over by `php artisan app:split-external-call-ids`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->string('external_call_id', 50)->nullable()->after('crm_call_id');
            $table->index(['tenant_id', 'external_call_id']);
        });
    }

    public function down(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'external_call_id']);
            $table->dropColumn('external_call_id');
        });
    }
};
