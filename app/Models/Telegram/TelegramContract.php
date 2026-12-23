<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A contract of the contracts group: the bot's card and the lawyer's terms.
 * One row is one row of an Excel sheet. The columns are explained in the
 * migration; filled by App\Application\Telegram\Contracts\ContractReader.
 */
class TelegramContract extends Model
{
    public const PARTY_CLIENT = 'Клиент';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'answered_at' => 'datetime',
            'edited_at' => 'datetime',
            'prepayment_percent' => 'integer',
            'prepayment_minimum' => 'boolean',
            'vehicle_after_payment' => 'boolean',
            'rest_percent' => 'integer',
            'rest_days' => 'integer',
            'under_control' => 'boolean',
            'needs_review' => 'boolean',
            'crm_id' => 'integer',
            'crm_sent_at' => 'datetime',
            'crm_flags' => 'array',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TelegramContractMessage::class, 'telegram_contract_id');
    }
}
