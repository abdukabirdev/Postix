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
 * @property string|null $language
 * @property \Illuminate\Support\Carbon|null $welcomed_at
 * @property string|null $welcome_error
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
        'language',
        'welcomed_at',
        'welcome_error',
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
            'welcomed_at' => 'datetime',
        ];
    }

    /** Where the bot writes to the owner: their private chat with it. */
    public function ownerChat(): int
    {
        return $this->user_chat_id ?: $this->user_id;
    }

    /** The notices' language: Uzbek for an Uzbek Telegram, else Russian. */
    public function locale(): string
    {
        return $this->language === 'uz' ? 'uz' : 'ru';
    }
}
