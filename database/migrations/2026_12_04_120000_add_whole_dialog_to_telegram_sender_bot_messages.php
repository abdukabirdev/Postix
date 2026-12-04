<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The whole dialog of a person with the sender bot (the owner, 12-04: "the
 * conversation is not clear at all, I want to see all their messages"):
 * not only what was written to the admin, but every message and button
 * press of the person and every answer of the bot.
 *
 *   to_admin - in: written to the admin (brought to them, counts as
 *              unread); the rest of what people write is only kept;
 *   buttons  - out: the button labels under the bot's message, rows of
 *              strings - to see what the person could press;
 *   via      - out: also "auto", the bot's own answer.
 *
 * What was kept before is all to the admin.
 */
return new class extends Migration
{
    /* MySQL allows 64 characters in a name: the default one is longer. */
    private const INDEX = 'tsb_messages_user_chat_message_index';

    public function up(): void
    {
        /* Safe to run again: on prod the first try added the columns and failed on the index name. */
        Schema::table('telegram_sender_bot_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('telegram_sender_bot_messages', 'to_admin')) {
                $table->boolean('to_admin')->default(false)->after('kind');
            }

            if (! Schema::hasColumn('telegram_sender_bot_messages', 'buttons')) {
                $table->json('buttons')->nullable()->after('file_id');
            }
        });

        if (! Schema::hasIndex('telegram_sender_bot_messages', self::INDEX)) {
            Schema::table('telegram_sender_bot_messages', function (Blueprint $table) {
                $table->index(['sender_bot_user_id', 'chat_message_id'], self::INDEX);
            });
        }

        /* What was kept before is all to the admin: brought to them (a copy in their chat), or
           older than today. The new code may have run between the two tries - its rows are right. */
        DB::table('telegram_sender_bot_messages')
            ->where('direction', 'in')
            ->where(fn ($q) => $q->whereNotNull('admin_message_id')->orWhereNotNull('admin_header_id')->orWhere('created_at', '<', '2026-12-04 00:00:00'))
            ->update(['to_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('telegram_sender_bot_messages', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->dropColumn(['to_admin', 'buttons']);
        });
    }
};
