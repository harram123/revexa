<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('attachment_mime', 120)->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->index(['recipient_id', 'sender_id', 'read_at', 'id'], 'chat_read_batch_idx');
            $table->index(['recipient_id', 'delivered_at', 'id'], 'chat_delivery_batch_idx');
        });
        Schema::create('message_reactions', function (Blueprint $table) {
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('emoji', 32);
            $table->primary(['message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reactions');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('chat_read_batch_idx');
            $table->dropIndex('chat_delivery_batch_idx');
            $table->dropColumn(['attachment_mime', 'attachment_size', 'edited_at', 'deleted_at']);
        });
    }
};
