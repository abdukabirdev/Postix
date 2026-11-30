<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Проверить спам" for an account a listener holds: no other process may
 * open its session, so the listener itself writes /start to @SpamBot and
 * reads the answer on its next ticks. The answer is kept like every other
 * (SpamBotCheck::keepAnswer), so the sessions page shows it the same way.
 *
 * $telegram is the account's API (the listener's handler itself).
 */
final class ListenerSpamCheck
{
    /** How long the bot's answer is waited for, seconds. */
    private const ANSWER_WAIT = 40;

    private const BOT = '@SpamBot';

    public function ask(int $accountId): void
    {
        Cache::put($this->key($accountId), ['state' => 'asked'], 600);
    }

    public function asking(int $accountId): bool
    {
        return Cache::has($this->key($accountId));
    }

    public function tick(object $telegram, int $accountId): void
    {
        $state = Cache::get($this->key($accountId));

        if (! is_array($state)) {
            return;
        }

        try {
            if (($state['state'] ?? '') === 'asked') {
                $telegram->messages->sendMessage(['peer' => self::BOT, 'message' => '/start']);

                Cache::put($this->key($accountId), ['state' => 'sent', 'sent_at' => now()->getTimestamp()], 600);

                return;
            }

            $sentAt = (int) ($state['sent_at'] ?? 0);

            $history = (array) $telegram->messages->getHistory([
                'peer' => self::BOT,
                'offset_id' => 0,
                'offset_date' => 0,
                'add_offset' => 0,
                'limit' => 5,
                'max_id' => 0,
                'min_id' => 0,
                'hash' => 0,
            ]);

            foreach ((array) ($history['messages'] ?? []) as $message) {
                if (! is_array($message) || ($message['_'] ?? null) !== 'message' || ! empty($message['out'])) {
                    continue;
                }

                $text = trim((string) ($message['message'] ?? ''));

                if ((int) ($message['date'] ?? 0) >= $sentAt - 5 && $text !== '') {
                    SpamBotCheck::keepAnswer($accountId, $text);
                    Cache::forget($this->key($accountId));

                    return;
                }
            }

            if (now()->getTimestamp() > $sentAt + self::ANSWER_WAIT) {
                SpamBotCheck::keepAnswer($accountId, null, 'No answer from @SpamBot in ' . self::ANSWER_WAIT . ' s');
                Cache::forget($this->key($accountId));
            }
        } catch (Throwable $e) {
            SpamBotCheck::keepAnswer($accountId, null, mb_substr($e->getMessage(), 0, 500));
            Cache::forget($this->key($accountId));
        }
    }

    private function key(int $accountId): string
    {
        return "spambot:listener:{$accountId}";
    }
}
