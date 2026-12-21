<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Time of a bot's subscription given without a payment: by a coupon the
 * person typed, or by hand in the panel (BotPayments::grant).
 *
 * @property int         $id
 * @property string      $bot
 * @property int         $telegram_user_id
 * @property string|null $name
 * @property string|null $username
 * @property string      $kind        coupon / manual
 * @property int|null    $coupon_id
 * @property int         $minutes
 * @property \Illuminate\Support\Carbon $until
 * @property int|null    $by_user_id  users.id; null - the person by a coupon
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class TelegramBotGrant extends Model
{
    public const COUPON = 'coupon';

    public const MANUAL = 'manual';

    public const UPDATED_AT = null;

    protected $fillable = [
        'bot',
        'telegram_user_id',
        'name',
        'username',
        'kind',
        'coupon_id',
        'minutes',
        'until',
        'by_user_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'coupon_id' => 'integer',
            'minutes' => 'integer',
            'until' => 'datetime',
            'by_user_id' => 'integer',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(TelegramBotCoupon::class, 'coupon_id');
    }
}
