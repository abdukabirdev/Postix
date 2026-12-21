<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-21 later ("кол-во кнопок, управление цветом и рядом"): a
 * mailing carries any buttons-links in rows, each with its colour (Bot API
 * 9.4 `style`), instead of one button. The one button saved before becomes
 * the first row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_bot_broadcasts', function (Blueprint $table): void {
            $table->json('buttons')->nullable()->after('media_file_id')
                ->comment('Кнопки-ссылки под сообщением по рядам: [[{text, url, style}]]; style: primary - синяя, success - зелёная, danger - красная, пусто - обычная');
        });

        DB::table('telegram_bot_broadcasts')
            ->whereNotNull('button_text')
            ->whereNotNull('button_url')
            ->orderBy('id')
            ->each(static function (object $row): void {
                DB::table('telegram_bot_broadcasts')->where('id', $row->id)->update([
                    'buttons' => json_encode([[['text' => $row->button_text, 'url' => $row->button_url, 'style' => null]]], JSON_UNESCAPED_UNICODE),
                ]);
            });

        Schema::table('telegram_bot_broadcasts', function (Blueprint $table): void {
            $table->dropColumn(['button_text', 'button_url']);
        });
    }

    public function down(): void
    {
        Schema::table('telegram_bot_broadcasts', function (Blueprint $table): void {
            $table->string('button_text', 64)->nullable()->after('media_file_id')->comment('Кнопка-ссылка под сообщением: надпись');
            $table->string('button_url', 500)->nullable()->after('button_text')->comment('Кнопка-ссылка: адрес');
        });

        DB::table('telegram_bot_broadcasts')
            ->whereNotNull('buttons')
            ->orderBy('id')
            ->each(static function (object $row): void {
                $first = json_decode((string) $row->buttons, true)[0][0] ?? null;

                if (is_array($first)) {
                    DB::table('telegram_bot_broadcasts')->where('id', $row->id)->update([
                        'button_text' => mb_substr((string) ($first['text'] ?? ''), 0, 64),
                        'button_url' => mb_substr((string) ($first['url'] ?? ''), 0, 500),
                    ]);
                }
            });

        Schema::table('telegram_bot_broadcasts', function (Blueprint $table): void {
            $table->dropColumn('buttons');
        });
    }
};
