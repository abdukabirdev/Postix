<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What Click or Payme did with a bill, one row per their transaction:
 *
 *   created    Payme CreateTransaction / Click Prepare: money not taken yet
 *   done       Payme PerformTransaction / Click Complete: the bill is paid
 *   cancelled  cancelled before it was done (Payme's timeout or cancel, Click's error)
 *   refunded   cancelled after it was done (a Payme refund): the days taken back
 *
 * Payme's own words for these are numbers (paymeState()) and its times
 * milliseconds: the times are kept as dates to the millisecond and every
 * one of them is written cut to a whole millisecond (moment(), fromMs()),
 * so what Payme is told back is the same number each time.
 *
 * @property int         $id
 * @property int         $order_id
 * @property string      $provider      click / payme / paymesub (Payme, the kept card)
 * @property string      $provider_transaction_id  Payme's id / Click's click_trans_id
 * @property string      $status        created / done / cancelled / refunded
 * @property int         $amount        sum
 * @property Carbon      $create_time
 * @property Carbon|null $perform_time
 * @property Carbon|null $cancel_time
 * @property Carbon|null $provider_time Payme's own time of the transaction
 * @property int|null    $cancel_reason Payme's cancel reason
 * @property int|null    $error_code    Click's error in Complete
 * @property string|null $error_note
 * @property string|null $click_paydoc_id
 * @property array|null  $fiscal        Payme's receipt data, by its type
 */
class TelegramBotTransaction extends Model
{
    public const CLICK = 'click';

    public const PAYME = 'payme';

    /** Payme's Subscribe cashier: taken from the person's kept card (BotCards); the id is Payme's receipt id. */
    public const PAYME_CARD = 'paymesub';

    public const PROVIDERS = [self::CLICK, self::PAYME, self::PAYME_CARD];

    public const CREATED = 'created';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const REFUNDED = 'refunded';

    public const STATUSES = [self::CREATED, self::DONE, self::CANCELLED, self::REFUNDED];

    /** The statuses in Payme's numbers. */
    private const PAYME_STATES = [
        self::CREATED => 1,
        self::DONE => 2,
        self::CANCELLED => -1,
        self::REFUNDED => -2,
    ];

    /** The dates to the millisecond (the columns are DATETIME(3)). */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'order_id',
        'provider',
        'provider_transaction_id',
        'status',
        'amount',
        'create_time',
        'perform_time',
        'cancel_time',
        'provider_time',
        'cancel_reason',
        'error_code',
        'error_note',
        'click_paydoc_id',
        'fiscal',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'amount' => 'integer',
            'create_time' => 'datetime',
            'perform_time' => 'datetime',
            'cancel_time' => 'datetime',
            'provider_time' => 'datetime',
            'cancel_reason' => 'integer',
            'error_code' => 'integer',
            'fiscal' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TelegramBotOrder::class, 'order_id');
    }

    /** The status as Payme counts it: 1, 2, -1, -2. */
    public function paymeState(): int
    {
        return self::PAYME_STATES[$this->status];
    }

    /** Now, cut to a whole millisecond. */
    public static function moment(): Carbon
    {
        return now()->startOfMillisecond();
    }

    /** Payme's milliseconds as a date in our time zone. */
    public static function fromMs(int $ms): Carbon
    {
        return Carbon::createFromTimestampMs($ms, (string) config('app.timezone'));
    }

    /** A date in Payme's milliseconds; 0 for none, as Payme wants it. */
    public static function ms(?Carbon $time): int
    {
        return $time === null ? 0 : $time->copy()->startOfMillisecond()->getTimestampMs();
    }
}
