<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21: "кнопка для массовой отправки рекламы всем
 * пользователям, как делают другие боты" - in both bots.
 *
 *   broadcasts  one mailing: the words (and a file, a button), to whom,
 *               how far it went
 *   sends       each person of it: sent, refused (blocked the bot), the
 *               message id (to take it back within 48 hours)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_broadcasts', function (Blueprint $table): void {
            $table->comment('Рассылки ботов всем пользователям (реклама, новости)');

            $table->id();
            $table->string('bot', 16)->comment('Бот: sender - бот рассылки, security - Zanjeer Security');
            $table->string('audience', 16)->comment('Кому: all - всем, paying - с подпиской, waiting - ждут оплату, free - бесплатным, chosen - выбранным');
            $table->text('text')->nullable()->comment('Текст (HTML Telegram)');
            $table->string('media_kind', 16)->nullable()->comment('Файл: photo / video / document; пусто - только текст');
            $table->string('media_path', 255)->nullable()->comment('Файл на нашем диске');
            $table->string('media_name', 255)->nullable()->comment('Имя файла, как загрузили');
            $table->string('media_file_id', 255)->nullable()->comment('file_id в Telegram после первой отправки: дальше шлём его');
            $table->string('button_text', 64)->nullable()->comment('Кнопка-ссылка под сообщением: надпись');
            $table->string('button_url', 500)->nullable()->comment('Кнопка-ссылка: адрес');
            $table->string('status', 16)->default('draft')->comment('draft - черновик, sending - идёт, paused - пауза, done - разослано, cancelled - остановлена, deleting - удаляем у всех, deleted - удалена у всех');
            $table->unsignedInteger('total')->default(0)->comment('Сколько человек в рассылке');
            $table->unsignedInteger('sent')->default(0)->comment('Доставлено');
            $table->unsignedInteger('failed')->default(0)->comment('Не доставлено (ошибка)');
            $table->unsignedInteger('blocked')->default(0)->comment('Не доставлено: человек заблокировал бота');
            $table->unsignedInteger('removed')->default(0)->comment('Удалено у людей потом');
            $table->unsignedBigInteger('created_by')->nullable()->comment('Кто создал (users.id)');
            $table->timestamp('started_at')->nullable()->comment('Когда начали отправлять');
            $table->timestamp('finished_at')->nullable()->comment('Когда закончили');
            $table->string('error', 255)->nullable()->comment('Почему остановилась сама');
            $table->timestamp('created_at')->nullable()->comment('Когда создана');
            $table->timestamp('updated_at')->nullable()->comment('Последнее изменение');

            $table->index(['bot', 'status']);
        });

        Schema::create('telegram_bot_broadcast_sends', function (Blueprint $table): void {
            $table->comment('Рассылка по людям: кому ушло, кому нет');

            $table->id();
            $table->foreignId('broadcast_id')->comment('Рассылка (telegram_bot_broadcasts.id)')
                ->constrained('telegram_bot_broadcasts')->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_user_id')->comment('Telegram ID человека');
            $table->string('status', 16)->default('wait')->comment('wait - ждёт, sent - доставлено, failed - ошибка, blocked - заблокировал бота, removed - удалено потом');
            $table->bigInteger('message_id')->nullable()->comment('Номер сообщения у человека (чтобы удалить)');
            $table->string('error', 255)->nullable()->comment('Ошибка Telegram');
            $table->timestamp('sent_at')->nullable()->comment('Когда доставлено');

            $table->unique(['broadcast_id', 'telegram_user_id'], 'tg_bot_bc_sends_person_unique');
            $table->index(['broadcast_id', 'status'], 'tg_bot_bc_sends_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_broadcast_sends');
        Schema::dropIfExists('telegram_bot_broadcasts');
    }
};
