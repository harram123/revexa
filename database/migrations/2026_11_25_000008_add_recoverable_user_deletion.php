<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // Keep user IDs and all historical foreign keys intact. This is an explicit
        // archive marker, NOT an Eloquent SoftDeletes global scope.
        if (!Schema::hasColumn('users','deleted_at')) Schema::table('users',fn(Blueprint $t)=>$t->dateTime('deleted_at')->nullable());
        if (!Schema::hasIndex('users','crm_users_deleted_role_id')) Schema::table('users',fn(Blueprint $t)=>$t->index(['deleted_at','role','id'],'crm_users_deleted_role_id'));
    }
    public function down(): void {throw new RuntimeException('Forward-only: removing the archive marker could expose deleted accounts. Restore from a verified backup instead.');}
};
