<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        foreach(['caller_connected_at','callee_connected_at','connected_at'] as $column){
            if(!Schema::hasColumn('crm_calls',$column))Schema::table('crm_calls',fn(Blueprint $t)=>$t->dateTime($column)->nullable());
        }
        foreach(['negotiation','restart_count'] as $column)if(!Schema::hasColumn('crm_calls',$column))Schema::table('crm_calls',fn(Blueprint $t)=>$t->unsignedTinyInteger($column)->default(0));
        if(!Schema::hasColumn('crm_calls','connection_tracking'))Schema::table('crm_calls',fn(Blueprint $t)=>$t->boolean('connection_tracking')->default(false));
        foreach([
            ['messages',['created_at','id'],'crm_dashboard_messages_date'],
            ['messages',['sender_id','created_at'],'crm_dashboard_sent_date'],
            ['messages',['recipient_id','created_at'],'crm_dashboard_received_date'],
            ['messages',['sender_id','recipient_id','deleted_at','id'],'crm_media_pair_cursor'],
            ['crm_mail_deliveries',['kind','created_at'],'crm_dashboard_mail_date'],
            ['users',['role','department','id'],'crm_department_scope_idx'],
            ['activity_logs',['action','created_at','id'],'crm_dashboard_activity_idx'],
        ] as [$table,$columns,$name]){
            if(!Schema::hasIndex($table,$name))Schema::table($table,fn(Blueprint $t)=>$t->index($columns,$name));
        }
    }
    public function down():void {throw new RuntimeException('Forward-only upgrade. Roll back code after backup; do not remove recorded call metadata.');}
};
