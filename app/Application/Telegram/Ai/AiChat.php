<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramOwnerMessage;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What the AI reads before it writes: the person (how to write to them) and
 * the last messages of the private chat, oldest first. Media are named, not
 * described. Never throws: a chat that cannot be read is said to be so, and
 * the AI writes without it.
 *
 * Only Shohruh's own words are shown as words (OwnerMessageLog, his voices
 * with what was written down for them). What our system sent - the
 * penalty, the report copy, the AI's and the free rules' phrases - is named,
 * not quoted (owner, 2026-11-27): the AI took its own earlier texts for his
 * and copied them, so one slip ("Нима гап?" to a Russian speaker, "Умида
 * опа") came back again and again.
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
        $messages = array_values(array_filter(
            array_slice($messages, 0, $limit),
            static fn (mixed $message): bool => is_array($message) && ($message['_'] ?? 'message') === 'message',
        ));
        $kept = $this->kept($person, $messages);

        foreach ($messages as $message) {
            $out = (bool) ($message['out'] ?? false);
            $own = $kept[(int) ($message['id'] ?? 0)] ?? null;

            $text = $out && $own === null ? $this->ours($message) : $this->spoken($own, $this->text($message));

            if ($text === '') {
                continue;
            }

            $at = isset($message['date']) ? Carbon::createFromTimestamp((int) $message['date'])->timezone(config('app.timezone'))->format('d.m H:i') : '';

            $who = match (true) {
                $out && $own !== null => 'Шохрух сам',
                $out => 'Система',
                default => $name,
            };

            $lines[] = '[' . $at . '] ' . $who . ': ' . $text;
        }

        if ($lines === []) {
            return '(переписки ещё нет)';
        }

        return implode("\n", array_reverse($lines));
    }

    /**
     * The person as the AI must know them: everything the card in the base
     * says (role, language, sex, the three marks, the address, the profile)
     * and, from it, one exact rule for «ты» / «вы», for the name and for
     * "опа" / "ака" (owner, 2026-12-09: "опа" to Shohsanam, whom nobody
     * marked older - the rule must leave the AI nothing to guess).
     */
    public function person(OperationUser $person): string
    {
        $language = $person->messageLanguage();
        $address = $person->addressFor($language);
        $profile = trim((string) $person->ai_profile);
        $sex = AiAddress::isWoman($person);
        $woman = $sex === true;
        $younger = AiAddress::younger($person);
        $older = AiAddress::older($person);
        $respectful = AiAddress::respectful($person);
        $call = AiAddress::callName($person);
        $given = $younger ? AiAddress::givenName($person) : null;
        $mark = static fn (bool $on): string => $on ? 'да' : 'нет';
        $pet = '«жигар», «укажоним», «ука», «брат»';

        return implode("\n", array_filter([
            'Человек: ' . trim((string) $person->name) . ' (имя из базы, так к ' . ($woman ? 'ней' : 'нему') . ' не обращаются)',
            'Роль: ' . ($person->isSales() ? 'менеджер по продажам' : 'оператор (ищет машину и перевозчика)'),
            'Язык: ' . ($language === OperationUser::LANGUAGE_UZ ? 'узбекский, пиши кириллицей' : 'русский'),
            'Пол: ' . match ($sex) {
                true => 'женщина',
                false => 'мужчина',
                default => 'не ясно',
            },
            'Отметки в карточке: Старше — ' . $mark((bool) $person->older && ! $younger)
                . ', Уважительно — ' . $mark((bool) $person->respectful && ! $younger)
                . ', Младше (свой) — ' . $mark($younger),
            'Тон: ' . match (true) {
                $younger => 'по-свойски, как к младшей сестре / младшему брату: на «ты» / «сен», коротко, по-доброму — не грубо и без приказов',
                $older => 'на «вы» / «сиз» — человек старше',
                $respectful && $woman && ! $person->respectful => 'на «вы» / «сиз», вежливо и коротко — женщина, никакой отметки нет',
                $respectful => 'на «вы» / «сиз», вежливо и коротко',
                default => 'как в профиле ниже; если там не сказано — просто, на «ты» / «сен» можно',
            },
            'Обращение: ' . match (true) {
                $address !== null => '«' . $address . '» (не в каждом сообщении), другие формы имени не придумывай',
                $given !== null => '«' . $given . '» (редко, не в каждом сообщении)',
                $call !== null => '«' . $call . '» (не в каждом сообщении); голое имя без «' . AiAddress::suffix($woman) . '» — никогда, уменьшительных нет',
                default => 'нет — по имени не называй совсем: ни полным, ни уменьшительным (никаких «Аня», «Фара»)',
            },
            'Нельзя: ' . match (true) {
                $younger && $woman => '«опа», «ака», ' . $pet . ', грубость',
                $younger => '«опа», «ака», грубость',
                $older && $woman => $pet . ', «ака»; «опа» — только вместе с именем из строки «Обращение»',
                $older => $pet . '; «ака» — только вместе с именем из строки «Обращение»',
                $respectful && $woman => '«опа», «апа», «ака», ' . $pet . ', «ты» / «сен» — «Старше» не отмечено, значит «опа» нет',
                $respectful => '«ака», «опа», ' . $pet . ', «ты» / «сен» — просто вежливо на «вы»',
                default => '«ака», «опа» — «Старше» не отмечено',
            } . ($address !== null ? ' (обращение «' . $address . '» из строки выше — можно)' : ''),
            ...$this->lately($person),
            $profile !== '' ? 'Как Шохрух с ' . ($woman ? 'ней' : 'ним') . " общается (по их переписке; если расходится со строками выше — строки выше главнее: пол, «ты» / «вы», обращение и «Нельзя»):\n" . $profile : null,
        ]));
    }

    /**
     * Called a moment ago - not now (AiText checks it too, this only spares
     * a wasted text). The texts themselves are not given (2026-11-27): the
     * AI copied their words; AiText still refuses a repeat.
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

        return $called ? ['Сейчас без обращения: недавно уже звали — ни имени, ни «ака» / «опа», ни «жигар» / «укажоним»'] : [];
    }

    /**
     * The messages of this chat OwnerMessageLog kept: Shohruh's own (typed
     * or spoken) and the voices people sent him, by Telegram message id.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return array<int, TelegramOwnerMessage>
     */
    private function kept(OperationUser $person, array $messages): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $m): int => (int) ($m['id'] ?? 0), $messages)));

        if ($ids === [] || $person->id === null) {
            return [];
        }

        try {
            return TelegramOwnerMessage::query()
                ->where('operation_user_id', $person->id)
                ->whereIn('message_id', $ids)
                ->get()
                ->keyBy(fn (TelegramOwnerMessage $row): int => (int) $row->message_id)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A voice with the words written down for it on the panel.
     */
    private function spoken(?TelegramOwnerMessage $row, string $text): string
    {
        $words = trim((string) $row?->transcript);

        if ($row === null || $words === '' || ! $row->spoken()) {
            return $text;
        }

        return ($row->kind === TelegramOwnerMessage::KIND_VOICE ? '[голосовое] ' : '[видео] ') . '«' . mb_substr($words, 0, self::MESSAGE_LIMIT) . '»';
    }

    /**
     * What our system sent, named rather than quoted: the AI must not take
     * these words for Shohruh's and repeat them.
     *
     * @param array<string, mixed> $message
     */
    private function ours(array $message): string
    {
        $raw = trim((string) ($message['message'] ?? ''));

        if (preg_match('/^(?:🆘|⚠)/u', $raw) === 1 && preg_match('/#([A-Z]{2,5}\d{3,})/u', $raw, $m) === 1) {
            return '[напоминание по #' . $m[1] . ']';
        }

        if (str_starts_with($raw, '📨')) {
            return '[копия отчёта о водителе]';
        }

        $label = $this->text($message);

        if ($label === '') {
            return '';
        }

        return $raw === '' ? $label : '[короткая фраза системы]';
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
