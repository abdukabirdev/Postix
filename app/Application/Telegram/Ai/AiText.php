<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Application\Telegram\Services\UzbekScript;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use Throwable;

/**
 * The check every text of the AI passes before it may go to a person.
 *
 * A text that fails is not sent: the free rules answer instead, and the
 * journal says why (AiDraft).
 */
final class AiText
{
    /** Words that must never reach the person ("штраф" was taken out of the penalties on 2026-11-05). */
    private const FORBIDDEN = '/штраф|жарима|jarima|shtraf|<|>|https?:|www\.|@|\+/iu';

    /**
     * «Ты» / «сен»: the pronoun, and the singular asks Shohruh's texts use
     * ("глянь", "поменяй", "бер", "ёз"). Their «вы» forms end in -те / -инг
     * and do not match.
     */
    private const PLAIN_YOU = '/(?<!\p{L})(?:ты|тебя|тебе|тобой|твой|твоя|твоё|твое|твои|твоих|глянь|поменяй|обнови|посмотри|напиши|ответь|скинь|сделай|проверь|кинь|исправь|дай|сен|сенга|сени|сенинг|сендан|ёз|бер|юбор|қара|кара|ташла|ўзгартир|узгартир)(?!\p{L})/iu';

    /** A person is called (name, "ака", "укажоним", the set address) at most once in this many messages. */
    public const ADDRESS_EVERY = 4;

    /** A text may not repeat any of this many last ones word for word (request numbers aside). */
    public const REPEAT_WINDOW = 5;

    /** An emoji at most once in this many texts to a person; check() needs this many minus one recent ones. */
    public const EMOJI_EVERY = 100;

