<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of the sender bot's dialog with a person: what they wrote or
 * pressed (in; to_admin - written to the admin), or what the admin answered
 * or the bot itself said (out; via bot / panel / auto). See SenderBotChat
 * and SenderBotTranscript.
 */
class TelegramSenderBotMessage extends Model
{
    public const UPDATED_AT = null;

    public const IN = 'in';

    public const OUT = 'out';

    public const VIA_BOT = 'bot';

    public const VIA_PANEL = 'panel';

    /** The bot's own answer. */
    public const VIA_AUTO = 'auto';

    /** A button the person pressed (kind of an "in" row). */
    public const KIND_BUTTON = 'button';

    /** The bot copied a message, its content unknown (kind of an "out" row). */
    public const KIND_COPY = 'copy';

    protected $table = 'telegram_sender_bot_messages';

    protected $fillable = [
        'sender_bot_user_id',
        'direction',
        'kind',
        'to_admin',
        'text',
        'file_id',
        'buttons',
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
            'to_admin' => 'boolean',
            'buttons' => 'array',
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
