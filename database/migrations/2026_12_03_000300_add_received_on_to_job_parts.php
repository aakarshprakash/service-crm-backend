<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The day a job's part arrived, asked for when it is marked arrived. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_parts', function (Blueprint $table) {
            $table->date('received_on')->nullable()->after('expected_on');
        });
    }

    public function down(): void
    {
        Schema::table('job_parts', fn (Blueprint $table) => $table->dropColumn('received_on'));
    }
};
