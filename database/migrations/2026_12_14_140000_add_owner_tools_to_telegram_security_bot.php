<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot (Zanjeer Security), 12-14:
 *
 * connections: who may use it (an operator from OperationUser, the
 * admin, or one the admin let in), the owner's own settings from /settings,
 * when the bot was taken off;
 *
 * updates: who took a message away (owner / other / mixed), the mass
 * deletion it belongs to, the file kept on our disk for 30 days, the
 * warning given, the "no answer for an hour" reminder;
 *
 * bursts: a mass deletion, gathered into one file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_security_bot_connections', function (Blueprint $table): void {
            $table->string('access', 16)->nullable()->index();
            $table->timestamp('access_at')->nullable();
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('request_notified_at')->nullable();
            $table->string('request_error', 255)->nullable();
            $table->json('settings')->nullable();
            $table->timestamp('disconnected_at')->nullable();
        });

        /* The profiles connected before: they worked, they stay let in. */
        DB::table('telegram_security_bot_connections')->update(['access' => 'allowed', 'access_at' => now()]);

        Schema::table('telegram_security_bot_updates', function (Blueprint $table): void {
            $table->string('deleted_by', 8)->nullable();
            $table->unsignedBigInteger('burst_id')->nullable()->index();
            $table->string('file_uid', 64)->nullable()->index();
            $table->string('media_path', 255)->nullable();
            $table->unsignedBigInteger('media_size')->nullable();
            $table->timestamp('media_saved_at')->nullable();
            $table->string('media_error', 255)->nullable();
            $table->unsignedTinyInteger('media_tries')->default(0);
            $table->string('warned', 32)->nullable();
            $table->timestamp('reminded_at')->nullable();
        });

        Schema::create('telegram_security_bot_bursts', function (Blueprint $table): void {
            $table->id();
            $table->string('connection_id', 128)->index();
            $table->bigInteger('chat_id');
            $table->string('chat_name', 255)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_at')->nullable()->index();
            $table->unsignedInteger('messages')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_security_bot_bursts');

        Schema::table('telegram_security_bot_updates', function (Blueprint $table): void {
            $table->dropIndex(['burst_id']);
            $table->dropIndex(['file_uid']);
            $table->dropColumn(['deleted_by', 'burst_id', 'file_uid', 'media_path', 'media_size', 'media_saved_at', 'media_error', 'media_tries', 'warned', 'reminded_at']);
        });

        Schema::table('telegram_security_bot_connections', function (Blueprint $table): void {
            $table->dropIndex(['access']);
            $table->dropColumn(['access', 'access_at', 'operation_user_id', 'requested_at', 'request_notified_at', 'request_error', 'settings', 'disconnected_at']);
        });
    }
};
