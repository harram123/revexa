<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Individually guarded: safe to resume after a partial DDL failure on MySQL.
        foreach ([
            'session_version' => fn (Blueprint $t) => $t->unsignedBigInteger('session_version')->default(0),
            'totp_secret' => fn (Blueprint $t) => $t->text('totp_secret')->nullable(),
            'totp_last_counter' => fn (Blueprint $t) => $t->unsignedBigInteger('totp_last_counter')->nullable(),
            'totp_recovery_hashes' => fn (Blueprint $t) => $t->text('totp_recovery_hashes')->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn('users', $column)) Schema::table('users', $add);
        }
        foreach ([
            ['users', ['status','role','id'], 'crm_users_status_role_id'],
            ['users', ['role','status','last_seen_at'], 'crm_users_presence_idx'],
            ['activity_logs', ['created_at','id'], 'crm_logs_retention_idx'],
            ['messages', ['recipient_id','read_at','deleted_at','id'], 'crm_unread_idx'],
            ['messages', ['sender_id','recipient_id','read_at','deleted_at','id'], 'crm_peer_unread_idx'],
            ['messages', ['deleted_at','id'], 'crm_deleted_retention_idx'],
            ['messages', ['attachment_path','id'], 'crm_attachment_path_idx'],
        ] as [$table,$columns,$name]) {
            if (!Schema::hasIndex($table,$name)) Schema::table($table, fn (Blueprint $t) => $t->index($columns,$name));
        }
        if (!Schema::hasTable('crm_thread_index')) Schema::create('crm_thread_index', function (Blueprint $t) {
            $t->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('peer_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('last_message_id');
            $t->primary(['owner_id','peer_id']);$t->index(['owner_id','last_message_id','peer_id'],'crm_thread_sort_idx');
        });
        if (!Schema::hasTable('crm_mail_deliveries')) Schema::create('crm_mail_deliveries', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('kind',20); $t->string('status',20)->index();
            $t->unsignedSmallInteger('attempts')->default(0); $t->timestamps();
            $t->index(['user_id','id']);
        });
    }

    public function down(): void
    {
        // Security state must not be silently discarded by a production rollback.
        throw new \RuntimeException('Forward-only security migration. Roll back code, not this migration.');
    }
};
