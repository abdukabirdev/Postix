<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * Who has paid a bot until when (BotPayments). Free people (ours, the ones
 * let in before the payment, the ones the admin lets in) have no row.
 *
 * @property int         $id
 * @property string      $bot              sender / security
 * @property int         $telegram_user_id
 * @property string|null $name             as it was at the last payment
 * @property string|null $username         without @
 * @property \Illuminate\Support\Carbon      $paid_until
 * @property int|null    $anchor_day       the day of the month a monthly subscription ends on (31: the last day of a short month)
 * @property \Illuminate\Support\Carbon|null $reminded_for  the paid_until the "ends soon" reminder went for
 * @property \Illuminate\Support\Carbon|null $ended_for     the paid_until the "ended" message went for
 */
class TelegramBotSubscription extends Model
{
    protected $fillable = [
        'bot',
        'telegram_user_id',
        'name',
        'username',
        'paid_until',
        'anchor_day',
        'reminded_for',
        'ended_for',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'paid_until' => 'datetime',
            'anchor_day' => 'integer',
            'reminded_for' => 'datetime',
            'ended_for' => 'datetime',
        ];
    }

    public function active(): bool
    {
        return $this->paid_until->isFuture();
    }
}
