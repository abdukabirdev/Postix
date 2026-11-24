<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramClientCheck;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fewer words to a person (2026-11-23, the first day of the AI's texts):
 *
 * - gap(): one phrase with the penalties in phrase_gap_minutes - Shadiyeva
 *   got five "и эти тоже" at 14:10; the penalties go, the words wait.
 * - resting(): the person said they are ill, away, or already on it (the
 *   AI reads it in their message, AiReplier) - until quiet_until only the
 *   penalties go to them: no comment, greeting, nudge or call by name.
 *   Zukhra wrote "болею" at 10:01 and got six texts after it.
 */
final class PersonQuiet
{
    public const HOUR = 'hour';

    public const DAY = 'day';

    public function gap(OperationUser $person): bool
    {
        $minutes = (int) config('client_checks.phrase_gap_minutes', 10);

        if ($minutes <= 0) {
            return false;
        }

        return TelegramClientCheck::query()
            ->where('operation_user_id', $person->id)
            ->whereNotNull('comment')
            ->where('comment', '!=', '')
            ->where('sent_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    public function resting(OperationUser $person): bool
    {
        return $person->quiet_until !== null && $person->quiet_until->isFuture();
    }

    /**
     * Quiet for the hour, or for the rest of the day.
     */
    public function rest(OperationUser $person, string $span, string $why = ''): void
    {
        $until = match ($span) {
            self::HOUR => now()->addHour(),
            self::DAY => now()->endOfDay(),
            default => null,
        };

        if ($until === null || ($person->quiet_until !== null && $person->quiet_until->greaterThanOrEqualTo($until))) {
            return;
        }

        try {
            $person->forceFill(['quiet_until' => $until])->save();

            Log::info('Person is left alone: only the penalties go', [
                'operation_user_id' => $person->id,
                'until' => $until->toIso8601String(),
                'why' => mb_substr($why, 0, 200),
            ]);
        } catch (Throwable $e) {
            Log::warning('Person quiet could not be noted', ['operation_user_id' => $person->id, 'error' => $e->getMessage()]);
        }
    }
}
