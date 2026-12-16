<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Payment in the sender bot and the profile bot (the owner, 12-15): a
 * subscription for 30 days, paid by a Click or a Payme link.
 *
 *   orders         the ledger: one bill to one person - who (with the name
 *                  as it was), which bot, how much, for which days, paid by
 *                  what and when; what to look at and to export
 *   transactions   what Click (Prepare/Complete) and Payme (Merchant API)
 *                  did with a bill - one bill may see several tries
 *   subscriptions  who has paid until when, per bot
 *
 * Kept to be read by eye (the owner, 12-16): every amount in sum, every
 * time a date (to the millisecond where Payme counts them), every status a
 * word, a comment on every table and column (MySQL shows them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_orders', function (Blueprint $table): void {
            $table->comment('Счета на подписку ботов (бот рассылки, Zanjeer Security): одна строка - один счёт одному человеку');

            $table->id()->comment('Номер счёта: его получают Click (merchant_trans_id) и Payme (account.order_id)');
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->unsignedBigInteger('telegram_user_id')->comment('Telegram ID плательщика');
            $table->string('name')->nullable()->comment('Имя плательщика в Telegram, каким было при счёте');
            $table->string('username', 64)->nullable()->comment('Username плательщика без @');
            $table->unsignedInteger('amount')->comment('Сумма, сум');
            $table->unsignedSmallInteger('days')->comment('Сколько дней подписки даёт оплата');
            $table->string('status', 16)->default('open')->comment('open - ждёт оплаты, paid - оплачен, refunded - деньги вернули, cancelled - закрыт без оплаты');
            $table->string('provider', 8)->nullable()->comment('Чем оплачен: click / payme');
            $table->string('provider_transaction_id', 64)->nullable()->comment('Номер платежа в кассе: click_trans_id у Click, id транзакции у Payme');
            $table->timestamp('paid_at')->nullable()->comment('Когда оплачен');
            $table->timestamp('paid_from')->nullable()->comment('Подписка по этой оплате: с');
            $table->timestamp('paid_until')->nullable()->comment('Подписка по этой оплате: по');
            $table->timestamp('refunded_at')->nullable()->comment('Когда деньги вернули (отмена в Payme)');
            $table->timestamp('cancelled_at')->nullable()->comment('Когда закрыт без оплаты');
            $table->timestamp('created_at')->nullable()->comment('Когда счёт выставлен');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->index(['bot', 'telegram_user_id']);
            $table->index(['bot', 'paid_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('telegram_bot_transactions', function (Blueprint $table): void {
            $table->comment('Попытки оплаты: что Click и Payme делали со счётом, по одной строке на их транзакцию');

            $table->id()->comment('Наш номер транзакции: его получают Click (merchant_prepare_id) и Payme (transaction)');
            /* A bill with tries is never deleted by accident. */
            $table->foreignId('order_id')->comment('Счёт')->constrained('telegram_bot_orders')->restrictOnDelete();
            $table->string('provider', 8)->comment('Касса: click / payme');
            $table->string('provider_transaction_id', 64)->comment('Номер у кассы: click_trans_id у Click, id транзакции у Payme');
            $table->string('status', 16)->comment('created - начата, деньги не списаны; done - оплачено; cancelled - отменена до оплаты; refunded - деньги вернули');
            $table->unsignedInteger('amount')->comment('Сумма, сум');
            $table->dateTime('create_time', 3)->comment('Когда начата (Click Prepare, Payme CreateTransaction)');
            $table->dateTime('perform_time', 3)->nullable()->comment('Когда оплачена (Click Complete, Payme PerformTransaction)');
            $table->dateTime('cancel_time', 3)->nullable()->comment('Когда отменена или возвращена');
            $table->dateTime('provider_time', 3)->nullable()->comment('Время транзакции у Payme (его поле time); по нему Payme просит выписку');
            $table->smallInteger('cancel_reason')->nullable()->comment('Причина отмены от Payme: 1 получатель не найден, 2 ошибка списания, 3 ошибка выполнения, 4 таймаут, 5 возврат, 10 неизвестно');
            $table->integer('error_code')->nullable()->comment('Код ошибки Click: с которым Click сам закончил оплату, или наш отказ ему (-2 не та сумма, -4 уже оплачен, -9 счёт закрыт)');
            $table->string('error_note')->nullable()->comment('Текст этой ошибки');
            $table->string('click_paydoc_id', 64)->nullable()->comment('Номер платёжного документа в Click (для поиска в кабинете Click)');
            $table->json('fiscal')->nullable()->comment('Данные чека от Payme (SetFiscalData)');
            $table->dateTime('created_at', 3)->nullable()->comment('Когда записана');
            $table->dateTime('updated_at', 3)->nullable()->comment('Последнее изменение');

            /* Named by hand: the made-up name is past MySQL's 64 characters. */
            $table->unique(['provider', 'provider_transaction_id'], 'telegram_bot_transactions_provider_txn_unique');
            $table->index(['provider', 'provider_time']);
        });

        Schema::create('telegram_bot_subscriptions', function (Blueprint $table): void {
            $table->comment('Подписки: кто оплатил бота и до какого числа. У бесплатных (наши, допущенные администратором) строки нет');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->unsignedBigInteger('telegram_user_id')->comment('Telegram ID');
            $table->string('name')->nullable()->comment('Имя в Telegram при последней оплате');
            $table->string('username', 64)->nullable()->comment('Username без @ при последней оплате');
            $table->timestamp('paid_until')->comment('Оплачено до');
            $table->timestamp('reminded_for')->nullable()->comment('Для какого «оплачено до» уже ушло напоминание «скоро закончится»');
            $table->timestamp('ended_for')->nullable()->comment('Для какого «оплачено до» уже ушло «подписка закончилась»');
            $table->timestamp('created_at')->nullable()->comment('Первая оплата');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->unique(['bot', 'telegram_user_id']);
            $table->index('paid_until');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_subscriptions');
        Schema::dropIfExists('telegram_bot_transactions');
        Schema::dropIfExists('telegram_bot_orders');
    }
};
