<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * A Telegram profile the profile bot is added to (Telegram Business ->
 * Chatbots): Telegram's business_connection, kept as it last came.
 *
 * @property int         $id
 * @property string      $connection_id
 * @property int         $user_id
 * @property int|null    $user_chat_id
 * @property string|null $name
 * @property string|null $username
 * @property array|null  $rights
 * @property bool        $is_enabled
 */
class TelegramSecurityBotConnection extends Model
{
    protected $table = 'telegram_security_bot_connections';

    protected $fillable = [
        'connection_id',
        'user_id',
        'user_chat_id',
        'name',
        'username',
        'rights',
        'is_enabled',
        'connected_at',
        'last_update_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'user_chat_id' => 'integer',
            'rights' => 'array',
            'is_enabled' => 'boolean',
            'connected_at' => 'datetime',
            'last_update_at' => 'datetime',
        ];
    }
}
