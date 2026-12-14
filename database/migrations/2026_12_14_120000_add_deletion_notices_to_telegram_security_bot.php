<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot tells the profile's owner what a deleted message said
 * (the owner, 12-14: "if a message is deleted, send the user what it was").
 *
 * telegram_security_bot_updates:
 *   deleted_at    - a message row: the message was deleted in the chat;
 *   notice        - a deletion row: what became of the notice
 *                   (sent / off / own / failed), null while it waits;
 *   notified_at   - when the notice was settled;
 *   notify_error  - Telegram's last word when it did not go;
 *   notify_tries  - how many times it was tried (the retry stops at 3).
 *
 * telegram_security_bot_connections:
 *   language       - the owner's Telegram language (ru / uz), the notices' language;
 *   welcomed_at    - the bot could write to the owner (the greeting or /start);
 *   welcome_error  - why it could not (the owner has to press Start in the bot).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_security_bot_updates', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable();
            $table->string('notice', 16)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->string('notify_error', 255)->nullable();
            $table->unsignedTinyInteger('notify_tries')->default(0);

            $table->index(['connection_id', 'chat_id', 'message_id'], 'tsbu_connection_chat_message');
            $table->index(['type', 'notice'], 'tsbu_type_notice');
        });

        Schema::table('telegram_security_bot_connections', function (Blueprint $table) {
            $table->string('language', 8)->nullable();
            $table->timestamp('welcomed_at')->nullable();
            $table->string('welcome_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_security_bot_updates', function (Blueprint $table) {
            $table->dropIndex('tsbu_connection_chat_message');
            $table->dropIndex('tsbu_type_notice');
            $table->dropColumn(['deleted_at', 'notice', 'notified_at', 'notify_error', 'notify_tries']);
        });

        Schema::table('telegram_security_bot_connections', function (Blueprint $table) {
            $table->dropColumn(['language', 'welcomed_at', 'welcome_error']);
        });
    }
};
