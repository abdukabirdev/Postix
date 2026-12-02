<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The sender bot knows our people (operation_users) and the managers whose
 * cargo requests it takes from the channel.
 *
 * Users:
 *   operation_user_id - the person of our base this is (by Telegram id or
 *     @username): let in at Start without asking the admin;
 *   cargo_off - "do not post my cargo requests": a new one of theirs from
 *     the channel waits paused until they start it.
 *
 * Posts (cargo requests from the channel): whose request it is, so its
 * manager sees it in the bot and may stop it -
 *   author_operation_user_id - our person by the name in the request;
 *   author_telegram_id - the manager's Telegram id, when it was found.
 *
 * The cargo requests now go 5 times an hour apart (the owner, 12-02): a
 * saved "once" is changed to that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_users', function (Blueprint $table) {
            $table->unsignedBigInteger('operation_user_id')->nullable()->after('telegram_user_id')->index();
            $table->boolean('cargo_off')->default(false)->after('limit_per_day');
        });

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->unsignedBigInteger('author_operation_user_id')->nullable()->after('author_url')->index();
            $table->unsignedBigInteger('author_telegram_id')->nullable()->after('author_operation_user_id')->index();
        });

        if (! Schema::hasTable('telegram_settings')) {
            return;
        }

        $row = DB::table('telegram_settings')->where('key', 'sender_bot.relay')->first();

        if ($row === null) {
            return;
        }

        $value = json_decode((string) $row->value, true);
        $value = is_array($value) ? $value : [];

        DB::table('telegram_settings')->where('key', 'sender_bot.relay')->update([
            'value' => json_encode([...$value, 'times' => 5, 'interval' => 60], JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->dropIndex(['author_operation_user_id']);
            $table->dropIndex(['author_telegram_id']);
            $table->dropColumn(['author_operation_user_id', 'author_telegram_id']);
        });

        Schema::table('telegram_sender_bot_users', function (Blueprint $table) {
            $table->dropIndex(['operation_user_id']);
            $table->dropColumn(['operation_user_id', 'cargo_off']);
        });
    }
};
