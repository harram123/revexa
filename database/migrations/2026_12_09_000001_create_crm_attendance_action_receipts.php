<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('crm_attendance_action_receipts',function(Blueprint $table){
            $table->foreignId('user_id')->constrained('users');
            $table->uuid('request_id');
            $table->string('fingerprint',64);
            $table->timestamp('created_at');
            $table->primary(['user_id','request_id'],'crm_att_action_receipt_pk');
            $table->index('created_at','crm_att_action_receipt_date');
        });
    }
    public function down():void {throw new RuntimeException('Forward-only receipt migration: preserve replay protection. Roll back application files only.');}
};
