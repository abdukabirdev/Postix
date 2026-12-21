<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21: a month is "до того же числа", as Netflix, Stripe,
 * Apple and Google count it - not 30 days. A bill now says how many months
 * it gives (its days are then 0), and the subscription keeps the day of
 * the month it is tied to, so a month paid on the 31st ends on the last day
 * of a short month and goes back to the 31st after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_bot_orders', function (Blueprint $table): void {
            $table->unsignedTinyInteger('months')->nullable()->after('days')
                ->comment('Сколько месяцев подписки даёт оплата (до того же числа); NULL - срок в днях (days), иначе days = 0');
        });

        Schema::table('telegram_bot_subscriptions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('anchor_day')->nullable()->after('paid_until')
                ->comment('Число месяца, до которого продлевается помесячная подписка (31 - в коротком месяце последний день); NULL - ещё не платили помесячно');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_bot_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('anchor_day');
        });

        Schema::table('telegram_bot_orders', function (Blueprint $table): void {
            $table->dropColumn('months');
        });
    }
};
