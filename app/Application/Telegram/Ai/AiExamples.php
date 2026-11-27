<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Models\Telegram\OperationUser;

/**
 * A few of Shohruh's real phrases for one message, not the whole list.
 *
 * The prompt "examples" is a pool, one phrase a line, tagged
 * "[uz ты comment] Нарх бериб юбор": language (uz / ru), tone (ты / вы) and
 * kind (comment, follow_up, nudge, reprimand, reply, opening, dialog). Each
 * call gets a handful in the person's language and tone, picked at random,
 * mostly of the kind asked for.
 *
 * Why (owner, 2026-11-27): with the same fixed examples in every prompt the
 * AI sent them word for word to everybody - "Нима гап?" 32 times, "Буларга
 * ҳам нарх керак" 31 times, Uzbek to Russian speakers - and one bad example
 * turned into a series of bad texts.
 *
 * A pool without tags (an old panel edit) is given whole, as before.
 */
final class AiExamples
{
    /** Phrases of the asked kind in one call. */
    private const SAME_KIND = 4;

    /** Phrases of other kinds, for the manner. */
    private const OTHER_KINDS = 3;

    private const LINE = '/^\[(uz|ru)\s+(ты|вы)\s+([a-z_]+)\]\s*(.+)$/u';

    /** The kinds that share phrases: a call by name is a nudge, so is the reprimand's softer side. */
    private const ALIASES = [
        'ping' => 'nudge',
    ];

    public function __construct(private readonly AiPrompts $prompts) {}

    /**
     * The block for the question, or '' when the pool is empty.
     */
    public function for(OperationUser $person, string $kind): string
    {
        $pool = $this->prompts->get('examples');

        if (trim($pool) === '' || str_starts_with(trim($pool), '(')) {
            return '';
        }

        $lines = self::parse($pool);

        if ($lines === []) {
            return "Как пишет Шохрух (примеры — только для манеры, слова не копируй):\n" . $pool;
        }

        $language = $person->messageLanguage() === OperationUser::LANGUAGE_UZ ? 'uz' : 'ru';
        $tone = AiAddress::respectful($person) ? 'вы' : 'ты';
        $kind = self::ALIASES[$kind] ?? $kind;

        $mine = array_values(array_filter($lines, static fn (array $l): bool => $l['language'] === $language && $l['tone'] === $tone));

        /* Nothing in this tone: the other tone of the same language - never the other language. */
        if ($mine === []) {
            $mine = array_values(array_filter($lines, static fn (array $l): bool => $l['language'] === $language));
        }

        if ($mine === []) {
            return '';
        }

        $same = array_values(array_filter($mine, static fn (array $l): bool => $l['kind'] === $kind));
        $other = array_values(array_filter($mine, static fn (array $l): bool => $l['kind'] !== $kind && $l['kind'] !== 'dialog'));
        $dialogs = array_values(array_filter($mine, static fn (array $l): bool => $l['kind'] === 'dialog'));

        $picked = [
            ...self::pick($same, self::SAME_KIND),
            ...self::pick($other, self::OTHER_KINDS),
            ...($kind === 'reply' ? self::pick($dialogs, 2) : []),
        ];

        if ($picked === []) {
            return '';
        }

        return "Как Шохрух сам пишет таким людям (несколько его настоящих фраз; это манера, а не готовые ответы — слова не копируй, пиши своё):\n"
            . implode("\n", array_map(static fn (array $l): string => '- ' . $l['text'], $picked));
    }

    /**
     * @return list<array{language: string, tone: string, kind: string, text: string}>
     */
    public static function parse(string $pool): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', $pool) ?: [] as $line) {
            if (preg_match(self::LINE, trim($line), $m) === 1) {
                $lines[] = ['language' => $m[1], 'tone' => $m[2], 'kind' => $m[3], 'text' => trim($m[4])];
            }
        }

        return $lines;
    }

    /**
     * @param  list<array{language: string, tone: string, kind: string, text: string}>  $lines
     * @return list<array{language: string, tone: string, kind: string, text: string}>
     */
    private static function pick(array $lines, int $count): array
    {
        if ($lines === [] || $count <= 0) {
            return [];
        }

        shuffle($lines);

        return array_slice($lines, 0, $count);
    }
}
