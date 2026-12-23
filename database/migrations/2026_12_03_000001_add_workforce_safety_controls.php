<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if(!Schema::hasColumn('users','attendance_resume_pending'))Schema::table('users',fn(Blueprint $t)=>$t->boolean('attendance_resume_pending')->default(false));
        if(!Schema::hasColumn('users','employee_code'))Schema::table('users',fn(Blueprint $t)=>$t->string('employee_code',40)->nullable()->unique());
        if(!Schema::hasColumn('users','joining_date'))Schema::table('users',fn(Blueprint $t)=>$t->date('joining_date')->nullable());
        if(!Schema::hasColumn('users','manager_id'))Schema::table('users',fn(Blueprint $t)=>$t->foreignId('manager_id')->nullable()->constrained('users'));
        foreach (['close_reason','needs_review','corrected_at','max_overtime_minutes','late_grace_minutes','minimum_work_minutes'] as $column) {
            if (!Schema::hasColumn('crm_attendances',$column)) Schema::table('crm_attendances',function(Blueprint $t)use($column){
                if($column==='close_reason')$t->string($column,40)->nullable();
                elseif($column==='needs_review')$t->boolean($column)->default(false);
                elseif($column==='corrected_at')$t->dateTime($column)->nullable();
                else $t->unsignedInteger($column)->nullable();
            });
        }
        if(!Schema::hasIndex('crm_attendances','crm_open_shift_cutoff'))Schema::table('crm_attendances',fn(Blueprint $t)=>$t->index(['status','shift_end','id'],'crm_open_shift_cutoff'));
        if(!Schema::hasTable('crm_workforce_settings'))Schema::create('crm_workforce_settings',function(Blueprint $t){$t->string('key',64)->primary();$t->text('value');$t->timestamps();});
        if(!Schema::hasTable('crm_workforce_holidays'))Schema::create('crm_workforce_holidays',function(Blueprint $t){$t->date('work_date')->primary();$t->string('name',150);$t->timestamps();});
        if(!Schema::hasTable('crm_workforce_month_locks'))Schema::create('crm_workforce_month_locks',function(Blueprint $t){$t->id();$t->foreignId('user_id')->constrained('users');$t->date('month_start');$t->foreignId('locked_by')->constrained('users');$t->text('reason');$t->timestamps();$t->unique(['user_id','month_start']);});
        if(!Schema::hasTable('crm_workforce_notifications'))Schema::create('crm_workforce_notifications',function(Blueprint $t){$t->id();$t->foreignId('user_id')->constrained('users');$t->string('message',255);$t->dateTime('read_at')->nullable();$t->timestamps();$t->index(['user_id','read_at','id']);});
        if(!Schema::hasTable('crm_attendance_corrections'))Schema::create('crm_attendance_corrections',function(Blueprint $t){$t->id();$t->foreignId('attendance_id')->constrained('crm_attendances');$t->foreignId('actor_id')->constrained('users');$t->text('reason');$t->longText('before');$t->longText('after');$t->timestamps();$t->index(['attendance_id','id']);});
    }
    public function down():void {throw new RuntimeException('Forward-only patch. Restore application code if necessary; preserve workforce data.');}
};
