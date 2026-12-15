<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
 * @property string|null $access          see SecurityBotAccess
 * @property \Illuminate\Support\Carbon|null $access_at
 * @property int|null    $operation_user_id
 * @property \Illuminate\Support\Carbon|null $requested_at
 * @property \Illuminate\Support\Carbon|null $request_notified_at
 * @property string|null $request_error
 * @property array|null  $settings        the owner's own, from /settings: see SecurityBotPrefs
 * @property \Illuminate\Support\Carbon|null $disconnected_at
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
        'access',
        'access_at',
        'operation_user_id',
        'requested_at',
        'request_notified_at',
        'request_error',
        'settings',
        'disconnected_at',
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
            'access_at' => 'datetime',
            'requested_at' => 'datetime',
            'request_notified_at' => 'datetime',
            'settings' => 'array',
            'disconnected_at' => 'datetime',
        ];
    }

    /** Where the bot writes to the owner: their private chat with it. */
    public function ownerChat(): int
    {
        return $this->user_chat_id ?: $this->user_id;
    }

    /** The owner as the bot knows them: the language chosen, the terms accepted. */
    public function owner(): HasOne
    {
        return $this->hasOne(TelegramSecurityBotUser::class, 'user_id', 'user_id');
    }

    /** The bot's language for the owner: the one chosen at the start or in /settings, else Uzbek for an Uzbek Telegram, else Russian. */
    public function locale(): string
    {
        $chosen = $this->owner?->language ?? ($this->settings['language'] ?? null);

        if ($chosen === 'uz' || $chosen === 'ru') {
            return $chosen;
        }

        return $this->language === 'uz' ? 'uz' : 'ru';
    }
}
