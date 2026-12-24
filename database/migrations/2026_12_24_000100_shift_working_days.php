<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Working days belong to the shift. A person's own weekly offs become an exception: null = same as their shift.
 * Everyone on the old default (Sunday off) now follows their shift, which starts with Sunday off too, so no
 * day changes; people given other days keep them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->json('weekly_offs')->nullable()->after('grace_minutes'); // ISO weekdays, 7 = Sunday; null = Sunday
        });
        foreach (DB::table('employee_profiles')->whereNotNull('weekly_offs')->get(['id', 'weekly_offs']) as $p) {
            if (array_map('intval', (array) json_decode($p->weekly_offs, true)) === [7]) {
                DB::table('employee_profiles')->where('id', $p->id)->update(['weekly_offs' => null]);
            }
        }
    }

    public function down(): void
    {
        DB::table('employee_profiles')->whereNull('weekly_offs')->update(['weekly_offs' => json_encode([7])]);
        Schema::table('shifts', fn (Blueprint $table) => $table->dropColumn('weekly_offs'));
    }
};
