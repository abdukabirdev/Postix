<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Application\Telegram\Services\ClientCheckRulesStore;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramClientCheck;
use danog\MadelineProto\SimpleEventHandler;
use Throwable;

/**
 * The AI's words around a penalty: the comment after a burst, the morning
 * greeting before the first one, "это тоже", the nudge after a silence and
 * the call by name.
 *
 * Whether something is said at all stays with the free rules (levels,
 * chances, the card's switches, working hours): they ask here only once
 * they have decided to speak, and only for a text - a voice or a GIF of
 * the person's own answers goes as it is. The penalty itself
 * (PenaltyMessageText) is never the AI's.
 *
 * The AI gets a short summary - the person, the requests of the burst, the
 * last comment, the recent chat - never the penalty's full text.
 */
final class AiPenaltyWriter
{
    public const AREA = 'penalties';

    public const KINDS = ['comment', 'opening', 'follow_up', 'nudge', 'ping', 'reprimand'];

    /**
     * The kinds the AI may let go by with an empty text: the person said
     * they are ill, already answered, will do it - Shohruh would not write
     * again (Zukhra, ill at home, got six texts on 2026-11-23).
     */
    public const MAY_BE_SILENT = ['comment', 'follow_up', 'nudge'];

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'text' => ['type' => 'string'],
        ],
        'required' => ['text'],
        'additionalProperties' => false,
    ];

    private const DAYS = ['воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'];

    public function __construct(
        private readonly AiClient $client,
        private readonly AiSettings $settings,
        private readonly AiPrompts $prompts,
        private readonly AiChat $chat,
        private readonly AiProfiles $profiles,
        private readonly ClientCheckRulesStore $rules,
        private readonly AiExamples $examples,
    ) {}

    /**
     * Null when the area is off or the AI may not be asked now: the free
     * rules go on as before, nothing is written down.
     *
     * @param iterable<TelegramClientCheck> $batch the penalties this message speaks for, oldest first
     * @param list<string>                  $notes more facts for this kind, one per line
     */
    public function draft(
        SimpleEventHandler $telegram,
        int|string $peer,
        string $kind,
        OperationUser $person,
        ?TelegramClientCheck $check,
        iterable $batch = [],
        array $notes = [],
    ): ?AiDraft {
        $mode = $this->settings->effective(self::AREA);

        if ($mode === null) {
            return null;
        }

        /* Once per person without a profile: the AI writes one from the chat. */
        $this->profiles->ensure($telegram, $peer, $person, self::AREA, $mode);

        try {
            $answer = $this->client->ask(
                area: self::AREA,
                kind: $kind,
                mode: $mode,
                system: $this->system(),
                user: $this->question($telegram, $peer, $kind, $person, $check, $batch, $notes),
                schema: self::SCHEMA,
                personId: $person->id,
                subjectType: $check?->id !== null ? 'client_check' : null,
                subjectId: $check?->id,
            );
        } catch (Throwable $e) {
            return new AiDraft($mode, null, null, null, $e->getMessage());
        }

        if ($answer->data === null) {
            return new AiDraft($mode, null, $answer->call, null, $answer->error);
        }

        if (in_array($kind, self::MAY_BE_SILENT, true) && trim((string) ($answer->data['text'] ?? '')) === '') {
            return new AiDraft($mode, null, $answer->call, [...$answer->data, 'silent' => true]);
        }

        [$text, $error] = AiText::check($answer->data['text'] ?? '', $person, AiText::recent($person, $answer->call?->id, AiText::EMOJI_EVERY - 1));

        if ($error !== null) {
            $answer->call?->update([
                'status' => TelegramAiCall::STATUS_FAILED,
                'error' => 'Текст не прошёл проверку: ' . $error,
            ]);
        }

        return new AiDraft($mode, $text, $answer->call, $answer->data, $error);
    }

    /**
     * The penalties' system prompt, cached as a whole.
     *
     * @return list<string>
     */
    public function system(): array
    {
        return [$this->shared() . "\n\n" . $this->prompts->get('penalties')];
    }

    /**
     * What the penalties and the replies share: who Shohruh is and how he
     * writes. His real phrases are not here: each question carries a few
     * of them (AiExamples), not the whole list.
     */
    public function shared(): string
    {
        return $this->prompts->get('common');
    }

    /**
     * @param iterable<TelegramClientCheck> $batch
     * @param list<string>                  $notes
     */
    public function question(
        SimpleEventHandler $telegram,
        int|string $peer,
        string $kind,
        OperationUser $person,
        ?TelegramClientCheck $check,
        iterable $batch,
        array $notes,
    ): string {
        $checks = [];

        foreach ($batch as $one) {
            $checks[] = $one;
        }

        if ($checks === [] && $check !== null) {
            $checks = [$check];
        }

        $lines = ['Вид сообщения: ' . $kind, '', $this->chat->person($person), ''];

        if ($checks !== []) {
            $lines[] = count($checks) > 1 ? 'Напоминания этой пачки (' . count($checks) . ', старые сверху):' : 'Напоминание:';

            foreach ($checks as $one) {
                $lines[] = '- ' . $this->describe($one, $person);
            }
        }

        $last = $this->lastComment($person, $checks);

        /* When, not what: its words were copied into the next texts (2026-11-27). */
        if ($last !== null) {
            $lines[] = 'Наша прошлая фраза по напоминаниям была в ' . $last->sent_at?->format('d.m H:i') . ' — другими словами, чем она.';
        }

        $lines[] = 'Сейчас: ' . self::DAYS[(int) now()->dayOfWeek] . ', ' . now()->format('d.m H:i');

        foreach ($notes as $note) {
            $lines[] = $note;
        }

        $lines[] = '';
        $lines[] = 'Переписка за последние дни (старые сверху; только живые слова — его и Шохруха, наши автоматические сообщения убраны):';
        $lines[] = $this->chat->history($telegram, $peer, $person, hours: (int) config('ai.history_hours', 48));

        $examples = $this->examples->for($person, $kind);

        if ($examples !== '') {
            $lines[] = '';
            $lines[] = $examples;
        }

        $lines[] = '';
        $lines[] = 'Напиши сообщение вида ' . $kind . '.';

        return implode("\n", $lines);
    }

    private function describe(TelegramClientCheck $check, OperationUser $person): string
    {
        $rules = $this->rules->current();
        $role = $person->roleOrDefault();
        $repeat = max(1, (int) $check->repeat_number);
        $parsed = (array) ($check->parsed ?? []);

        return implode(', ', array_filter([
            'запрос #' . ($check->request_number ?? '—'),
            $check->crm_status ? 'статус в Занджире «' . $check->crm_status . '»' : null,
            $repeat . '-й раз подряд (уровень ' . $rules->levelFor($role, $repeat) . ' из ' . max(1, $rules->topLevel($role)) . ')',
            ! empty($parsed['status_limit']) ? 'норма в статусе ' . $parsed['status_limit'] : null,
            ! empty($parsed['time_in_status']) ? 'уже в статусе ' . $parsed['time_in_status'] : null,
        ]));
    }

    /**
     * The latest comment that went to the person before this batch.
     *
     * @param list<TelegramClientCheck> $checks
     */
    private function lastComment(OperationUser $person, array $checks): ?TelegramClientCheck
    {
        try {
            return TelegramClientCheck::query()
                ->where('operation_user_id', $person->id)
                ->whereNotIn('id', array_map(static fn (TelegramClientCheck $c): int => (int) $c->id, $checks))
                ->whereNotNull('comment')
                ->whereNotNull('sent_at')
                ->where('sent_at', '>=', now()->subDays(2))
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->first(['id', 'comment', 'sent_at']);
        } catch (Throwable) {
            return null;
        }
    }
}
