<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Application\Telegram\Services\UzbekScript;
use App\Models\Telegram\OperationUser;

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
     * The text as it goes, or the reason it may not: [text|null, error|null].
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function check(mixed $text, OperationUser $person): array
    {
        $text = trim((string) $text);
        $text = trim($text, " \t\n\r\"'«»“”„");
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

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

        /*
         * Uzbek goes out in Cyrillic, as the free phrases do; the AI is told
         * so, this only catches a Latin slip.
         */
        if ($person->messageLanguage() === OperationUser::LANGUAGE_UZ && UzbekScript::enabled()) {
            $text = UzbekScript::toCyrillic($text);
        }

        return [$text, null];
    }
}
