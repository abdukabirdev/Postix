<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Models\Telegram\TelegramAiCall;
use Throwable;

/**
 * What the AI wrote for one message, and its journal row.
 *
 *   usable()  live mode and a text that passed the check: send it
 *   used()    it went - the journal says so
 *   free()    it did not (shadow, a failure, a bad text): the journal keeps
 *             what the free rules sent instead, to compare
 *
 * $data is the whole answer (the replies also carry an action and an emoji).
 */
final class AiDraft
{
    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(
        public readonly string $mode,
        public readonly ?string $text,
        public readonly ?TelegramAiCall $call,
        public readonly ?array $data = null,
        public readonly ?string $error = null,
    ) {}

    public function live(): bool
    {
        return $this->mode === AiSettings::MODE_LIVE;
    }

    public function usable(): bool
    {
        return $this->live() && $this->text !== null;
    }

    /**
     * The AI chose to say nothing (live only): nothing goes, the free
     * phrase neither.
     */
    public function silent(): bool
    {
        return $this->live() && ($this->data['silent'] ?? false) === true;
    }

    /**
     * The text as it went sits in the answer as "sent" (the AI's own may have
     * lost a name on the check): AiText::recent() reads it back.
     */
    public function used(): void
    {
        $this->save([
            'used' => true,
            ...($this->text !== null && $this->call !== null ? ['answer' => [...(array) $this->call->answer, 'sent' => $this->text]] : []),
        ]);
    }

    public function free(?string $sent): void
    {
        $this->save(['free_text' => $sent !== null && trim($sent) !== '' ? mb_substr($sent, 0, 2000) : '(ничего не отправлено)']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function save(array $values): void
    {
        try {
            $this->call?->update($values);
        } catch (Throwable) {
            /* Only the journal. */
        }
    }
}
