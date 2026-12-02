<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of the sender bot's conversation with a person: what they
 * wrote to the bot (in), or what the admin answered (out). See
 * SenderBotChat.
 */
class TelegramSenderBotMessage extends Model
{
    public const UPDATED_AT = null;

    public const IN = 'in';

    public const OUT = 'out';

    public const VIA_BOT = 'bot';

    public const VIA_PANEL = 'panel';

    protected $table = 'telegram_sender_bot_messages';

    protected $fillable = [
        'sender_bot_user_id',
        'direction',
        'kind',
        'text',
        'file_id',
        'chat_message_id',
        'admin_message_id',
        'admin_header_id',
        'via',
        'error',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'chat_message_id' => 'integer',
            'admin_message_id' => 'integer',
            'admin_header_id' => 'integer',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramSenderBotUser::class, 'sender_bot_user_id');
    }

    /** What people wrote that the admin has not seen yet. */
    public function scopeUnread(Builder $query): Builder
    {
        return $query->where('direction', self::IN)->whereNull('read_at');
    }
}
