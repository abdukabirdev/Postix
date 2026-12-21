<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person of a mailing (BotBroadcasts).
 *
 * @property int         $id
 * @property int         $broadcast_id
 * @property int         $telegram_user_id
 * @property string      $status      wait / sent / failed / blocked / removed
 * @property int|null    $message_id
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $sent_at
 */
class TelegramBotBroadcastSend extends Model
{
    public const WAIT = 'wait';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const BLOCKED = 'blocked';

    public const REMOVED = 'removed';

    public $timestamps = false;

    protected $fillable = [
        'broadcast_id',
        'telegram_user_id',
        'status',
        'message_id',
        'error',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'broadcast_id' => 'integer',
            'telegram_user_id' => 'integer',
            'message_id' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(TelegramBotBroadcast::class, 'broadcast_id');
    }
}
