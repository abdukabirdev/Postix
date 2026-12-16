<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bill of a bot's subscription (BotPayments) - the ledger: who (the
 * name as it was), which bot, how much (sum) for how many days, paid by
 * what and when, the days it gave. Its id is what Click gets as
 * transaction_param / merchant_trans_id and Payme as account.order_id.
 *
 * @property int         $id
 * @property string      $bot              sender / security
 * @property int         $telegram_user_id
 * @property string|null $name             as it was when billed
 * @property string|null $username         without @
 * @property int         $amount           sum
 * @property int         $days
 * @property string      $status           open / paid / refunded / cancelled
 * @property string|null $provider         click / payme: who it was paid by
 * @property string|null $provider_transaction_id the payment's number at the cashier
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon|null $paid_from   the days the payment gave: from
 * @property \Illuminate\Support\Carbon|null $paid_until  ... until
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 */
class TelegramBotOrder extends Model
{
    /** Waits for the payment. */
    public const OPEN = 'open';

    public const PAID = 'paid';

    /** Paid, then the money given back (Payme's cancel of a done payment). */
    public const REFUNDED = 'refunded';

    /** Closed unpaid (left for a month). */
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::OPEN, self::PAID, self::REFUNDED, self::CANCELLED];

    protected $fillable = [
        'bot',
        'telegram_user_id',
        'name',
        'username',
        'amount',
        'days',
        'status',
        'provider',
        'provider_transaction_id',
        'paid_at',
        'paid_from',
        'paid_until',
        'refunded_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'amount' => 'integer',
            'days' => 'integer',
            'paid_at' => 'datetime',
            'paid_from' => 'datetime',
            'paid_until' => 'datetime',
            'refunded_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(TelegramBotTransaction::class, 'order_id');
    }

    /** The amount in tiyin, as Payme counts. */
    public function tiyin(): int
    {
        return $this->amount * 100;
    }
}
