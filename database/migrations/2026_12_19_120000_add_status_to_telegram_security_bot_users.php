<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot (Zanjeer Security), 12-19 (the owner: "спокойно должен
 * кидать их между Баном, разрешено использовать, запрещено использовать и
 * ждёт оплату"): a status the panel sets for a person, over whatever the
 * bot decided by itself (one of ours, let in by the admin's request...).
 * It holds for every profile of that person, the ones added later too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_security_bot_users', function (Blueprint $table): void {
            $table->string('status', 16)->nullable()->after('asked_at')
                ->comment('Статус из панели: banned - бан (бот молчит), allowed - разрешено бесплатно, denied - запрещено, pay - ждёт оплату (работает, пока оплачено); пусто - как решил бот');
            $table->unsignedBigInteger('status_by')->nullable()->after('status')
                ->comment('Кто выставил статус в панели (users.id); пусто - админ кнопкой в Telegram');
            $table->timestamp('status_at')->nullable()->after('status_by')
                ->comment('Когда выставлен статус');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_security_bot_users', function (Blueprint $table): void {
            $table->dropColumn(['status', 'status_by', 'status_at']);
        });
    }
};
