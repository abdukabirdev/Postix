<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot tries again with growing gaps (the owner, 12-16: three
 * tries a minute apart all fell into one short loss of Telegram):
 *
 *   notify_tried_at  - the last try of a deletion's notice
 *   media_tried_at   - the last try to download a message's file
 *
 * The files given up on only because Telegram was out of reach are tried
 * again from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_security_bot_updates', function (Blueprint $table): void {
            $table->timestamp('notify_tried_at')->nullable()->after('notify_tries')->comment('Последняя попытка отправить владельцу уведомление об удалении');
            $table->timestamp('media_tried_at')->nullable()->after('media_tries')->comment('Последняя попытка скачать файл сообщения');
        });

        DB::table('telegram_security_bot_updates')
            ->whereNull('media_path')
            ->where(fn ($q) => $q->where('media_error', 'like', 'cURL error%')->orWhere('media_error', 'like', 'NETWORK%'))
            ->update(['media_error' => null, 'media_tries' => 1, 'media_tried_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('telegram_security_bot_updates', function (Blueprint $table): void {
            $table->dropColumn(['notify_tried_at', 'media_tried_at']);
        });
    }
};
