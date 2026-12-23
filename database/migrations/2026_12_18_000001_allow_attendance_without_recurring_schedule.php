<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('crm_attendances', function (Blueprint $table) {
            $table->foreignId('schedule_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('crm_attendances')->whereNull('schedule_id')->exists()) {
            throw new RuntimeException('Keep the nullable schedule column while one-time attendance entries exist.');
        }

        Schema::table('crm_attendances', function (Blueprint $table) {
            $table->foreignId('schedule_id')->nullable(false)->change();
        });
    }
};
