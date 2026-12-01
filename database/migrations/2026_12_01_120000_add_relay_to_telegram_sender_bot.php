<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The sender bot also posts the cargo requests of a channel (EGS GROUP):
 * the listener reads the channel, and every new request goes to the groups
 * as a post of its own, with the manager named in it as the author.
 *
 * Posts: such a post has no person of the bot (sender_bot_user_id null);
 *   relay_ref - the request's code (EGS22142), a repeat of it is not posted twice;
 *   author_name / author_phone - the manager from the request;
 *   author_url - their Telegram link (t.me/username), null when none was found.
 *
 * telegram_sender_bot_relay_authors - the managers by phone: the link found
 *   (in our people, the resolved phones, or by the phone in Telegram), or why
 *   none, and when the admin was told.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->unsignedBigInteger('sender_bot_user_id')->nullable()->change();
            $table->string('relay_ref', 64)->nullable()->after('repeat_of_id')->index();
            $table->string('author_name', 255)->nullable()->after('relay_ref');
            $table->string('author_phone', 32)->nullable()->after('author_name');
            $table->string('author_url', 255)->nullable()->after('author_phone');
        });

        Schema::create('telegram_sender_bot_relay_authors', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 32)->unique();
            $table->string('name', 255)->nullable();
            $table->unsignedBigInteger('telegram_user_id')->nullable();
            $table->string('username', 64)->nullable();
            /* found | no_username | not_on_telegram | error */
            $table->string('status', 16);
            /* crm | resolved | telegram */
            $table->string('source', 16)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->unsignedInteger('posts')->default(0);
            $table->timestamp('last_post_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_sender_bot_relay_authors');

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->dropIndex(['relay_ref']);
            $table->dropColumn(['relay_ref', 'author_name', 'author_phone', 'author_url']);
        });
    }
};
