<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time a cargo request went into the groups: when, into how many, how
 * many copies got there, and its CRM status just before.
 */
class TelegramSenderBotCargoRound extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'cargo_id',
        'sender_bot_post_id',
        'round',
        'groups',
        'copies',
        'crm_status',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'cargo_id' => 'integer',
            'sender_bot_post_id' => 'integer',
            'round' => 'integer',
            'groups' => 'integer',
            'copies' => 'integer',
            'crm_status' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function cargo(): BelongsTo
    {
        return $this->belongsTo(TelegramSenderBotCargo::class, 'cargo_id');
    }
}
