<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A part's status is now chosen in the Order part dialog (and can be changed later) instead of worked out from the quantities. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_parts', function (Blueprint $table) {
            $table->string('status', 20)->default('to_order')->after('part_name');
        });

        // Existing rows keep the status they showed until now.
        DB::table('job_parts')->update(['status' => DB::raw("CASE
            WHEN quantity_received > 0 THEN (CASE WHEN quantity_needed > 0 AND quantity_received < quantity_needed THEN 'partly_received' ELSE 'received' END)
            WHEN quantity_ordered > 0 OR ordered_on IS NOT NULL THEN 'ordered'
            ELSE 'to_order' END")]);
    }

    public function down(): void
    {
        Schema::table('job_parts', fn (Blueprint $table) => $table->dropColumn('status'));
    }
};
