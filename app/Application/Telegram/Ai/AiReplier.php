<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Application\Telegram\Services\DeveloperAlerts;
use App\Application\Telegram\Services\PersonQuiet;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramClientCheck;
use danog\MadelineProto\SimpleEventHandler;
use Throwable;

/**
 * The AI reads a person's private message and says what Shohruh would do:
 *
 *   reply  a few words back (AiDraft::$text)
 *   react  an emoji under their message (AiDraft::$text is the emoji)
 *   leave  nothing: the message stays unread for Shohruh himself
 *          (AiDraft::$text is "")
 *
 * In doubt it leaves (the prompt says so); a reply that fails the text
 * check is no decision - the free rules answer.
 *
 * Something for the boss himself - a problem, a request, a complaint, "I
 * cannot change the status" (owner, 2026-11-27: Kim Elena's "do not let a
 * rate be given without the term extended" got "Поняли, спасибо" and was
 * lost) - is left unread, never thanked for, and told to the developer
 * (DeveloperAlerts) with the AI's one line of what it is about.
 */
final class AiReplier
{
    public const AREA = 'replies';

    public const EMOJI = ['👍', '👌', '🔥', '🤝', '❤', '🙏', '👏'];

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'action' => ['type' => 'string', 'enum' => ['reply', 'react', 'leave']],
            'text' => ['type' => 'string'],
            'emoji' => ['type' => 'string', 'enum' => ['', ...self::EMOJI]],
            'reason' => ['type' => 'string'],
            /* The person said they are ill or away (day), or on it now (hour): PersonQuiet. */
            'quiet' => ['type' => 'string', 'enum' => ['', PersonQuiet::HOUR, PersonQuiet::DAY]],
            /* For the boss: what it is about in one line; "" - nothing of the kind. */
            'important' => ['type' => 'string'],
        ],
        'required' => ['action', 'text', 'emoji', 'reason', 'quiet', 'important'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private readonly AiClient $client,
        private readonly AiSettings $settings,
        private readonly AiPrompts $prompts,
        private readonly AiChat $chat,
        private readonly AiProfiles $profiles,
        private readonly AiPenaltyWriter $writer,
        private readonly AiExamples $examples,
    ) {}

    /**
     * Null when the area is off or the AI may not be asked now.
     *
     * @param bool $threatened the penalty's comment asked whether to hand the request to someone else
     */
    public function decide(
        SimpleEventHandler $telegram,
        int $peer,
        OperationUser $person,
        string $text,
        ?TelegramClientCheck $penalty,
        bool $greetedToday,
        bool $threatened,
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
                kind: 'reply',
                mode: $mode,
                system: $this->system(),
                user: $this->question($telegram, $peer, $person, $text, $penalty, $greetedToday, $threatened),
                schema: self::SCHEMA,
                personId: $person->id,
                subjectType: $penalty !== null ? 'client_check' : null,
                subjectId: $penalty?->id,
            );
        } catch (Throwable $e) {
            return new AiDraft($mode, null, null, null, $e->getMessage());
        }

        $data = $answer->data;

        if ($data === null) {
            return new AiDraft($mode, null, $answer->call, null, $answer->error);
        }

        $important = trim((string) ($data['important'] ?? ''));

        if ($important !== '') {
            $data['action'] = 'leave';
            $this->tell($person, $text, $important, $penalty);
        }

        [$out, $error] = match ($data['action'] ?? null) {
            'reply' => AiText::check($data['text'] ?? '', $person, AiText::recent($person, $answer->call?->id, AiText::EMOJI_EVERY - 1)),
            'react' => in_array($data['emoji'] ?? '', self::EMOJI, true) ? [$data['emoji'], null] : [null, 'Реакция без эмодзи из списка'],
            'leave' => ['', null],
            default => [null, 'Нет действия'],
        };

        if ($error !== null) {
            $answer->call?->update([
                'status' => TelegramAiCall::STATUS_FAILED,
                'error' => 'Ответ не прошёл проверку: ' . $error,
            ]);
        }

        /*
         * Ill, away, on it: only the penalties go to them for a while. Live
         * only - the shadow changes nothing.
         */
        if ($mode === AiSettings::MODE_LIVE && in_array($data['quiet'] ?? '', [PersonQuiet::HOUR, PersonQuiet::DAY], true)) {
            app(PersonQuiet::class)->rest($person, (string) $data['quiet'], (string) ($data['reason'] ?? ''));
        }

        return new AiDraft($mode, $out, $answer->call, $data, $error);
    }

    /**
     * The message as it is, what it is about, who and which request.
     */
    private function tell(OperationUser $person, string $text, string $important, ?TelegramClientCheck $penalty): void
    {
        $context = ['Кто' => $person->name];

        if (filled($person->telegram_username)) {
            $context['Чат'] = 'https://t.me/' . ltrim((string) $person->telegram_username, '@');
        }

        if ($penalty !== null && filled($penalty->request_number)) {
            $context['Запрос'] = '#' . $penalty->request_number;
        }

        app(DeveloperAlerts::class)->report(
            kind: 'ai_important',
            title: 'Важное от ' . $person->name,
            details: '«' . mb_substr(trim($text), 0, 1500) . "»\n\nСуть: " . mb_substr($important, 0, 300)
                . "\nИИ не ответил, сообщение осталось непрочитанным.",
            context: $context,
            about: $person->id . ':' . md5($text),
        );
    }

    /**
     * @return list<string>
     */
    public function system(): array
    {
        return [$this->writer->shared() . "\n\n" . $this->prompts->get('replies')];
    }

    public function question(
        SimpleEventHandler $telegram,
        int $peer,
        OperationUser $person,
        string $text,
        ?TelegramClientCheck $penalty,
        bool $greetedToday,
        bool $threatened,
    ): string {
        $lines = [$this->chat->person($person), ''];

        if ($penalty !== null) {
            $lines[] = 'Это ответ на напоминание по запросу #' . ($penalty->request_number ?? '—')
                . ' (' . max(1, (int) $penalty->repeat_number) . '-й раз подряд'
                . ($penalty->crm_status ? ', статус в Занджире «' . $penalty->crm_status . '»' : '') . ').';

            if (trim((string) $penalty->comment) !== '') {
                $lines[] = 'С напоминанием ушла наша короткая фраза.';
            }

            if ($threatened) {
                $lines[] = 'Последнее напоминание было жёстким: спросили, не отдать ли запрос другому. На «ок» не благодарить.';
            }
        }

        $lines[] = 'Сегодня уже здоровались: ' . ($greetedToday ? 'да' : 'нет');
        $lines[] = 'Сейчас: ' . now()->format('d.m H:i');
        $lines[] = '';
        $lines[] = 'Переписка за последние дни (старые сверху, последнее — его новое сообщение; только живые слова — его и Шохруха, наши автоматические сообщения убраны):';
        $lines[] = $this->chat->history($telegram, $peer, $person, hours: (int) config('ai.history_hours', 48));
        $lines[] = '';

        $examples = $this->examples->for($person, 'reply');

        if ($examples !== '') {
            $lines[] = $examples;
            $lines[] = '';
        }

        $lines[] = 'Его новое сообщение: «' . mb_substr($text, 0, 1000) . '»';
        $lines[] = 'important: если он пишет то, что должен решить сам Шохрух, — проблему, просьбу к руководителю, жалобу, '
            . 'не может что-то сделать в Занджире, просит поменять правило или порядок, сообщает о сбое, — '
            . 'одна строка сути для Шохруха по-русски; тогда action — leave и никакого «Поняли, спасибо». '
            . 'Обычный ответ на напоминание («ок», «сейчас», «поменяла статус», «машины нет») — important пустой.';
        $lines[] = 'Что сделать: reply, react или leave?';

        return implode("\n", $lines);
    }
}
