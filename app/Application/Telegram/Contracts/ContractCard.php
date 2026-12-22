<?php

declare(strict_types=1);

namespace App\Application\Telegram\Contracts;

/**
 * The bot's card of a contract cut into the columns of telegram_contracts.
 *
 * Two kinds of card: the one of today, every field under its label
 * ("#EGS / Группа договоров: Клиент / Контрагент: ..."), and the one until
 * September 2026 for clients only, the fields in a fixed order without
 * labels ("Договор клиента <number>", name, bank code, bank, account, INN,
 * address, VAT code, an empty line, manager).
 */
final class ContractCard
{
    private const LABELS = [
        'группа договоров' => 'party',
        'контрагент' => 'counterparty',
        'инн' => 'inn',
        'страна' => 'country',
        'адрес' => 'address',
        'номер контракта' => 'contract_number',
        'валюта' => 'currency',
        'тип оплаты' => 'payment_type',
        'код банка' => 'bank_code',
        'банк' => 'bank',
        'рассчетный счет' => 'account',
        'расчетный счет' => 'account',
        'код ндс' => 'vat_code',
        'менеджер' => 'manager',
    ];

    private const EMPTY = [
        'company' => null, 'party' => null, 'counterparty' => null, 'inn' => null, 'country' => null,
        'address' => null, 'contract_number' => null, 'currency' => null, 'payment_type' => null,
        'bank_code' => null, 'bank' => null, 'account' => null, 'vat_code' => null, 'manager' => null,
    ];

    /** The columns' widths: a longer value is cut, not refused by the database. */
    private const LIMITS = [
        'company' => 16, 'party' => 32, 'counterparty' => 255, 'inn' => 64, 'country' => 128,
        'contract_number' => 128, 'currency' => 16, 'payment_type' => 64, 'bank_code' => 64,
        'account' => 128, 'vat_code' => 64, 'manager' => 255,
    ];

    /**
     * @return array<string, string|null>|null null when the text is not a card
     */
    public static function parse(string $text): ?array
    {
        $lines = array_map('trim', preg_split('/\R/u', trim($text)) ?: []);

        $card = self::labelled($lines) ?? self::ordered($lines);

        if ($card === null) {
            return null;
        }

        foreach ($card as $column => $value) {
            $card[$column] = self::value($column, $value);
        }

        return $card;
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string|null>|null
     */
    private static function labelled(array $lines): ?array
    {
        $card = self::EMPTY;
        $seen = [];
        $last = null;

        foreach ($lines as $line) {
            if ($seen === [] && preg_match('/^#(\w+)$/u', $line, $m) === 1) {
                $card['company'] = mb_strtoupper($m[1]);

                continue;
            }

            [$label, $value] = array_pad(explode(':', $line, 2), 2, null);
            $column = $value === null ? null : (self::LABELS[str_replace('ё', 'е', mb_strtolower(trim($label)))] ?? null);

            if ($column !== null && ! isset($seen[$column])) {
                $card[$column] = trim((string) $value);
                $seen[$column] = true;
                $last = $column;

                continue;
            }

            /* A value that went on to the next line (an address, a bank). */
            if ($last !== null && $line !== '') {
                $card[$last] = trim($card[$last] . ' ' . $line);
            }
        }

        return isset($seen['party'], $seen['counterparty'], $seen['contract_number']) ? $card : null;
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string|null>|null
     */
    private static function ordered(array $lines): ?array
    {
        if (preg_match('/^Договор клиента(?:\s+(.*))?$/u', $lines[0] ?? '', $m) !== 1) {
            return null;
        }

        /* The manager stands after the last empty line. */
        $manager = null;
        $body = array_slice($lines, 1);

        for ($i = count($body) - 1; $i > 0; $i--) {
            if ($body[$i] === '') {
                $manager = implode(' ', array_slice($body, $i + 1));
                $body = array_slice($body, 0, $i);

                break;
            }
        }

        while ($body !== [] && end($body) === '') {
            array_pop($body);
        }

        /* Name, bank code, bank, account, INN; then the address, some lines of it; the VAT code last. */
        $vat = count($body) > 6 ? array_pop($body) : null;

        return array_merge(self::EMPTY, [
            'party' => 'Клиент',
            'contract_number' => $m[1] ?? null,
            'counterparty' => $body[0] ?? null,
            'bank_code' => $body[1] ?? null,
            'bank' => $body[2] ?? null,
            'account' => $body[3] ?? null,
            'inn' => $body[4] ?? null,
            'address' => implode(' ', array_filter(array_slice($body, 5), static fn (string $line): bool => $line !== '')),
            'vat_code' => $vat,
            'manager' => $manager,
        ]);
    }

    private static function value(string $column, ?string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value), " ,;");

        /* "-", "~", "\-\-\", "-/-": nothing was filled in. */
        if (preg_match('/[\p{L}\p{N}]/u', $value) !== 1) {
            return null;
        }

        /* "2020 8000 8051 9741 8001" is one number. */
        if (in_array($column, ['account', 'inn', 'vat_code'], true) && preg_match('/^[\d ]+$/', $value) === 1) {
            $value = str_replace(' ', '', $value);
        }

        if ($column === 'vat_code' && preg_match('/^0+$/', $value) === 1) {
            return null;
        }

        return isset(self::LIMITS[$column]) ? mb_substr($value, 0, self::LIMITS[$column]) : $value;
    }
}
