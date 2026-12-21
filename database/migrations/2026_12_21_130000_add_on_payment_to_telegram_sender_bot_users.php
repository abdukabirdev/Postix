<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21: "я не могу старых пользователей перевести в режим
 * оплаты и отправить уведомление об оплате". A person put on the payment
 * by hand in the panel stays on it: one of ours is not let in for free by
 * the bot again, and the end of their month shuts them like anyone's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_users', function (Blueprint $table): void {
            $table->boolean('on_payment')->default(false)->after('status')
                ->comment('1 - переведён на оплату вручную в панели: работает, пока оплачено (даже наш сотрудник)');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_sender_bot_users', function (Blueprint $table): void {
            $table->dropColumn('on_payment');
        });
    }
};
