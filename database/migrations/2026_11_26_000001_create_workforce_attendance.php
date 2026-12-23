<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('crm_shift_schedules')) Schema::create('crm_shift_schedules', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained('users');
            $t->date('effective_date'); $t->string('timezone',64); $t->json('days');
            $t->date('reconciled_through')->nullable(); $t->foreignId('assigned_by')->constrained('users');
            $t->timestamps(); $t->unique(['user_id','effective_date']);
        });
        if (!Schema::hasTable('crm_leave_requests')) Schema::create('crm_leave_requests', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained('users');
            $t->date('start_date'); $t->date('end_date'); $t->string('type',30); $t->text('reason');
            $t->string('status',20)->default('pending'); $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->dateTime('reviewed_at')->nullable(); $t->text('review_note')->nullable();
            $t->timestamps(); $t->index(['user_id','status','start_date','end_date'],'crm_leave_employee_dates');
            $t->index(['status','id']);
        });
        if (!Schema::hasTable('crm_attendances')) Schema::create('crm_attendances', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained('users'); $t->foreignId('schedule_id')->constrained('crm_shift_schedules');
            $t->date('work_date'); $t->string('timezone',64); $t->dateTime('shift_start'); $t->dateTime('shift_end');
            $t->unsignedInteger('scheduled_minutes'); $t->unsignedInteger('break_allowance_minutes');
            $t->dateTime('clock_in')->nullable(); $t->dateTime('clock_out')->nullable();
            $t->string('status',24); $t->unsignedInteger('actual_break_minutes')->default(0); $t->unsignedInteger('deducted_break_minutes')->default(0);
            $t->unsignedInteger('regular_minutes')->default(0); $t->unsignedInteger('late_minutes')->default(0);
            $t->unsignedInteger('overtime_minutes')->default(0); $t->unsignedInteger('approved_overtime_minutes')->default(0);
            $t->string('overtime_status',20)->default('none'); $t->foreignId('overtime_reviewed_by')->nullable()->constrained('users');
            $t->dateTime('overtime_reviewed_at')->nullable(); $t->text('overtime_note')->nullable();
            $t->foreignId('leave_request_id')->nullable()->constrained('crm_leave_requests');
            $t->timestamps(); $t->unique(['user_id','work_date']); $t->index(['work_date','id']);
            $t->index(['user_id','status']); $t->index(['overtime_status','id']);
        });
        if (!Schema::hasTable('crm_attendance_breaks')) Schema::create('crm_attendance_breaks', function (Blueprint $t) {
            $t->id(); $t->foreignId('attendance_id')->constrained('crm_attendances');
            $t->dateTime('started_at'); $t->dateTime('ended_at')->nullable(); $t->index(['attendance_id','ended_at']);
        });
    }
    public function down(): void { throw new RuntimeException('Forward-only attendance migration: preserve recorded shifts, attendance and leave. Roll back application code only.'); }
};
