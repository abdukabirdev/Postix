<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * A person who talked to the profile bot (Zanjeer Security): the language
 * chosen at the start and the terms accepted (SecurityBotOnboarding).
 *
 * @property int         $id
 * @property int         $user_id
 * @property string|null $name
 * @property string|null $username
 * @property string|null $language        ru / uz, chosen by hand
 * @property \Illuminate\Support\Carbon|null $agreed_at
 * @property int|null    $agreed_version
 * @property \Illuminate\Support\Carbon|null $declined_at
 * @property \Illuminate\Support\Carbon|null $asked_at
 * @property string|null $status          set in the panel: banned / allowed / denied / pay (SecurityBotAccess::STATUSES)
 * @property int|null    $status_by       users.id; null - the admin's button in Telegram
 * @property \Illuminate\Support\Carbon|null $status_at
 */
class TelegramSecurityBotUser extends Model
{
    protected $table = 'telegram_security_bot_users';

    protected $fillable = [
        'user_id',
        'name',
        'username',
        'language',
        'agreed_at',
        'agreed_version',
        'declined_at',
        'asked_at',
        'status',
        'status_by',
        'status_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'agreed_at' => 'datetime',
            'agreed_version' => 'integer',
            'declined_at' => 'datetime',
            'asked_at' => 'datetime',
            'status_by' => 'integer',
            'status_at' => 'datetime',
        ];
    }
}
