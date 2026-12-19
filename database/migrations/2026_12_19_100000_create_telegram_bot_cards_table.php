<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-19 (after Payme asked which Subscribe API methods we use):
 * a person may add a card through Payme's Subscribe API - the bot takes
 * each month from it by itself. Click and the old Payme link stay as they
 * are. Payme keeps the card; we keep only its token (encrypted), the
 * number as Payme masks it and the expiry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_cards', function (Blueprint $table): void {
            $table->comment('Карты Payme для автосписания подписки ботов: одна строка - одна карта одного человека в одном боте');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->unsignedBigInteger('telegram_user_id')->comment('Telegram ID владельца карты');
            $table->text('token')->comment('Токен карты от Payme (зашифрован ключом приложения); самой карты у нас нет');
            $table->string('number', 32)->comment('Номер карты, как его маскирует Payme (860006******6311)');
            $table->string('expire', 8)->nullable()->comment('Срок карты, ММ/ГГ');
            $table->boolean('is_active')->default(true)->comment('1 - списываем с неё каждый месяц, 0 - отвязана');
            $table->timestamp('charge_for')->nullable()->comment('Для какого «оплачено до» идут попытки списания');
            $table->unsignedTinyInteger('charge_tries')->default(0)->comment('Сколько раз пробовали списать для этого «оплачено до»');
            $table->timestamp('charged_at')->nullable()->comment('Последнее удачное списание');
            $table->timestamp('tried_at')->nullable()->comment('Последняя попытка списания');
            $table->string('error', 255)->nullable()->comment('Последняя ошибка Payme при списании');
            $table->timestamp('removed_at')->nullable()->comment('Когда отвязана');
            $table->timestamp('created_at')->nullable()->comment('Когда привязана');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->unique(['bot', 'telegram_user_id']);
            $table->index(['is_active', 'bot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_cards');
    }
};
