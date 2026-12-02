<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer of @SpamBot about one of our accounts.
 *
 * @property int                             $id
 * @property int                             $telegram_account_id
 * @property string                          $status
 * @property string|null                     $stage
 * @property string|null                     $reason
 * @property string|null                     $run_id
 * @property \Illuminate\Support\Carbon|null $limited_until
 * @property string|null                     $text
 * @property string|null                     $error
 * @property \Illuminate\Support\Carbon      $created_at
 */
class TelegramAccountSpamCheck extends Model
{
    /** "Good news, no limits are currently applied to your account." */
    public const FREE = 'free';

    /** "Your account is now limited until ..." */
    public const LIMITED = 'limited';

    /** The bot answered, we could not read it: the text is kept. */
    public const UNKNOWN = 'unknown';

    /** The session did not answer, or the bot did not: the error is kept. */
    public const FAILED = 'failed';

    /** Asked from the panel (one account or all). */
    public const STAGE_MANUAL = 'manual';

    /** Asked by the invite session before it adds anybody. */
    public const STAGE_BEFORE = 'before';

    /** Asked by the invite session when it is done adding. */
    public const STAGE_AFTER = 'after';

    /** Asked by a listener for the account it holds. */
    public const STAGE_LISTENER = 'listener';

    /** Users reported the account's messages, a moderator confirmed: limited for a while. */
    public const REASON_COMPLAINTS = 'complaints';

    /** Telegram's anti-spam system limited it on its own (often for good). */
    public const REASON_ANTISPAM = 'antispam';

    /** The phone number itself is held suspicious (virtual numbers). */
    public const REASON_NUMBER = 'number';

    /** The account is frozen / blocked for breaking the rules. */
    public const REASON_FROZEN = 'frozen';

    protected $fillable = [
        'telegram_account_id',
        'status',
        'stage',
        'reason',
        'run_id',
        'limited_until',
        'text',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'limited_until' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class, 'telegram_account_id');
    }
}
