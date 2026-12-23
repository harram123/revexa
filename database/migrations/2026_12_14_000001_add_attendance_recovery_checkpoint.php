<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        if(!Schema::hasColumn('crm_attendance_job_states','recovery_cursor'))Schema::table('crm_attendance_job_states',fn(Blueprint $t)=>$t->unsignedBigInteger('recovery_cursor')->default(0));
        if(!Schema::hasColumn('crm_attendance_job_states','recovery_failures'))Schema::table('crm_attendance_job_states',fn(Blueprint $t)=>$t->unsignedBigInteger('recovery_failures')->default(0));
    }
    public function down():void {throw new RuntimeException('Forward-only recovery checkpoint. Restore application files only.');}
};
