<?php

declare(strict_types=1);

namespace App\Application\Telegram\Support;

use App\Models\Telegram\TelegramBotOwedReply;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Answers the bots owe (the owner, 12-21, after prod lost Telegram for
 * five minutes - "cURL error 7 ... Connection refused" - and five /start
 * presses went unanswered for good): "пусть он ждёт, пока норм не станет,
 * и ответит позже - нажал 5 раз старт, бот 1 раз ответит, и всё".
 *
 * A person's message that could not be answered because Telegram was out
 * of reach leaves one row per person (owe()); every later press only moves
 * the row to the newest message. Each minute the bot's own command tries
 * the rows that are due (retry()): answered - the row goes; out of reach
 * again - the gap grows and the run stops (the others would fail too).
 * Answered in the meantime (the person wrote again and got the answer):
 * the row goes too (settle()). Given up after a day.
 */
final class BotOwedReplies
{
    /** The gaps between the tries, minutes; the last one repeats. */
    private const GAPS = [1, 1, 2, 3, 5, 10, 15, 30, 60];

    /** Not answered within this many hours: too late to answer. */
    private const FOR_HOURS = 24;

    public function owe(string $bot, int $userId, int $chatId, ?int $updateRef, string $error): void
    {
        $row = TelegramBotOwedReply::query()->firstOrNew(['bot' => $bot, 'telegram_user_id' => $userId]);

        $row->fill([
            'chat_id' => $chatId,
            'update_ref' => $updateRef ?? $row->update_ref,
            'error' => mb_substr($error, 0, 255),
        ]);

        if (! $row->exists) {
            $row->fill(['tries' => 0, 'next_at' => now()->addMinute()]);
            Log::info('Bot answer owed', ['bot' => $bot, 'user_id' => $userId, 'error' => mb_substr($error, 0, 120)]);
        }

        $row->save();
    }

    /** The person got an answer: nothing owed any more. */
    public function settle(string $bot, int $userId): void
    {
        TelegramBotOwedReply::query()->where('bot', $bot)->where('telegram_user_id', $userId)->delete();
    }

    /**
     * The owed answers that are due, oldest first. $answer gives one: true
     * - it went, false - Telegram is still out of reach.
     *
     * @param Closure(TelegramBotOwedReply): bool $answer
     *
     * @return int answered
     */
    public function retry(string $bot, Closure $answer, int $limit = 30): int
    {
        TelegramBotOwedReply::query()
            ->where('bot', $bot)
            ->where('created_at', '<', now()->subHours(self::FOR_HOURS))
            ->get()
            ->each(static function (TelegramBotOwedReply $row): void {
                Log::warning('Bot answer given up', ['bot' => $row->bot, 'user_id' => $row->telegram_user_id, 'tries' => $row->tries, 'error' => $row->error]);
                $row->delete();
            });

        $rows = TelegramBotOwedReply::query()
            ->where('bot', $bot)
            ->where('next_at', '<=', now())
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        $answered = 0;

        foreach ($rows as $row) {
            try {
                $went = $answer($row);
            } catch (Throwable $e) {
                Log::error('Bot owed answer failed', ['bot' => $bot, 'user_id' => $row->telegram_user_id, 'error' => $e->getMessage()]);
                $went = true;
            }

            if ($went) {
                $row->delete();
                $answered++;

                Log::info('Bot owed answer sent', ['bot' => $bot, 'user_id' => $row->telegram_user_id, 'tries' => $row->tries + 1]);

                continue;
            }

            $tries = $row->tries + 1;
            $row->forceFill([
                'tries' => $tries,
                'next_at' => now()->addMinutes(self::GAPS[min($tries, count(self::GAPS) - 1)]),
            ])->save();

            /* Still out of reach: the others would fail the same way. */
            break;
        }

        return $answered;
    }
}
