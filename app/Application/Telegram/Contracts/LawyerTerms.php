<?php

declare(strict_types=1);

namespace App\Application\Telegram\Contracts;

/**
 * The lawyer's answer to a card cut into columns:
 *
 *   "Работать с предоплатой не мене 80% и после зачисления денег поставить
 *    машину, остальное 20% оплата в течение 5 дней после выгрузки"
 *   -> work, prepayment 80 (at least), the vehicle after the money, the
 *      rest 20 % within 5 days after unloading
 *
 * He writes from a handful of patterns with typos of his own. What is not
 * recognised is never dropped: it stays in extra_terms, and an answer
 * whose terms do not add up is marked needs_review.
 */
final class LawyerTerms
{
    public const WORK = 'work';

    public const APPROVAL = 'approval';

    public const REFUSE = 'refuse';

    /** Where the rest was named: its moment is looked for after this mark. */
    private const REST = ' § ';

    private const NUMBERS = ['одного' => 1, 'двух' => 2, 'трех' => 3, 'четырех' => 4, 'пяти' => 5, 'шести' => 6, 'семи' => 7, 'десяти' => 10];

    /**
     * @return array<string, mixed>|null null when the text says nothing about how to work
     */
    public static function parse(string $text): ?array
    {
        $left = str_replace('ё', 'е', mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text))));

        $terms = [
            'decision' => null,
            'prepayment_percent' => null,
            'prepayment_minimum' => null,
            'vehicle_after_payment' => null,
            'rest_percent' => null,
            'rest_due' => null,
            'rest_days' => null,
            'under_control' => false,
            'extra_terms' => null,
            'needs_review' => false,
        ];

        /* Takes a phrase out of the text; what is left at the end is "the rest he wrote". */
        $take = static function (string $pattern, string $mark = ' | ') use (&$left): ?array {
            if (preg_match($pattern, $left, $m) !== 1) {
                return null;
            }

            $left = (string) preg_replace($pattern, $mark, $left, 1);

            return $m;
        };

        if ($take('/(?:держать\s+)?под\s+контр[ео]л\p{L}*/u') !== null) {
            $terms['under_control'] = true;
        }

        if ($take('/(?:и\s+)?(?:только\s+)?(?:после|по)\s+(?:зачислени\p{L}*|получени\p{L}*|поступлени\p{L}*)\s+(?:денег|оплаты|денежных\s+средств|средств)\s+(?:(?:по)?ставить|отправить|отправлять|открываем|открыть|загрузить)\s+(?:авто)?машин\p{L}*/u') !== null) {
            $terms['vehicle_after_payment'] = true;
        }

        /* The rest: "остальное 20% оплата в течение 5 дней после выгрузки". */
        $rest = $take('/(?:а\s+)?(?:остальн\p{L}*|остаток|оставш\p{L}*)\s*(\d{1,3})\s*%?\s*(?:оплат\p{L}*)?/u', self::REST);

        if ($rest !== null) {
            $terms['rest_percent'] = (int) $rest[1];
        }

        $minimum = '((?:не\s*мен\p{L}*(?:\s+с)?|минимум|камида)\s*)?';
        /* "60-70%" is at least 60. */
        $percent = '(\d{1,3})(?:\s*-\s*\d{1,3})?\s*(?:%|процент\p{L}*|фоиз\p{L}*)?';

        /* "Работать не менее с предоплатой 30%". */
        $atLeast = $take('/не\s*мен\p{L}*(?=\s+с\s+пред\s*оплат)/u') !== null;

        /* The number before the word first: "50% предоплатой 50% до выгрузки". */
        $before = $take('/(?:с\s+)?(?:услови\p{L}*\s+)?' . $minimum . $percent . '\s*пред\s*оплат\p{L}*/u')
            ?? $take('/(?:с\s+)?(?:услови\p{L}*\s+)?пред\s*оплат\p{L}*\s*' . $minimum . $percent . '/u');

        if ($before !== null) {
            $terms['prepayment_percent'] = (int) $before[2];
            $terms['prepayment_minimum'] = ($atLeast || trim($before[1]) !== '' || preg_match('/\d\s*-\s*\d/', $before[0]) === 1) && (int) $before[2] < 100;
        }

        /* "оплатой 100% до выгрузки": no prepayment, all of it at that moment. */
        $all = $before !== null ? null : (
            $take('/(?:с\s+)?(?:услови\p{L}*\s+)?оплат\p{L}*\s*' . $minimum . $percent . '/u')
            ?? $take('/(?:с\s+)?(?:услови\p{L}*\s+)?' . $minimum . $percent . '\s*оплат\p{L}*/u')
        );

        if ($all !== null && (int) $all[2] === 100) {
            $terms['prepayment_percent'] = 0;
            $terms['prepayment_minimum'] = false;
            $terms['rest_percent'] = 100;
        } elseif ($all !== null) {
            /* "оплатой 50% в день погрузки, остальное 50% до выгрузки": the first part, its moment kept in words. */
            $terms['prepayment_percent'] = (int) $all[2];
            $terms['prepayment_minimum'] = trim($all[1]) !== '';
            $terms['needs_review'] = true;
        }

        /* The rest without the word: "предоплатой 50% ... 50% до выгрузки". */
        if ($terms['rest_percent'] === null && ($terms['prepayment_percent'] ?? 100) < 100) {
            $rest = $take('/(\d{1,3})\s*%?\s*(?:оплат\p{L}*\s*)?(?=(?:до|после|в\s+день)\s+\p{L}*(?:грузк))/u', self::REST);
            $terms['rest_percent'] = $rest === null ? null : (int) $rest[1];
        }

        if ($terms['rest_percent'] !== null) {
            /* Its moment is written after it; what stands before belongs to the first part. */
            $at = mb_strpos($left, trim(self::REST));
            $head = $at === false ? '' : mb_substr($left, 0, $at);
            $left = $at === false ? $left : mb_substr($left, $at);
            self::due($take, $terms);
            $left = $head . $left;
        }

        if ($take('/(?:только\s+)?с\s+разрешени\p{L}*\s+руководств\p{L}*/u') !== null
            || $take('/услови\p{L}*\s+оплаты\s+согласовать\s+с\s+руководств\p{L}*/u') !== null
            /* "Директор рухсати билан ишланг" - an answer, not a talk about who asks whom. */
            || (mb_strlen($left) < 80 && $take('/рухсати\s+билан/u') !== null)
        ) {
            $terms['decision'] = self::APPROVAL;
        } elseif ($take('/не\s+(?:работа|перевоз)\p{L}*|работать\s+(?:нельзя|запрещ\p{L}*)/u') !== null) {
            $terms['decision'] = self::REFUSE;
        } elseif ($terms['prepayment_percent'] !== null) {
            $terms['decision'] = self::WORK;
        }

        if ($terms['decision'] === null) {
            return null;
        }

        $terms['extra_terms'] = self::leftover($left);
        $terms['needs_review'] = $terms['needs_review'] || self::doubtful($terms);

        /* "предоплатой 500%": a slip, the words are in answer_text. */
        foreach (['prepayment_percent', 'rest_percent'] as $column) {
            if ($terms[$column] > 100) {
                $terms[$column] = null;
            }
        }

        return $terms;
    }

    /**
     * When the rest is to be paid.
     *
     * @param array<string, mixed> $terms
     */
    private static function due(callable $take, array &$terms): void
    {
        $days = '(?:в\s+)?(?:течени[еи]|тиснение)\s+(?:максимум\s+)?(\d{1,3}|' . implode('|', array_keys(self::NUMBERS)) . ')\s*(?:-?х\s+)?(?:(?:банковск|рабоч|календарн)\p{L}*\s+)?дн\p{L}*';

        $found = $take('/(?:оплат\p{L}*\s+)?' . $days . '(?:\s+после\s+выгрузк\p{L}*)?/u');

        if ($found !== null) {
            $terms['rest_days'] = self::NUMBERS[$found[1]] ?? (int) $found[1];
            $terms['rest_due'] = 'after_unloading';
            /* "оплата после выгрузки в течении 5 дней". */
            $take('/(?:оплат\p{L}*\s+)?после\s+выгрузк\p{L}*/u');

            return;
        }

        foreach ([
            'before_unloading' => '/(?:оплат\p{L}*\s+)?до\s+(?:во\s+)?(?:выгрузк|разгрузк)\p{L}*/u',
            'before_loading' => '/(?:оплат\p{L}*\s+)?до\s+(?:погрузк|загрузк)\p{L}*/u',
            'unloading_day' => '/(?:оплат\p{L}*\s+)?(?:в|а)\s+день\s+(?:выгрузк|разгрузк)\p{L}*/u',
            'loading_day' => '/(?:оплат\p{L}*\s+)?(?:в|а)\s+день\s+(?:погрузк|загрузк)\p{L}*/u',
            'after_unloading' => '/(?:оплат\p{L}*\s+)?после\s+(?:выгрузк|разгрузк)\p{L}*/u',
            'after_loading' => '/(?:оплат\p{L}*\s+)?после\s+(?:погрузк|загрузк)\p{L}*/u',
        ] as $due => $pattern) {
            if ($take($pattern) !== null) {
                $terms['rest_due'] = $due;

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $terms
     */
    private static function doubtful(array $terms): bool
    {
        $prepayment = $terms['prepayment_percent'];
        $rest = $terms['rest_percent'];

        if ($prepayment === null) {
            return $rest !== null;
        }

        /* "предоплатой 100% до выгрузки", "50% ... или 100%": two things at once. */
        if (preg_match('/грузк|или/u', (string) $terms['extra_terms']) === 1) {
            return true;
        }

        if ($prepayment > 100 || ($rest !== null && $prepayment + $rest !== 100)) {
            return true;
        }

        /* A rest without a word about when. */
        return $rest !== null && $rest > 0 && $terms['rest_due'] === null;
    }

    private static function leftover(string $left): ?string
    {
        $parts = [];

        foreach (preg_split('/[|§.!;…]+/u', $left) ?: [] as $part) {
            $part = trim($part, " \t,:-'\"()");
            $part = trim((string) preg_replace('/^(?:и|а|на|по)\s+/u', '', $part . ' '));
            $part = trim($part, ' ,');

            /* A smile, a slash. */
            if (preg_match('/[\p{L}\p{N}]/u', $part) !== 1) {
                continue;
            }

            /* The verb every answer begins with, and bare joints. */
            if (preg_match('/^(?:добрый день|ишла\p{L}*|(?:можно\s+)?работа\p{L}*(?:\s+(?:с|только|по|на))?(?:\s+услови\p{L}*)?|с|и|а|на|но|оплат\p{L}*|только)?$/u', $part) === 1) {
                continue;
            }

            $parts[] = $part;
        }

        return $parts === [] ? null : implode('; ', $parts);
    }
}
