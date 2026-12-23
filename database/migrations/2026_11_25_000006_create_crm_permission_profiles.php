<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('crm_permission_profiles',function(Blueprint $table){
            $table->string('scope',64)->primary();
            $table->text('settings');
            $table->unsignedBigInteger('revision')->default(1);
            $table->dateTime('updated_at')->nullable();
        });
    }
    public function down(): void { Schema::dropIfExists('crm_permission_profiles'); }
};