    private const EMOJI = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]+/u';

    /** Patronymic words of a CRM name: never how a person is called. */
    private const NOT_NAMES = ['ogli', "o'g'li", "o'gli", "og'li", 'qizi', 'kizi', 'угли', 'ўғли', 'қизи', 'кизи'];

    /**
     * Words that open a text with a comma and are not a name ("Ок, спасибо",
     * "Ассалому, ...").
     */
    private const NOT_CALLING = [
        'ок', 'окей', 'ok', 'okay', 'хорошо', 'ладно', 'да', 'нет', 'спасибо', 'рахмат', 'раҳмат', 'салом', 'ассалому',
        'привет', 'здравствуйте', 'добрый', 'ака', 'апа', 'опа', 'жигар', 'укажоним', 'ну', 'так', 'вот', 'ха', 'ҳа', 'хоп',
        'ҳоп', 'майли', 'яхши', 'зўр', 'топ', 'тамом', 'кстати', 'ой', 'давай', 'давайте', 'отлично', 'супер', 'понял',
        'поняла', 'тушундим', 'тушунарли', 'бўлди', 'болди', 'илтимос', 'пожалуйста', 'извините', 'кечирасиз', 'сэнк', 'аа',
        'ааа', 'хўп', 'хоп', 'жигарим', 'акажон', 'укам', 'брат', 'кани', 'қани', 'ҳали', 'хали', 'яна', 'энди', 'бугун',
    ];

    /**
     * The text as it goes, or the reason it may not: [text|null, error|null].
     *
     * $recent: what went to this person lately, newest first (recent()).
     *
     * @param  list<string>  $recent
     * @return array{0: string|null, 1: string|null}
     */
    public static function check(mixed $text, OperationUser $person, array $recent = []): array
    {
        $text = trim((string) $text);
        /*
         * Quotes off by letters, not bytes: trim() with «»“” in its list cut
         * the last byte of "р" (d1 80), and "Тез топ жигар" went out broken
         * and failed (2026-11-20..23).
         */
        $text = preg_replace('/^[\s"\'«»“”„]+|[\s"\'«»“”„]+$/u', '', $text) ?? $text;

        /*
         * Emoji once in EMOJI_EVERY texts at most, one at a time: "... гляньте
         * 🙈" went to Xosiyat in almost every text, copied from her own
         * "🙈🙈🙈🙈" (owner, 2026-11-24..26: "fine once in a hundred").
         * Reactions are apart.
         */
        $text = self::emojiAllowed($recent)
            ? self::firstEmojiOnly($text)
            : trim(preg_replace(self::EMOJI, '', $text) ?? $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ +([,.!?])/u', '$1', $text) ?? $text;

        if ($text === '') {
            return [null, 'Пустой текст'];
        }

        $limit = max(20, (int) config('ai.text_limit', 300));

        if (mb_strlen($text) > $limit) {
            return [null, 'Слишком длинный текст (' . mb_strlen($text) . ' > ' . $limit . ')'];
        }

        if (preg_match(self::FORBIDDEN, $text, $m) === 1) {
            return [null, 'Запрещённое в тексте: «' . $m[0] . '»'];
        }

        $slip = self::slip($text, $person);

        if ($slip !== null) {
            return [null, $slip];
        }

        $text = self::mended($text);

        /* The program is "Занджир" to them, never "CRM" (owner, 2026-11-24). */
        $text = preg_replace(['/(?<!\p{L})в\s+(?:CRM|СРМ|ЦРМ)(?!\p{L})/iu', '/(?<!\p{L})(?:CRM|СРМ|ЦРМ)/iu'], ['в Занджире', 'Занджир'], $text) ?? $text;

        $text = self::withoutPetWords($text, $person);
        $text = self::withoutName($text, $person);

        /*
         * "Рушана апа, ..." eleven times running, "Суннатилла ака, ..." nine,
         * "укажоним" again and again (2026-11-23..24): a person is called
         * at most once in ADDRESS_EVERY messages, the rest go without.
         */
        $lately = array_slice($recent, 0, self::ADDRESS_EVERY - 1);

        if ($lately !== [] && self::addressed($text, $person) && array_filter($lately, static fn (string $sent): bool => self::addressed($sent, $person)) !== []) {
            $bare = self::withoutAddress($text, $person);

            /* "Рушана апа?" is a call and nothing else: it stays (the repeat check below still holds it). */
            if (preg_match('/\p{L}/u', $bare) === 1) {
                $text = $bare;
            }
        }

        if ($text === '') {
            return [null, 'Пустой текст'];
        }

        /* The same words as lately ("Бу ҳам", "Бу ҳам", ...): the free phrase goes instead. */
        foreach (array_slice($recent, 0, self::REPEAT_WINDOW) as $sent) {
            if (self::sameWords($sent, $text) || self::sameWords(self::withoutAddress($sent, $person), self::withoutAddress($text, $person))) {
                return [null, 'Повтор недавнего: «' . $sent . '»'];
            }
        }

        /*
         * «Ты» to one written to on «вы»: "Сев, ... глянь", "ты тут?" went
         * to Sevinch (2026-11-23..24). Not fixable word by word - the free
         * respectful phrase goes instead.
         */
        if (AiAddress::respectful($person) && preg_match(self::PLAIN_YOU, $text, $m) === 1) {
            return [null, 'На «ты» человеку на «вы»: «' . $m[0] . '»'];
        }

        /*
         * Uzbek goes out in Cyrillic, as the free phrases do; the AI is told
         * so, this only catches a Latin slip.
         */
        if ($person->messageLanguage() === OperationUser::LANGUAGE_UZ && UzbekScript::enabled()) {
            $text = UzbekScript::toCyrillic($text);
        }

        $text = self::requestNumbers($text);

        return [$text, null];
    }

    /**
     * The slips the AI made on prod (journal 2026-11-20..27) that no person
     * would make - the free phrase goes instead. Null when none.
     */
    private static function slip(string $text, OperationUser $person): ?string
    {
        /* "кераک", "қаради͏нгизми": a letter of another script or an invisible mark. */
        if (preg_match('/(?![\x{FE0F}\x{200D}\x{20E3}])[\p{M}\p{Cf}]|(?![\p{Cyrillic}\p{Latin}])\p{L}/u', $text, $m) === 1) {
            return 'Чужой знак в тексте: «' . $m[0] . '»';
        }

        /* Uzbek to a Russian speaker: "Нима гап?" to Umida, "Буларга ҳам статус керак" to Odila ("Анна опа" is his and stays). */
        if ($person->messageLanguage() !== OperationUser::LANGUAGE_UZ
            && preg_match('/[ўқғҳЎҚҒҲ]|(?<!\p{L})(?:нима|нарх|буларга|бунга|шуларга|ҳам|хам|керак|илтимос|қани|кани|бу|шу|ўзи|узи|жигар)(?!\p{L})/iu', $text, $m) === 1) {
            return 'Узбекское слово человеку на русском: «' . $m[0] . '»';
        }

        /* What a bot writes, not Shohruh: bookish Uzbek and the reminder words. */
        if (preg_match('/(?<!\p{L})(?:эслатма\p{L}*|напоминани\p{L}*|кутилмоқда|кўриб\s+чиқилсин|қаралсин|ташувчи\p{L}*|муҳим)(?!\p{L})/iu', $text, $m) === 1) {
            return 'Книжное слово: «' . $m[0] . '»';
        }

        /* Grammar: "Бу #EGS1 ҳам нарх керак" (needs -га), "Буларга ҳам кўриб чиқинг" (needs -ни), a cut "нарх кер". */
        if (preg_match('/(?<!\p{L})(?:бу|шу)(?:\s+#\S+|\s+запрос)?\s+ҳам\s+нарх\s+кер|(?<!\p{L})(?:буларга|бунга|шуларга|шунга)\s+ҳам\s+кўриб|(?<!\p{L})кер(?:и)?(?!\p{L})/iu', $text, $m) === 1) {
            return 'Ошибка в узбекском: «' . $m[0] . '»';
        }

        return null;
    }

    /**
     * Small repairs: "сўров" is "запрос" in his mouth, and a "сиз" / "сен"
     * stuck on as if it were a name ("Буларга ҳам нарх керак, сиз.",
     * "Хилола сиз, ...") goes.
     */
    private static function mended(string $text): string
    {
        $text = preg_replace(['/(?<!\p{L})сўров/u', '/(?<!\p{L})Сўров/u'], ['запрос', 'Запрос'], $text) ?? $text;
        $text = preg_replace('/,\s*(?:сиз|сен)(?=\s*(?:[,.!?]|$))/u', '', $text) ?? $text;
        $text = preg_replace('/^(\p{Lu}\p{Ll}+)\s+сиз(?=\s*,)/u', '$1', $text) ?? $text;

        return trim($text);
    }

    /**
     * An emoji may go: EMOJI_EVERY - 1 texts went before and none had one.
     *
     * @param list<string> $recent
     */
    private static function emojiAllowed(array $recent): bool
    {
        return count($recent) >= self::EMOJI_EVERY - 1
            && array_filter(array_slice($recent, 0, self::EMOJI_EVERY - 1), static fn (string $sent): bool => preg_match(self::EMOJI, $sent) === 1) === [];
    }

    /**
     * The first emoji stays, the rest go: "🙈🙈🙈" is one 🙈.
     */
    private static function firstEmojiOnly(string $text): string
    {
        $kept = false;

        return trim(preg_replace_callback(self::EMOJI, static function (array $m) use (&$kept): string {
            if ($kept) {
                return '';
            }

            $kept = true;

            return mb_substr($m[0], 0, 1) . (mb_substr($m[0], 1, 1) === "\u{FE0F}" ? "\u{FE0F}" : '');
        }, $text) ?? $text);
    }

    /**
     * What the AI sent this person lately, newest first: the text as it went
     * ("sent", AiDraft::used()), or the AI's own for older rows.
     *
     * @return list<string>
     */
    public static function recent(OperationUser $person, ?int $exceptCallId = null, int $limit = self::REPEAT_WINDOW): array
    {
        if ($person->id === null) {
            return [];
        }

        try {
            return TelegramAiCall::query()
                ->where('operation_user_id', $person->id)
                ->where('used', true)
                ->when($exceptCallId !== null, fn ($query) => $query->where('id', '!=', $exceptCallId))
                ->latest('id')
                ->limit($limit)
                ->get(['id', 'answer'])
                ->map(fn (TelegramAiCall $call): string => trim((string) ($call->answer['sent'] ?? $call->answer['text'] ?? '')))
                ->filter(fn (string $text): bool => preg_match('/\p{L}/u', $text) === 1)
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Whether the text calls the person anything: a name, "ака" / "опа",
     * "жигар" / "укажоним", the address set for them.
     */
    public static function addressed(string $text, OperationUser $person): bool
    {
        return mb_strtolower(self::withoutAddress($text, $person)) !== mb_strtolower(trim($text));
    }

    /**
     * The text with nothing the person is called by.
     */
    public static function withoutAddress(string $text, OperationUser $person): string
    {
        $text = trim($text);
        $set = trim((string) $person->addressFor($person->messageLanguage()));
        $forms = [
            ...($set !== '' ? [preg_quote($set, '/')] : []),
            AiAddress::PET_WORDS,
            'ака(?:жон)?|опа(?:жон)?|апа|aka(?:jon)?|opa(?:jon)?',
        ];

        $clean = preg_replace('/(?<!\p{L})(?:' . implode('|', $forms) . ')(?!\p{L})/iu', '', $text) ?? $text;

        if ($clean !== $text) {
            $clean = self::tidy($clean);
        }

        $stems = self::nameStems((string) $person->name);

        return $stems === [] ? $clean : self::names($clean, $stems, null);
    }

    private static function sameWords(string $a, string $b): bool
    {
        $words = static fn (string $text): string => trim(preg_replace(
            ['/#\p{L}{2,5}\d{3,}/u', '/[^\p{L}\d]+/u'],
            ['', ' '],
            mb_strtolower($text),
        ) ?? '');

        return $words($a) !== '' && $words($a) === $words($b);
    }

    /**
     * Commas and spaces left behind by a word taken out.
     */
    private static function tidy(string $clean): string
    {
        $clean = preg_replace('/ +([,.!?])/u', '$1', $clean) ?? $clean;
        $clean = preg_replace('/,\s*([,.!?]|$)/u', '$1', $clean) ?? $clean;
        $clean = preg_replace('/^[\s,.!]+/u', '', $clean) ?? $clean;
        $clean = trim(preg_replace('/ {2,}/u', ' ', $clean) ?? $clean);

        return mb_strtoupper(mb_substr($clean, 0, 1)) . mb_substr($clean, 1);
    }

    /**
     * Request numbers as the CRM has them: "#ЭГС21839" (the AI's or the
     * Cyrillic pass's) is not found by search - back to "#EGS21839".
     */
    public static function requestNumbers(string $text): string
    {
        $latin = ['А' => 'A', 'В' => 'B', 'Г' => 'G', 'Д' => 'D', 'Е' => 'E', 'Э' => 'E', 'З' => 'Z', 'И' => 'I', 'К' => 'K', 'Л' => 'L',
            'М' => 'M', 'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'У' => 'U', 'Ф' => 'F', 'Х' => 'X', 'Ц' => 'TS', 'Ж' => 'J', 'Б' => 'B'];

        return preg_replace_callback(
            '/#([А-ЯЁA-Z]{2,5})(\d{3,})/u',
            static fn (array $m): string => '#' . strtr($m[1], $latin) . $m[2],
            $text,
        ) ?? $text;
    }

    /**
     * No "жигар", "укажоним", "ука" to a woman or to one written to with
     * respect, and no "ака" to a woman: Haiku wrote "Буларга ҳам статус
     * керак, жигар" to Odila (2026-11-24). "Ака" / "опа" only to one marked
     * "Старше" (owner, 2026-12-09) - also not to a man on «ты»: "#EGS22489
     * да машина топдингми ака?" went to Zubayr (2026-12-09). The word goes,
     * the text stays.
     */
    public static function withoutPetWords(string $text, OperationUser $person): string
    {
        $set = (string) $person->addressFor($person->messageLanguage());
        $words = AiAddress::PET_WORDS;
        $petSet = $set !== '' && preg_match('/(?<!\p{L})(?:' . $words . ')(?!\p{L})/iu', $set) === 1;

        /* The address set for them stays as it is ("Ali aka" to one marked only respectful). */
        $keep = $set !== '' ? "\u{E000}" : null;
        $clean = $keep !== null ? str_ireplace($set, $keep, $text) : $text;

        if (AiAddress::respectful($person) && ! $petSet) {
            $clean = preg_replace('/(?<!\p{L})(?:' . $words . ')(?!\p{L})/iu', '', $clean) ?? $clean;
        }

        if (! AiAddress::older($person)) {
            $clean = preg_replace('/(?<!\p{L})(?:ака(?:жон)?|aka(?:jon)?|опа(?:жон)?|апа|opa(?:jon)?)(?!\p{L})/iu', '', $clean) ?? $clean;
        } elseif (AiAddress::isWoman($person) === true) {
            $clean = preg_replace('/(?<!\p{L})(?:ака(?:жон)?|aka(?:jon)?)(?!\p{L})/iu', 'опа', $clean) ?? $clean;
        }

        if ($keep !== null) {
            $clean = str_replace($keep, $set, $clean);
        }

        return $clean === $text ? $text : self::tidy($clean);
    }

    /**
     * A person with no address set is not called by a name the AI made up.
     * "Аня, по #LOG00747 ..." to Anna got "что за Аня?" back (2026-11-23):
     * with no way to call a person the name is taken off, at the start
     * ("Аня, ...") or at the end ("..., Аня"). An older person (or a woman)
     * is called "Зухра опа" / "Ойбек ака", never by the bare name
     * (2026-11-24): the name the AI wrote gets that form instead.
     */
    public static function withoutName(string $text, OperationUser $person): string
    {
        if ($person->addressFor($person->messageLanguage()) !== null) {
            return $text;
        }

        $stems = self::nameStems((string) $person->name);

        if ($stems === []) {
            return $text;
        }

        return self::names($text, $stems, AiAddress::callName($person));
    }

    /**
     * A name at the start ("Аня, ...") or at the end ("..., Аня") taken off,
     * or given the form $call ("Зухра опа").
     *
     * @param list<string> $stems
     */
    private static function names(string $text, array $stems, ?string $call): string
    {
        $word = "(\p{Lu}[\p{L}'ʼ‘’]{1,20})(?:\s+(?:ака|апа|опа|aka|opa|жон|jon))?";

        if (preg_match('/^' . $word . '\s*([,!])\s*/u', $text, $m) === 1 && self::isName($m[1], $stems)) {
            $rest = mb_substr($text, mb_strlen($m[0]));

            $text = $call !== null
                ? self::called($m[1], $call) . $m[2] . ' ' . $rest
                : mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1);
        }

        /*
         * After a comma, at the end ("..., Аня.") or in the middle: "Хорошо,
         * Хосият опа, подождём" lost its "опа" to the once-in-four rule and
         * went as "Хорошо, Хосият, подождём"; "Доброе утро, Шохсанам. ..."
         * the same (2026-12-09).
         */
        $text = preg_replace_callback(
            '/,\s*' . $word . '(?=\s*(?:[,.!?)]|$))/u',
            static fn (array $m): string => self::isName($m[1], $stems)
                ? ($call !== null ? ', ' . self::called($m[1], $call) : '')
                : $m[0],
            $text,
        ) ?? $text;

        return trim($text);
    }

    /**
     * The name as the AI spelled it when it is the given name ("Елена" for
     * ELENA reads better than our "Элена"), ours when it is another form
     * ("Аня" is "Анна опа"); the respectful word always ours.
     */
    private static function called(string $written, string $call): string
    {
        [$given, $suffix] = explode(' ', $call, 2);
        $same = static fn (string $name): string => strtr(mb_strtolower($name), ['э' => 'е', 'ё' => 'е', 'ў' => 'у', 'қ' => 'к', 'ҳ' => 'х', 'ғ' => 'г']);

        return ($same($written) === $same($given) ? $written : $given) . ' ' . $suffix;
    }

    /**
     * The first two letters of each part of the CRM name, in Cyrillic and
     * in Latin: "Анна", "Аня", "Anya" all begin like ANNA.
     *
     * @return list<string>
     */
    private static function nameStems(string $name): array
    {
        $stems = [];

        foreach (preg_split('/\s+/u', mb_strtolower(trim($name))) ?: [] as $part) {
            $part = trim($part, " .,'’ʼ‘");

            /* Patronymics (-ovich, -ovna) are not how a person is called either. */
            if (mb_strlen($part) < 3 || in_array($part, self::NOT_NAMES, true) || preg_match('/(ovich|evich|ovna|evna|вич|вна)$/u', $part) === 1) {
                continue;
            }

            $stems[] = self::stem($part);
            $stems[] = self::stem(UzbekScript::toCyrillic($part));
        }

        return array_values(array_unique($stems));
    }

    /**
     * @param list<string> $stems
     */
    private static function isName(string $word, array $stems): bool
    {
        $word = mb_strtolower($word);

        return mb_strlen($word) >= 3
            && ! in_array($word, self::NOT_CALLING, true)
            && in_array(self::stem($word), $stems, true);
    }

    /**
     * The first two letters, "э" and "е" alike: ELENA is "Элена" in our
     * Cyrillic, the AI wrote "Елена, ..." and it went out (2026-12-09).
     */
    private static function stem(string $word): string
    {
        return strtr(mb_substr(mb_strtolower($word), 0, 2), ['э' => 'е', 'ё' => 'е', 'ў' => 'у', 'қ' => 'к', 'ҳ' => 'х', 'ғ' => 'г']);
    }
}
