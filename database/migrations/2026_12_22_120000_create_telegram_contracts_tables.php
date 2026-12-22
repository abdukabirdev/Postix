<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-22: the contracts group read into the database - the bot's
 * card and what the lawyer answered to it, cut into columns so that one row
 * here is one row of an Excel sheet.
 *
 * telegram_contracts          one row per card: the contract, then the terms
 * telegram_contract_messages  what people wrote, as it was; the terms are
 *                             worked out from it and can be worked out again
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_contracts', function (Blueprint $table): void {
            $table->comment('Договоры из группы Contracts-Договоры: карточка бота и условия юриста, одна строка - один договор');

            $table->id();
            $table->bigInteger('chat_id')->comment('Группа');
            $table->unsignedBigInteger('message_id')->comment('Сообщение с карточкой');
            $table->dateTime('posted_at')->comment('Дата договора: когда бот написал карточку');

            $table->string('company', 16)->nullable()->comment('Наша фирма: EGS, TLS, KGS, LOG ... (в карточках старого вида её нет)');
            $table->string('party', 32)->nullable()->comment('Группа договоров: Клиент, Перевозчик, Поставщик, Склад');
            $table->string('counterparty', 255)->nullable()->comment('Контрагент');
            $table->string('inn', 64)->nullable()->comment('ИНН');
            $table->string('country', 128)->nullable()->comment('Страна');
            $table->text('address')->nullable()->comment('Адрес');
            $table->string('contract_number', 128)->nullable()->comment('Номер контракта');
            $table->string('currency', 16)->nullable()->comment('Валюта');
            $table->string('payment_type', 64)->nullable()->comment('Тип оплаты: Перечисление, SVC');
            $table->string('bank_code', 64)->nullable()->comment('Код банка');
            $table->text('bank')->nullable()->comment('Банк');
            $table->string('account', 128)->nullable()->comment('Расчётный счёт');
            $table->string('vat_code', 64)->nullable()->comment('Код НДС');
            $table->string('manager', 255)->nullable()->comment('Менеджер');

            $table->dateTime('answered_at')->nullable()->comment('Когда ответил юрист; пусто - ответа нет');
            $table->string('answered_by', 255)->nullable()->comment('Кто ответил');
            $table->string('decision', 16)->nullable()->comment('Решение: work - работать, approval - только с разрешения руководства, refuse - не работать');
            $table->unsignedTinyInteger('prepayment_percent')->nullable()->comment('Предоплата, %; 0 - без предоплаты');
            $table->boolean('prepayment_minimum')->nullable()->comment('Предоплата "не менее"');
            $table->boolean('vehicle_after_payment')->nullable()->comment('Машину ставить только после зачисления денег');
            $table->unsignedTinyInteger('rest_percent')->nullable()->comment('Остаток, %');
            $table->string('rest_due', 24)->nullable()->comment('Когда остаток: after_unloading, unloading_day, before_unloading, loading_day, before_loading, after_loading');
            $table->unsignedSmallInteger('rest_days')->nullable()->comment('В течение скольких дней');
            $table->boolean('under_control')->default(false)->comment('Юрист написал "под контролем"');
            $table->text('extra_terms')->nullable()->comment('Прочее из ответа: документы, поручительство - то, что не попало в колонки');
            $table->text('answer_text')->nullable()->comment('Ответ юриста, как написан');
            $table->boolean('needs_review')->default(false)->comment('Ответ есть, но условия не разобраны полностью - посмотреть глазами');

            $table->text('raw_text')->comment('Карточка, как написана');
            $table->dateTime('edited_at')->nullable()->comment('Когда карточку изменили в группе');
            $table->timestamps();

            $table->unique(['chat_id', 'message_id']);
            $table->index('posted_at');
            $table->index(['party', 'answered_at']);
            $table->index('contract_number');
            $table->index('inn');
        });

        Schema::create('telegram_contract_messages', function (Blueprint $table): void {
            $table->comment('Что люди писали в группе договоров; условия в telegram_contracts берутся отсюда');

            $table->id();
            $table->foreignId('telegram_contract_id')->nullable()->comment('К какому договору; пусто - не ответ на карточку')
                ->constrained('telegram_contracts')->nullOnDelete();
            $table->bigInteger('chat_id')->comment('Группа');
            $table->unsignedBigInteger('message_id')->comment('Сообщение');
            $table->unsignedBigInteger('reply_to')->nullable()->comment('На какое сообщение ответ');
            $table->bigInteger('from_id')->nullable()->comment('Telegram ID автора');
            $table->string('from_name', 255)->nullable()->comment('Автор');
            $table->boolean('is_lawyer')->default(false)->comment('Писал юрист');
            $table->text('text')->comment('Текст');
            $table->dateTime('written_at')->comment('Когда написано');
            $table->timestamps();

            $table->unique(['chat_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_contract_messages');
        Schema::dropIfExists('telegram_contracts');
    }
};
