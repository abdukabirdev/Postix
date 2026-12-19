<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A person's card at Payme's Subscribe cashier (BotCards): the bot takes
 * each month from it by itself. Only Payme's token (encrypted), the masked
 * number and the expiry are kept.
 *
 * @property int         $id
 * @property string      $bot              sender / security
 * @property int         $telegram_user_id
 * @property string      $token            Payme's card token
 * @property string      $number           as Payme masks it
 * @property string|null $expire           MM/YY
 * @property bool        $is_active
 * @property Carbon|null $charge_for       the paid_until the tries are for
 * @property int         $charge_tries
 * @property Carbon|null $charged_at
 * @property Carbon|null $tried_at
 * @property string|null $error
 * @property Carbon|null $removed_at
 */
class TelegramBotCard extends Model
{
    protected $fillable = [
        'bot',
        'telegram_user_id',
        'token',
        'number',
        'expire',
        'is_active',
        'charge_for',
        'charge_tries',
        'charged_at',
        'tried_at',
        'error',
        'removed_at',
    ];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'token' => 'encrypted',
            'is_active' => 'boolean',
            'charge_for' => 'datetime',
            'charge_tries' => 'integer',
            'charged_at' => 'datetime',
            'tried_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /** The last four digits, for the person's words. */
    public function last4(): string
    {
        return substr(preg_replace('/\D/', '', $this->number) ?? '', -4);
    }
}
