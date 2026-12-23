<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('crm_calls', function(Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('caller_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('callee_id')->constrained('users')->cascadeOnDelete();
            $t->string('kind',8);
            $t->string('state',12);
            $t->string('caller_device',64)->nullable();
            $t->string('callee_device',64)->nullable();
            $t->longText('offer')->nullable();
            $t->longText('answer')->nullable();
            // Explicitly supplied by CallController; DATETIME avoids implicit
            // TIMESTAMP defaults on older MySQL/MariaDB installations.
            $t->dateTime('caller_seen');
            $t->timestamp('callee_seen')->nullable();
            $t->dateTime('ring_until');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['caller_id','state']);
            $t->index(['callee_id','state']);
            $t->index(['state','ring_until']);
            $t->index(['state','caller_seen']);
            $t->index(['state','callee_seen']);
            $t->index('ended_at');
        });
    }
    public function down(): void { Schema::dropIfExists('crm_calls'); }
};
