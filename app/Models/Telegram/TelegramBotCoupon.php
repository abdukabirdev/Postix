<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A code that gives a bot's subscription for a time, without a payment
 * (BotCoupons; the owner, 12-21).
 *
 * @property int         $id
 * @property string      $bot          sender / security
 * @property string      $code         upper case
 * @property int         $minutes      how much it gives
 * @property int|null    $max_uses     how many people; null - any number
 * @property int         $used
 * @property \Illuminate\Support\Carbon|null $valid_until  typed in until then; null - for good
 * @property bool        $is_active
 * @property string|null $note
 * @property int|null    $created_by   users.id
 */
class TelegramBotCoupon extends Model
{
    protected $fillable = [
        'bot',
        'code',
        'minutes',
        'max_uses',
        'used',
        'valid_until',
        'is_active',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'minutes' => 'integer',
            'max_uses' => 'integer',
            'used' => 'integer',
            'valid_until' => 'datetime',
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function grants(): HasMany
    {
        return $this->hasMany(TelegramBotGrant::class, 'coupon_id');
    }

    /** Still taken: on, not past its date, places left. */
    public function usable(): bool
    {
        return $this->is_active
            && ($this->valid_until === null || $this->valid_until->isFuture())
            && ($this->max_uses === null || $this->used < $this->max_uses);
    }

    /** Why it is not taken any more: off, expired, used_up; null - it is. */
    public function refusal(): ?string
    {
        return match (true) {
            ! $this->is_active => 'off',
            $this->valid_until !== null && ! $this->valid_until->isFuture() => 'expired',
            $this->max_uses !== null && $this->used >= $this->max_uses => 'used_up',
            default => null,
        };
    }
}
