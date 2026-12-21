<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21 (prod lost Telegram at 10:06-10:11, "cURL error 7 ...
 * Connection refused"): the person's /start came in, the answer could not
 * go and was never sent later. "Пусть он ждёт, пока норм не станет, и
 * ответит позже: нажал 5 раз старт - бот 1 раз ответит, и всё."
 *
 * One row per person per bot: the bot owes them an answer. Five presses
 * while Telegram is out of reach still make one row - and one answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_owed_replies', function (Blueprint $table): void {
            $table->comment('Ответы ботов, которые не ушли из-за сети: бот ответит один раз, когда Telegram снова доступен');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->unsignedBigInteger('telegram_user_id')->comment('Кому бот должен ответить');
            $table->bigInteger('chat_id')->comment('Чат с ботом');
            $table->unsignedBigInteger('update_ref')->nullable()->comment('Последнее сообщение человека, на которое ответить (у Zanjeer - telegram_security_bot_updates.id)');
            $table->string('error', 255)->nullable()->comment('Почему не ушло');
            $table->unsignedSmallInteger('tries')->default(0)->comment('Сколько раз пробовали ответить потом');
            $table->timestamp('next_at')->nullable()->comment('Когда пробовать снова');
            $table->timestamp('created_at')->nullable()->comment('Когда не ушёл первый ответ');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->unique(['bot', 'telegram_user_id']);
            $table->index('next_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_owed_replies');
    }
};
