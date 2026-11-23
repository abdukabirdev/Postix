<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\OperationUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Шохрух начал - не трогай" (2026-11-20): once the owner of the account
 * writes to a person himself, the automatic talk in that chat stands back -
 * no comment after a penalty, no greeting, nudge or call by name, no answer
 * to their messages, from the free rules and the AI alike - for
 * ai.owner_quiet_minutes after his last message there. The penalties
 * themselves still go: they are the CRM's, not talk.
 *
 * His message is told from ours by OwnMessages. Only the account that
 * writes to the person (DutyOwners) counts: his talk from another account
 * is another chat.
 */
final class OwnerTakeover
{
    /** How old an outgoing message may be and still be read as the owner's. */
    private const FRESH_SECONDS = 120;

    /**
     * An outgoing private message of the account $listenerKey to $chatId,
     * sent at $date (a unix time; 0 = now). Returns the person when it was
     * the owner's own.
     *
     * Only a fresh one counts: Telegram catching up after a restart may
     * hand back our own messages of minutes ago, whose marks are gone.
     *
     * $byHand: already known to be his (a voice without a media mark of
     * ours, OwnMessages::takeMedia()) - a text of ours sent a moment
     * before does not make it ours.
     */
    public function outgoing(int $chatId, ?string $listenerKey, int $date = 0, bool $byHand = false): ?OperationUser
    {
        if ($chatId <= 0 || $this->minutes() <= 0) {
            return null;
        }

        $at = $date > 0 ? Carbon::createFromTimestamp($date)->timezone(config('app.timezone')) : now();

        if ($at->lessThan(now()->subSeconds(self::FRESH_SECONDS))) {
            return null;
        }

        try {
            $person = OperationUser::query()->where('telegram_id', $chatId)->first();

            if ($person === null) {
                return null;
            }

            if (app(DutyOwners::class)->penaltyOwner($person->roleOrDefault()) !== $listenerKey) {
                return null;
            }

            if (! $byHand && OwnMessages::recent($chatId, $person->telegramUsername())) {
                return null;
            }

            $person->forceFill(['owner_wrote_at' => $at->greaterThan(now()) ? now() : $at])->save();

            Log::info('Owner wrote by hand: the automatic talk stands back', [
                'operation_user_id' => $person->id,
                'minutes' => $this->minutes(),
            ]);

            return $person;
        } catch (Throwable $e) {
            Log::warning('Owner takeover could not be noted', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Whether the owner is talking with $person himself now.
     */
    public function active(OperationUser $person): bool
    {
        $minutes = $this->minutes();

        return $minutes > 0
            && $person->owner_wrote_at !== null
            && $person->owner_wrote_at->greaterThan(now()->subMinutes($minutes));
    }

    public function minutes(): int
    {
        return max(0, (int) config('ai.owner_quiet_minutes', 180));
    }
}
