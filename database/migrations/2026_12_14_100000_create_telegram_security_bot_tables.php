<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot (Zanjeer Security): a bot added to a Telegram profile
 * (Telegram Business -> Chatbots) gets every message of that profile's
 * private chats. Its updates come by the webhook through izicrm.uz.
 *
 * telegram_security_bot_connections - the profiles the bot is added to
 * (Telegram's business_connection):
 *   connection_id - Telegram's business_connection_id;
 *   user_id       - the profile's owner, user_chat_id - their chat with the bot;
 *   rights        - what the owner let the bot do (rights, or can_reply of the older API);
 *   is_enabled    - false once the bot is taken off the profile or paused there.
 *
 * telegram_security_bot_updates - every update as it came, one row each:
 *   type          - business_message, edited_business_message, business_connection, message...;
 *   outgoing      - the profile's owner wrote it (else the other side), null when not a message;
 *   kind / text   - text, photo, voice...; its text or caption, for the panel;
 *   payload       - the whole update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_security_bot_connections', function (Blueprint $table) {
            $table->id();
            $table->string('connection_id', 128)->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->bigInteger('user_chat_id')->nullable();
            $table->string('name', 255)->nullable();
            $table->string('username', 64)->nullable();
            $table->json('rights')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_update_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_security_bot_updates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('update_id')->unique();
            $table->string('type', 40)->index();
            $table->string('connection_id', 128)->nullable()->index();
            $table->bigInteger('chat_id')->nullable();
            $table->string('chat_name', 255)->nullable();
            $table->bigInteger('from_id')->nullable();
            $table->string('from_name', 255)->nullable();
            $table->boolean('outgoing')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->string('kind', 16)->nullable();
            $table->text('text')->nullable();
            $table->json('payload');
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_security_bot_updates');
        Schema::dropIfExists('telegram_security_bot_connections');
    }
};
