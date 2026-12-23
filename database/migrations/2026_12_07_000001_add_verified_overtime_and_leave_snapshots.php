<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        foreach(['proposed_overtime_minutes','overtime_verified_by','overtime_verified_at','overtime_verification_reason','overtime_verification_token'] as $column){
            if(!Schema::hasColumn('crm_attendances',$column))Schema::table('crm_attendances',function(Blueprint $t)use($column){
                match($column){'proposed_overtime_minutes'=>$t->unsignedInteger($column)->nullable(),'overtime_verified_by'=>$t->unsignedBigInteger($column)->nullable(),'overtime_verified_at'=>$t->dateTime($column)->nullable(),'overtime_verification_reason'=>$t->text($column)->nullable(),default=>$t->string($column,36)->nullable()};
            });
        }
        if(!Schema::hasColumn('crm_leave_requests','approved_work_dates'))Schema::table('crm_leave_requests',fn(Blueprint $t)=>$t->text('approved_work_dates')->nullable());
    }
    public function down():void {throw new RuntimeException('Forward-only patch: preserve verification and leave evidence. Restore code only.');}
};
