<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * A manager whose cargo requests the sender bot takes from the channel, by
 * phone: their Telegram link, or why there is none.
 */
class TelegramSenderBotRelayAuthor extends Model
{
    public const STATUS_FOUND = 'found';

    /** In Telegram, but without a @username: nothing to link to. */
    public const STATUS_NO_USERNAME = 'no_username';

    /** Telegram does not give an account for the phone (none, or hidden). */
    public const STATUS_NOT_ON_TELEGRAM = 'not_on_telegram';

    public const STATUS_ERROR = 'error';

    /** Found in our people (operation_users) by the name. */
    public const SOURCE_CRM = 'crm';

    /** Found among the phones the driver check resolved. */
    public const SOURCE_RESOLVED = 'resolved';

    /** Asked Telegram by the phone. */
    public const SOURCE_TELEGRAM = 'telegram';

    protected $table = 'telegram_sender_bot_relay_authors';

    protected $fillable = [
        'phone',
        'name',
        'telegram_user_id',
        'username',
        'status',
        'source',
        'error',
        'checked_at',
        'notified_at',
        'posts',
        'last_post_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'posts' => 'integer',
            'checked_at' => 'datetime',
            'notified_at' => 'datetime',
            'last_post_at' => 'datetime',
        ];
    }

    public function url(): ?string
    {
        return $this->status === self::STATUS_FOUND && $this->username ? 'https://t.me/' . $this->username : null;
    }
}
