<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One visit of our page /t/{name} (a link of the sender bot's posts), or
 * one press of its button on to Telegram, or its going on by itself after
 * a moment (auto). See SenderBotLinkClicks.
 */
class TelegramLinkClick extends Model
{
    public const STEP_OPEN = 'open';

    public const STEP_GO = 'go';

    /** The page sent them on to Telegram by itself, no press (the owner, 12-03). */
    public const STEP_AUTO = 'auto';

    public const UPDATED_AT = null;

    protected $table = 'telegram_link_clicks';

    protected $fillable = [
        'step',
        'name',
        'kind',
        'start',
        'post_id',
        'group_id',
        'visitor',
        'ip',
        'user_agent',
        'is_bot',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'post_id' => 'integer',
            'group_id' => 'integer',
            'is_bot' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(TelegramSenderBotPost::class, 'post_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TelegramSenderBotGroup::class, 'group_id');
    }
}
