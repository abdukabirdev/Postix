<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The server could not connect to Telegram (prod 12-11: "cURL error 7 ...
 * Connection refused" for minutes): the copy into that group, or the
 * deletion of a request's copies, is put off a minute, up to 3 times (the
 * owner, 12-11).
 *
 * Sends: retry_at - when the copy is tried again; tries - how many times it
 * was put off.
 * Posts: delete_tries - how many times the deletion of its copies was put off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_sends', function (Blueprint $table) {
            $table->timestamp('retry_at')->nullable()->index();
            $table->unsignedTinyInteger('tries')->default(0);
        });

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->unsignedTinyInteger('delete_tries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('telegram_sender_bot_sends', function (Blueprint $table) {
            $table->dropIndex(['retry_at']);
            $table->dropColumn(['retry_at', 'tries']);
        });

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->dropColumn('delete_tries');
        });
    }
};
