<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Application\Telegram\Services\UzbekScript;
use App\Models\Telegram\OperationUser;

/**
 * How the AI calls a person when nobody wrote an address for them.
 *
 * The owner's rules (2026-11-24): "older" is «вы» and "Зухра опа" /
 * "Ойбек ака"; "respectful" alone is «вы» and nothing more - no "ака",
 * no "опа", no name ("Суннатилла не ака, а с уважением"). None of them
 * gets "жигар", "укажоним" (Haiku wrote "..., жигар" to Odila). The sex
 * comes from the CRM name: "QIZI", "-OVNA", "-OVA" are a woman.
 * "Younger" (2026-11-27) overrides all of it: his own people, on «ты».
 *
 * A woman with no mark is written to on «вы» and nothing more, like
 * "respectful" (owner, 2026-12-09: the AI called Shohsanam "опа" though
 * nobody marked her older). "Опа" / "ака" only with the "Старше" mark.
 */
final class AiAddress
{
    private const WOMAN_WORDS = ['qizi', 'kizi', 'кизи', 'қизи'];

    private const MAN_WORDS = ['ogli', 'o\'g\'li', 'o\'gli', 'og\'li', 'ugli', 'угли', 'ўғли', 'оглы', 'огли'];

    /** Warm words for a younger man: never to a woman or to one written to with respect. */
    public const PET_WORDS = 'жигар(?:им|жон)?|укажон(?:им)?|ука(?:м|жон)?|брат(?:ан|ишка)?|jigar(?:im|jon)?|ukajon(?:im)?|uka(?:m|jon)?';

    /**
     * True for a woman, false for a man, null when the CRM name does not tell.
     */
    public static function isWoman(OperationUser $person): ?bool
    {
        $words = self::words((string) $person->name);

        foreach ($words as $word) {
            if (in_array($word, self::WOMAN_WORDS, true) || preg_match('/(ovna|evna|вна)$/u', $word) === 1) {
                return true;
            }

            if (in_array($word, self::MAN_WORDS, true) || preg_match('/(ovich|evich|вич)$/u', $word) === 1) {
                return false;
            }
        }

        foreach ($words as $word) {
            if (preg_match('/(ova|eva|ова|ева|ская)$/u', $word) === 1) {
                return true;
            }

            if (preg_match('/(ov|ev|ов|ев|iy|ий)$/u', $word) === 1) {
                return false;
            }
        }

        return null;
    }

    /**
     * One of his own, younger (owner, 2026-11-27: Umida is "Уми", like a
     * little sister, not "Умида опа"): «ты», the name or the nickname, no
     * "опа" / "ака", no morning greeting. Wins over the other two flags.
     */
    public static function younger(OperationUser $person): bool
    {
        return (bool) $person->younger;
    }

    /**
     * Called "Имя ака" / "Имя опа": only one marked "Старше".
     */
    public static function older(OperationUser $person): bool
    {
        if (self::younger($person)) {
            return false;
        }

        return (bool) $person->older;
    }

    /**
     * Written to on «вы» / «сиз»: respectful, older, or a woman with no
     * mark; never the younger.
     */
    public static function respectful(OperationUser $person): bool
    {
        if (self::younger($person)) {
            return false;
        }

        return (bool) $person->respectful
            || self::older($person)
            || self::isWoman($person) === true;
    }

    /**
     * "Зухра опа" / "Ойбек ака" for an older person with no address written;
     * null when an address is written, when they are not older, or when the
     * CRM name does not tell the sex or the given name.
     */
    public static function callName(OperationUser $person): ?string
    {
        if ($person->addressFor($person->messageLanguage()) !== null || ! self::older($person)) {
            return null;
        }

        $woman = self::isWoman($person);
        $given = self::givenName($person);

        if ($woman === null || $given === null) {
            return null;
        }

        return $given . ' ' . self::suffix($woman);
    }

    public static function suffix(bool $woman): string
    {
        return $woman ? 'опа' : 'ака';
    }

    /**
     * The given name in Cyrillic: the second word of a CRM name ("ABDURAKHMANOVA
     * ZUKHRA ..." is Зухра), the first when the second is the surname
     * ("ABDUKARIM TOSHMUQUMOV").
     */
    public static function givenName(OperationUser $person): ?string
    {
        $words = preg_split('/\s+/u', trim((string) $person->name)) ?: [];
        $surname = static fn (string $word): bool => preg_match('/(ov|ev|ova|eva|ов|ев|ова|ева)$/iu', $word) === 1;

        $given = $words[1] ?? null;

        if ($given !== null && $surname($given) && isset($words[0]) && ! $surname($words[0])) {
            $given = $words[0];
        }

        if ($given === null || mb_strlen($given) < 2) {
            return null;
        }

        $given = mb_strtolower($given);

        /* Russian names begin with Е, not with the Uzbek Э of Elnora. */
        $russian = ['elena' => 'елена', 'ekaterina' => 'екатерина', 'evgeniya' => 'евгения', 'elizaveta' => 'елизавета', 'yelena' => 'елена'];

        if (isset($russian[$given])) {
            $given = $russian[$given];
        } elseif (preg_match('/^[a-z\'’ʻʼ‘`]+$/u', $given) === 1) {
            /* ZUKHRA, AKHMAD: "kh" is one letter, х. */
            $given = UzbekScript::toCyrillic(str_replace('kh', 'x', $given));
        }

        return mb_convert_case($given, MB_CASE_TITLE);
    }

    /**
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $name = str_replace(['’', 'ʻ', 'ʼ', '‘', '`'], "'", mb_strtolower(trim($name)));

        return array_values(array_filter(preg_split('/\s+/u', $name) ?: []));
    }
}
