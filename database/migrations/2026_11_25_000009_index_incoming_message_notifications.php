<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasIndex('messages', 'crm_notification_recipient_id')) {
            Schema::table('messages', fn (Blueprint $table) => $table->index(['recipient_id', 'id'], 'crm_notification_recipient_id'));
        }
    }
    public function down(): void
    {
        if (Schema::hasIndex('messages', 'crm_notification_recipient_id')) {
            Schema::table('messages', fn (Blueprint $table) => $table->dropIndex('crm_notification_recipient_id'));
        }
    }
};
