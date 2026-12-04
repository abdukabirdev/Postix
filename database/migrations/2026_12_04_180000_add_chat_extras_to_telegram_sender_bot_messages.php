<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The page "Переписка" made a real chat (the owner, 12-04: "make it better,
 * look at the chats of P1"):
 *
 *   media         - what Telegram said of the file: name, mime, size,
 *                   duration, width, height, emoji (a sticker's);
 *   reply_to      - the message (chat_message_id in the person's chat)
 *                   this one answers;
 *   admin_user_id - who of the panel wrote it (out, via panel);
 *   edited_at     - the admin changed its text;
 *   deleted_at    - the admin deleted it in Telegram too.
 */
return new class extends Migration
{
    private const TABLE = 'telegram_sender_bot_messages';

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABLE, 'media')) {
                $table->json('media')->nullable()->after('file_id');
            }

            if (! Schema::hasColumn(self::TABLE, 'reply_to')) {
                $table->unsignedBigInteger('reply_to')->nullable()->after('chat_message_id');
            }

            if (! Schema::hasColumn(self::TABLE, 'admin_user_id')) {
                $table->unsignedBigInteger('admin_user_id')->nullable()->after('via');
            }

            if (! Schema::hasColumn(self::TABLE, 'edited_at')) {
                $table->timestamp('edited_at')->nullable()->after('read_at');
            }

            if (! Schema::hasColumn(self::TABLE, 'deleted_at')) {
                $table->timestamp('deleted_at')->nullable()->after('edited_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(['media', 'reply_to', 'admin_user_id', 'edited_at', 'deleted_at']);
        });
    }
};
