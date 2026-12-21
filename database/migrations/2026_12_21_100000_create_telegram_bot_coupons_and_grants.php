<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21: "я не могу предоставить некоторым пользователям доступ
 * без своего участия, может купоны придумаем - сколько действует и на
 * сколько пользователей" and "давать доп. время, например 10 минут или
 * 7 дней, вручную".
 *
 *   coupons  a code a person types in the bot (or opens by a link): it
 *            gives that much time of the subscription, to that many people
 *   grants   every time given without a payment - by a coupon or by hand
 *            in the panel: who, how much, until when it made it, who gave
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_coupons', function (Blueprint $table): void {
            $table->comment('Купоны ботов: код даёт подписку на время без оплаты');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->string('code', 32)->unique()->comment('Код купона, заглавными буквами');
            $table->unsignedInteger('minutes')->comment('Сколько подписки даёт купон, минуты (1 день = 1440)');
            $table->unsignedInteger('max_uses')->nullable()->comment('На сколько человек купон; пусто - без ограничения');
            $table->unsignedInteger('used')->default(0)->comment('Сколько человек уже воспользовались');
            $table->timestamp('valid_until')->nullable()->comment('До какого времени купон можно ввести; пусто - бессрочно');
            $table->boolean('is_active')->default(true)->comment('1 - действует, 0 - выключен в панели');
            $table->string('note', 255)->nullable()->comment('Заметка: для кого купон');
            $table->unsignedBigInteger('created_by')->nullable()->comment('Кто создал (users.id)');
            $table->timestamp('created_at')->nullable()->comment('Когда создан');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->index(['bot', 'is_active']);
        });

        Schema::create('telegram_bot_grants', function (Blueprint $table): void {
            $table->comment('Время подписки без оплаты: по купону или вручную из панели');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->unsignedBigInteger('telegram_user_id')->comment('Telegram ID человека');
            $table->string('name')->nullable()->comment('Имя человека, каким было тогда');
            $table->string('username', 64)->nullable()->comment('Username без @');
            $table->string('kind', 16)->comment('coupon - по купону, manual - вручную в панели');
            $table->foreignId('coupon_id')->nullable()->comment('Купон (telegram_bot_coupons.id)')
                ->constrained('telegram_bot_coupons')->restrictOnDelete();
            $table->unsignedInteger('minutes')->comment('Сколько добавлено, минуты');
            $table->timestamp('until')->comment('До какого времени стала подписка после этого');
            $table->unsignedBigInteger('by_user_id')->nullable()->comment('Кто дал в панели (users.id); пусто - сам человек купоном');
            $table->string('note', 255)->nullable()->comment('Заметка');
            $table->timestamp('created_at')->nullable()->comment('Когда');

            $table->unique(['coupon_id', 'telegram_user_id'], 'tg_bot_grants_coupon_person_unique');
            $table->index(['bot', 'telegram_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_grants');
        Schema::dropIfExists('telegram_bot_coupons');
    }
};
