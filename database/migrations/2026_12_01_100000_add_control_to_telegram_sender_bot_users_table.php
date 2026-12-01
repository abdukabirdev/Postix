<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The sender bot goes out to some fifty people: the admin keeps each of them
 * in hand from the panel.
 *
 * note - the admin's own word on the person (company, phone, who vouched).
 * limit_active / limit_per_day - this person's own limits instead of the
 *   common ones (null: the common ones).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_users', function (Blueprint $table) {
            $table->string('note', 255)->nullable()->after('language');
            $table->unsignedSmallInteger('limit_active')->nullable()->after('note');
            $table->unsignedSmallInteger('limit_per_day')->nullable()->after('limit_active');
        });

        /* The panel's lists count by day and by person. */
        Schema::table('telegram_sender_bot_sends', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->index(['sender_bot_user_id', 'created_at']);
        });

        Schema::table('telegram_sender_bot_leads', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_sender_bot_leads', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->dropIndex(['sender_bot_user_id', 'created_at']);
        });

        Schema::table('telegram_sender_bot_sends', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('telegram_sender_bot_users', function (Blueprint $table) {
            $table->dropColumn(['note', 'limit_active', 'limit_per_day']);
        });
    }
};
