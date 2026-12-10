<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Ai\AiAddress;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramClientCheck;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Penalties one after another and not a word back (owner, 2026-11-27): the
 * system stops talking - no comment, "это тоже", nudge or call by name,
 * only the penalties go. Shohruh does not chase every penalty with a phrase
 * either; a phrase after each one is what gives a bot away.
 *
 * If the silence goes on, ONE reprimand in his manner - never to one
 * marked "Уважение", a light one on «вы» to the older ("Нега жавоб
 * бермайсан? Мен сенга бекорга ёзмаяпман") - once a day per person - and
 * then the penalties alone again.
 *
 * Counted from the start of the day, their last private message, a word or
 * a reaction to a penalty, or Shohruh's own message to them, whichever is
 * latest. client_checks.streak: quiet_after, reprimand_after (0 = off).
 */
final class PenaltyStreak
{
    /**
     * Penalties forwarded to them since they last said anything, today.
     */
    public function ignored(OperationUser $person): int
    {
        try {
            $since = collect([
                now()->startOfDay(),
                $person->last_private_message_at,
                $person->owner_wrote_at,
                TelegramClientCheck::query()->where('operation_user_id', $person->id)->max('replied_at'),
            ])
                ->filter()
                ->map(fn (mixed $at): Carbon => Carbon::parse($at))
                ->max();

            return TelegramClientCheck::query()
                ->where('operation_user_id', $person->id)
                ->whereNotNull('forwarded_at')
                ->where('forwarded_at', '>', $since)
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Enough unanswered penalties today: no words with them any more.
     */
    public function silent(OperationUser $person): bool
    {
        $after = (int) config('client_checks.streak.quiet_after', 3);

        return $after > 0 && $this->ignored($person) >= $after;
    }

    /**
     * The one reprimand of the day is due now.
     */
    public function reprimandDue(OperationUser $person): bool
    {
        $after = (int) config('client_checks.streak.reprimand_after', 5);

        return $after > 0
            && self::mayBeScolded($person)
            && $this->ignored($person) >= $after
            && ! $this->reprimandedToday($person);
    }

    /**
     * Never one marked "Уважение" (owner, 2026-11-27): the penalties alone,
     * no words. The older and women with no mark get a light one on «вы»,
     * like Bakhtiyor and Oybek did.
     */
    public static function mayBeScolded(OperationUser $person): bool
    {
        return AiAddress::younger($person) || ! $person->respectful;
    }

    public function reprimandedToday(OperationUser $person): bool
    {
        try {
            return TelegramClientCheck::query()
                ->where('operation_user_id', $person->id)
                ->where('sent_at', '>=', now()->startOfDay())
                ->where('metrics->reprimand', true)
                ->exists();
        } catch (Throwable) {
            /* Unknown: rather none than a second one. */
            return true;
        }
    }

    /**
     * A reprimand for when the AI is off or its text failed the check:
     * client_checks.streak.reprimands in the person's language and tone.
     */
    public function freeReprimand(OperationUser $person, bool $respectful): ?string
    {
        $sets = (array) config('client_checks.streak.reprimands', []);
        $language = $person->messageLanguage();
        $tone = $respectful ? 'respectful' : 'plain';

        $texts = array_values(array_filter(
            array_map('strval', (array) ($sets[$language][$tone] ?? [])),
            static fn (string $text): bool => trim($text) !== '',
        ));

        return $texts === [] ? null : $texts[array_rand($texts)];
    }
}
