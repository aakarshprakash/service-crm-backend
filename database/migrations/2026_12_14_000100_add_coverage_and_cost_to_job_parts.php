<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order part: whether the part is covered by warranty (warranty / non_warranty, blank = not said) and what the
 * order cost, in minor units (paise). The new statuses (reordered, returned, cancelled) fit the existing column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_parts', function (Blueprint $table) {
            $table->string('coverage', 20)->nullable()->after('status');
            $table->unsignedBigInteger('cost')->nullable()->after('quantity_received');
        });
    }

    public function down(): void
    {
        Schema::table('job_parts', fn (Blueprint $table) => $table->dropColumn(['coverage', 'cost']));
    }
};
