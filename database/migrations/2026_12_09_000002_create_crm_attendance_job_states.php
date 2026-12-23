<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('crm_attendance_job_states',function(Blueprint $table){
            $table->string('job',32)->primary();
            $table->string('run_id',32);
            $table->string('clock_basis',32);
            $table->string('status',24);
            $table->unsignedBigInteger('started_epoch')->nullable();
            $table->unsignedBigInteger('finished_epoch')->nullable();
            $table->unsignedBigInteger('last_success_epoch')->nullable();
            $table->unsignedBigInteger('processed')->default(0);
            $table->unsignedBigInteger('failed')->default(0);
            $table->unsignedBigInteger('changed')->default(0);
        });
    }
    public function down():void {throw new RuntimeException('Forward-only operational health migration. Roll back application files only.');}
};
