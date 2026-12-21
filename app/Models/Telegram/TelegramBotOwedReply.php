<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * An answer a bot owes a person: it could not go while Telegram was out of
 * reach (BotOwedReplies). One row per person: however many times they
 * pressed, one answer.
 *
 * @property int         $id
 * @property string      $bot
 * @property int         $telegram_user_id
 * @property int         $chat_id
 * @property int|null    $update_ref   the profile bot: telegram_security_bot_updates.id
 * @property string|null $error
 * @property int         $tries
 * @property \Illuminate\Support\Carbon|null $next_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class TelegramBotOwedReply extends Model
{
    protected $fillable = [
        'bot',
        'telegram_user_id',
        'chat_id',
        'update_ref',
        'error',
        'tries',
        'next_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'chat_id' => 'integer',
            'update_ref' => 'integer',
            'tries' => 'integer',
            'next_at' => 'datetime',
        ];
    }
}
