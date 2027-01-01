<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punch corrections asked for by staff, and the office's yes/no on overtime found in the punches.
 * Also a switch for staff whose attendance isn't tracked (paid unless on leave).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('kind', 12); // correction | overtime
            $table->string('in_time', 5)->nullable(); // correction: the right times, company time
            $table->string('out_time', 5)->nullable();
            $table->unsignedSmallInteger('minutes')->nullable(); // overtime: minutes approved
            $table->string('reason', 500)->nullable();
            $table->string('status', 10)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'kind', 'status']);
            $table->index(['user_id', 'date']);
        });
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->boolean('track_attendance')->default(true)->after('shift_id');
        });
    }

    public function down(): void
    {
        Schema::table('employee_profiles', fn (Blueprint $table) => $table->dropColumn('track_attendance'));
        Schema::dropIfExists('attendance_requests');
    }
};
