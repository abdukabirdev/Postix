<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Models\Telegram\OperationUser;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What the AI reads before it writes: the person (how to write to them) and
 * the last messages of the private chat, oldest first, the account's own
 * signed "Шохрух". Media are named, not described. Never throws: a chat
 * that cannot be read is said to be so, and the AI writes without it.
 */
final class AiChat
{
    private const MESSAGE_LIMIT = 300;

    /**
     * @param list<array<string, mixed>>|null $messages messages.getHistory()['messages'] when already fetched
     */
    public function history(SimpleEventHandler $telegram, int|string $peer, OperationUser $person, ?array $messages = null, ?int $limit = null): string
    {
        $limit = max(1, $limit ?? (int) config('ai.history_messages', 12));

        if ($messages === null) {
            try {
                $messages = (array) ($telegram->messages->getHistory([
                    'peer' => $peer,
                    'limit' => $limit,
                ])['messages'] ?? []);
            } catch (Throwable $e) {
                return '(переписку прочитать не удалось)';
            }
        }

        $name = $this->shortName($person);
        $lines = [];

        foreach (array_slice($messages, 0, $limit) as $message) {
            if (! is_array($message) || ($message['_'] ?? 'message') !== 'message') {
                continue;
            }

            $text = $this->text($message);

            if ($text === '') {
                continue;
            }

            $at = isset($message['date']) ? Carbon::createFromTimestamp((int) $message['date'])->timezone(config('app.timezone'))->format('d.m H:i') : '';

            $lines[] = '[' . $at . '] ' . (($message['out'] ?? false) ? 'Шохрух' : $name) . ': ' . $text;
        }

        if ($lines === []) {
            return '(переписки ещё нет)';
        }

        return implode("\n", array_reverse($lines));
    }

    /**
     * The person as the AI must know them: role, language, tone, how they
     * are called, and the profile written for them.
     */
    public function person(OperationUser $person): string
    {
        $language = $person->messageLanguage();
        $address = $person->addressFor($language);
        $profile = trim((string) $person->ai_profile);

        return implode("\n", array_filter([
            'Человек: ' . trim((string) $person->name) . ' (имя из CRM, так к нему не обращаются)',
            'Роль: ' . ($person->isSales() ? 'менеджер по продажам' : 'оператор (ищет машину и перевозчика)'),
            'Язык: ' . ($language === OperationUser::LANGUAGE_UZ ? 'узбекский, пиши кириллицей' : 'русский'),
            'Тон: ' . ($person->respectful ? 'уважительно, на «вы» / «сиз» — человек старше' : 'просто, на «ты» / «сен» можно'),
            'Обращение: ' . ($address !== null ? '«' . $address . '» (не в каждом сообщении)' : 'нет — не обращайся по имени'),
            $profile !== '' ? "Как Шохрух с ним общается (по их переписке; если расходится со строками выше — верь этому):\n" . $profile : null,
        ]));
    }

    /**
     * @param array<string, mixed> $message
     */
    private function text(array $message): string
    {
        $text = trim((string) ($message['message'] ?? ''));
        $media = is_array($message['media'] ?? null) ? (string) ($message['media']['_'] ?? '') : '';

        $label = match (true) {
            $media === '' || $media === 'messageMediaEmpty' || $media === 'messageMediaWebPage' => null,
            $media === 'messageMediaPhoto' => '[фото]',
            $media === 'messageMediaDocument' => $this->documentLabel((array) $message['media']),
            default => '[вложение]',
        };

        $text = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, self::MESSAGE_LIMIT);

        return trim(($label ?? '') . ' ' . $text);
    }

    /**
     * @param array<string, mixed> $media
     */
    private function documentLabel(array $media): string
    {
        foreach ((array) ($media['document']['attributes'] ?? []) as $attribute) {
            $type = (string) ($attribute['_'] ?? '');

            if ($type === 'documentAttributeAudio') {
                return ($attribute['voice'] ?? false) ? '[голосовое]' : '[аудио]';
            }

            if ($type === 'documentAttributeSticker') {
                return '[стикер]';
            }

            if ($type === 'documentAttributeAnimated') {
                return '[GIF]';
            }

            if ($type === 'documentAttributeVideo') {
                return ($attribute['round_message'] ?? false) ? '[видеосообщение]' : '[видео]';
            }
        }

        return '[файл]';
    }

    /**
     * "PULATOV AFZAL AHMADJON O'G'LI" signs as "Afzal": the second word of
     * a CRM name is the given name.
     */
    private function shortName(OperationUser $person): string
    {
        $words = preg_split('/\s+/u', trim((string) $person->name)) ?: [];
        $given = $words[1] ?? $words[0] ?? 'Сотрудник';

        return mb_convert_case(mb_strtolower($given), MB_CASE_TITLE);
    }
}
