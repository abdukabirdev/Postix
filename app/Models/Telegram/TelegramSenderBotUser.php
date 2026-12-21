<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Whoever pressed Start in the sender bot, and where they stand: asked the
 * admin, let in, turned away, or let in and then blocked; let in by a paid
 * subscription that has ended (expired) - paying again lets them back in.
 */
class TelegramSenderBotUser extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_BLOCKED = 'blocked';

    /** The paid subscription ended (BotPayments): no new posts till paid again or let in by the admin. */
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_BLOCKED,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'telegram_user_id',
        'operation_user_id',
        'username',
        'first_name',
        'last_name',
        'language',
        'note',
        'limit_active',
        'limit_per_day',
        'cargo_off',
        'status',
        'on_payment',
        'step',
        'draft',
        'requested_at',
        'decided_at',
        'decided_by',
        'notified_at',
        'notify_error',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'operation_user_id' => 'integer',
            'cargo_off' => 'boolean',
            'on_payment' => 'boolean',
            'limit_active' => 'integer',
            'limit_per_day' => 'integer',
            'draft' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'notified_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** The person of our base (operation_users) this is, if any. */
    public function operationUser(): BelongsTo
    {
        return $this->belongsTo(OperationUser::class, 'operation_user_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(TelegramSenderBotPost::class, 'sender_bot_user_id');
    }

    public function name(): string
    {
        $name = trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));

        return $name !== '' ? $name : ($this->username !== null ? '@' . $this->username : (string) $this->telegram_user_id);
    }

    /** The bot speaks to the person in the language they chose; Russian until then. */
    public function locale(): string
    {
        return in_array($this->language, ['ru', 'uz'], true) ? $this->language : 'ru';
    }
}
