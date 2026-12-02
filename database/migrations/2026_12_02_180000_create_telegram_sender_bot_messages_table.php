<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The sender bot's conversation with each person (the owner, 12-02: people
 * write to the bot - competitors too - and the admin should see it and
 * answer).
 *
 *   direction        - in: the person wrote to the bot; out: the admin answered;
 *   kind             - text, photo, voice...; text - its text or caption;
 *   file_id          - the media, to show that there was some;
 *   chat_message_id  - the message in the person's chat with the bot;
 *   admin_message_id - its copy in the admin's chat (in) - the admin's
 *                      "Reply" to that copy goes back to the person;
 *   via              - out: bot (answered in the bot) or panel;
 *   error            - out: why Telegram did not deliver it;
 *   read_at          - in: the admin saw it (the panel's unread count).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_sender_bot_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_bot_user_id')
                ->constrained('telegram_sender_bot_users')
                ->cascadeOnDelete();
            $table->string('direction', 3);
            $table->string('kind', 16)->default('text');
            $table->text('text')->nullable();
            $table->string('file_id', 255)->nullable();
            $table->bigInteger('chat_message_id')->nullable();
            $table->bigInteger('admin_message_id')->nullable()->index();
            $table->bigInteger('admin_header_id')->nullable()->index();
            $table->string('via', 8)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['sender_bot_user_id', 'id']);
            $table->index(['direction', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_sender_bot_messages');
    }
};
