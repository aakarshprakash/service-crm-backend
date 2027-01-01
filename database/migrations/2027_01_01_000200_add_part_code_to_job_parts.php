<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The brand's or supplier's code for an ordered part, so a job can be found by it from the job search. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_parts', function (Blueprint $table) {
            $table->string('part_code', 60)->nullable()->after('part_name');
            $table->index(['tenant_id', 'part_code']);
        });
    }

    public function down(): void
    {
        Schema::table('job_parts', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'part_code']);
            $table->dropColumn('part_code');
        });
    }
};
