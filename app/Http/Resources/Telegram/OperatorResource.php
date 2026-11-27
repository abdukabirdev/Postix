<?php

declare(strict_types=1);

namespace App\Http\Resources\Telegram;

use App\Models\Telegram\OperationUser;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

final class OperatorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'name' => $this->name,

            'name_normalized' => $this->name_normalized,

            'role' => $this->roleOrDefault(),

            /*
             * null = the role's default; message_language is what is used.
             */
            'language' => $this->language,

            'message_language' => $this->messageLanguage(),

            'respectful' => (bool) $this->respectful,
            'older' => (bool) $this->older,
            'younger' => (bool) $this->younger,

            /*
             * {"uz": "Ali aka", "ru": "Али ака"}; a language left out has
             * none.
             */
            'address' => (object) ($this->address ?? []),

            /*
             * How Shohruh talks with them, for the AI; null when nobody wrote it.
             */
            'ai_profile' => $this->ai_profile,

            'telegram_username' => $this->telegramUsername(),

            'telegram_id' => $this->telegram_id,

            'dm_enabled' => (bool) $this->dm_enabled,

            /*
             * {"penalties_enabled": true, ...}: OperationUser::MESSAGE_SWITCHES.
             */
            'switches' => (object) array_map(
                fn (string $switch): bool => ($this->getAttribute($switch) ?? true) !== false,
                array_combine(OperationUser::MESSAGE_SWITCHES, OperationUser::MESSAGE_SWITCHES),
            ),

            /*
             * What the page actually needs to answer "will this operator get
             * the next report?" - both switches plus a reachable peer.
             */
            'can_receive_dm' => $this->canReceiveDirectMessages(),

            'has_telegram_peer' => $this->hasTelegramPeer(),

            'dm_last_sent_at' => $this->dm_last_sent_at,

            'dm_last_error' => $this->dm_last_error,

            'drivers_count' => (int) ($this->drivers_count ?? 0),

            'checks_count' => (int) ($this->checks_count ?? 0),

            /*
             * CRM penalties (client checks) the person was named in.
             */
            'penalties_count' => (int) ($this->penalties_count ?? 0),

            'last_penalty_at' => $this->last_penalty_at
                ? Carbon::parse($this->last_penalty_at)
                : null,

            /*
             * Nothing points at the row yet, so deleting it detaches nothing.
             */
            'deletable' => (int) ($this->drivers_count ?? 0) === 0
                && (int) ($this->checks_count ?? 0) === 0
                && (int) ($this->penalties_count ?? 0) === 0,

            'created_at' => $this->created_at,

            'updated_at' => $this->updated_at,
        ];
    }
}
