<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use App\Enums\QueryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One cargo request by its number (custom_id, e.g. EGS22552): its status in
 * the CRM, how many times and when the sender bot posted it, when it was
 * taken out of the groups (SenderBotCrm).
 */
class TelegramSenderBotCargo extends Model
{
    protected $fillable = [
        'custom_id',
        'sender_bot_post_id',
        'crm_query_id',
        'crm_status',
        'crm_checked_at',
        'crm_error',
        'rounds',
        'copies',
        'first_sent_at',
        'last_sent_at',
        'removed_at',
        'removed_status',
    ];

    protected function casts(): array
    {
        return [
            'sender_bot_post_id' => 'integer',
            'crm_query_id' => 'integer',
            'crm_status' => 'integer',
            'crm_checked_at' => 'datetime',
            'rounds' => 'integer',
            'copies' => 'integer',
            'first_sent_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'removed_at' => 'datetime',
            'removed_status' => 'integer',
        ];
    }

    public function sentRounds(): HasMany
    {
        return $this->hasMany(TelegramSenderBotCargoRound::class, 'cargo_id');
    }

    public function status(): ?QueryStatus
    {
        return $this->crm_status === null ? null : QueryStatus::tryFrom($this->crm_status);
    }
}
