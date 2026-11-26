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
        $woman = AiAddress::isWoman($person) === true;
        $respectful = AiAddress::respectful($person);
        $older = AiAddress::older($person);
        $call = AiAddress::callName($person);

        return implode("\n", array_filter([
            'Человек: ' . trim((string) $person->name) . ' (имя из базы, так к ' . ($woman ? 'ней' : 'нему') . ' не обращаются)',
            'Роль: ' . ($person->isSales() ? 'менеджер по продажам' : 'оператор (ищет машину и перевозчика)'),
            'Язык: ' . ($language === OperationUser::LANGUAGE_UZ ? 'узбекский, пиши кириллицей' : 'русский'),
            $woman ? 'Пол: женщина — только на «вы» / «сиз», никаких «жигар», «укажоним», «ука», «ака», «брат»' : null,
            'Тон: ' . match (true) {
                $older => 'уважительно, на «вы» / «сиз» — человек старше; никаких «жигар», «укажоним», «ука», «брат»',
                $respectful => 'уважительно, на «вы» / «сиз»; без «ака», «опа», «жигар», «укажоним» — просто вежливо на «вы»',
                default => 'как в профиле ниже; если там не сказано — просто, на «ты» / «сен» можно',
            },
            'Обращение: ' . match (true) {
                $address !== null => '«' . $address . '» (не в каждом сообщении), другие формы имени не придумывай',
                $call !== null => '«' . $call . '» (не в каждом сообщении); голое имя без «' . AiAddress::suffix($woman) . '» — никогда, уменьшительных нет',
                $respectful => 'нет — по имени не называй совсем и без «ака» / «опа», просто на «вы»',
                default => 'нет — не называй по имени совсем: ни полным, ни уменьшительным (никаких «Аня», «Фара»)',
            },
            ...$this->lately($person),
            $profile !== '' ? 'Как Шохрух с ' . ($woman ? 'ней' : 'ним') . " общается (по их переписке; если расходится со строками выше — верь этому, но пол, «вы» и обращение из строк выше главнее):\n" . $profile : null,
        ]));
    }

    /**
     * What went to them lately: called a moment ago - not now; and the words
     * not to say again (AiText checks both, this only spares a wasted text).
     *
     * @return list<string>
     */
    private function lately(OperationUser $person): array
    {
        $recent = AiText::recent($person);

        if ($recent === []) {
            return [];
        }

        $called = array_filter(
            array_slice($recent, 0, AiText::ADDRESS_EVERY - 1),
            static fn (string $sent): bool => AiText::addressed($sent, $person),
        ) !== [];

        return [
            ...($called ? ['Сейчас без обращения: недавно уже звали — ни имени, ни «ака» / «опа», ни «жигар» / «укажоним»'] : []),
            'Наши последние сообщения ' . (AiAddress::isWoman($person) === true ? 'ей' : 'ему') . ' (не повторяй их слова и начало): '
                . implode(' / ', array_map(static fn (string $sent): string => '«' . mb_substr($sent, 0, 80) . '»', array_slice($recent, 0, 3))),
        ];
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
