<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person wrote in the contracts group, as it was.
 */
class TelegramContractMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_lawyer' => 'boolean',
            'written_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(TelegramContract::class, 'telegram_contract_id');
    }
}
