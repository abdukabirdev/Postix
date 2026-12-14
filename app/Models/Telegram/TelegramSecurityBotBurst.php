<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * A mass deletion in one chat of a profile (SecurityBotBursts): the
 * deletions that came one after another, told as one file once they stop.
 *
 * @property int         $id
 * @property string      $connection_id
 * @property int         $chat_id
 * @property string|null $chat_name
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon $last_at
 * @property int         $messages
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property string|null $error
 */
class TelegramSecurityBotBurst extends Model
{
    protected $table = 'telegram_security_bot_bursts';

    protected $fillable = [
        'connection_id',
        'chat_id',
        'chat_name',
        'started_at',
        'last_at',
        'messages',
        'sent_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'started_at' => 'datetime',
            'last_at' => 'datetime',
            'messages' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}
