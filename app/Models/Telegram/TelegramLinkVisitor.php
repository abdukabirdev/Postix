<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person following the sender bot's links (by TelegramLinkClick::visitor)
 * who is one of us, or was marked "not ours" by hand. See SenderBotLinkClicks.
 */
class TelegramLinkVisitor extends Model
{
    /** Came from one of our addresses (SenderBotLinkClicks::ourIps). */
    public const BY_IP = 'ip';

    /** Was logged in to the panel in that browser. */
    public const BY_LOGIN = 'login';

    /** Marked in the panel ("It's ours" / "Not ours"). */
    public const BY_HAND = 'manual';

    protected $table = 'telegram_link_visitors';

    protected $primaryKey = 'visitor';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['visitor', 'ours', 'reason', 'user_id'];

    protected function casts(): array
    {
        return [
            'ours' => 'boolean',
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
