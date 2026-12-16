<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramSetting;

/**
 * Payment in the bots (the owner, 12-15): the Click and Payme cashiers
 * (one of each, shared by both bots) and, per bot, whether it asks for
 * money, how much (sum) and for how many days.
 *
 * The cashiers' ids and keys are in .env only (config/services.php click /
 * payme; the owner, 12-15): the panel shows whether they are filled in and
 * the keys by their last four characters, and never changes them. The
 * price, the switch, the reminder and the receipt are kept in the base
 * (TelegramSetting bot_payments) and set in the panel.
 *
 * A bot asks for money only when it is switched on, has a price and at
 * least one of the two cashiers is filled in (ready()); otherwise it lets
 * people in as before.
 */
final class BotPaymentSettings
{
    public const KEY = 'bot_payments';

    public const SENDER = 'sender';

    public const SECURITY = 'security';

    public const BOTS = [self::SENDER, self::SECURITY];

    /** The subscription's length by default, days (the owner: 30). */
    public const DAYS = 30;

    /** The "ends soon" reminder, days before the end. */
    public const REMIND_DAYS = 3;

    /** The addresses Click and Payme are given: they call our server straight (BotPaymentWebhookController). */
    public const CLICK_URL = 'https://postixai.uz/api/telegram/payments/click';

    public const PAYME_URL = 'https://postixai.uz/api/telegram/payments/payme';

    /** The account field of the Payme cashier (set in its cabinet as well). */
    public const PAYME_FIELD = 'order_id';

    /**
     * @return array{
     *     click: array{service_id: string, merchant_id: string, merchant_user_id: string, secret_key: string},
     *     payme: array{merchant_id: string, key: string, test_key: string, test: bool},
     *     bots: array<string, array{enabled: bool, price: int, days: int}>,
     *     remind_days: int,
     *     fiscal: array{code: string, package_code: string, vat: int},
     * }
     */
    public function current(): array
    {
        $saved = TelegramSetting::get(self::KEY);
        $saved = is_array($saved) ? $saved : [];
        $str = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

        $click = (array) config('services.click', []);
        $payme = (array) config('services.payme', []);
        $fiscal = is_array($saved['fiscal'] ?? null) ? $saved['fiscal'] : [];
        $bots = [];

        foreach (self::BOTS as $bot) {
            $one = is_array($saved['bots'][$bot] ?? null) ? $saved['bots'][$bot] : [];
            $bots[$bot] = [
                'enabled' => filter_var($one['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'price' => max(0, (int) ($one['price'] ?? 0)),
                'days' => max(1, min(366, (int) ($one['days'] ?? self::DAYS))),
            ];
        }

        return [
            'click' => [
                'service_id' => $str($click['service_id'] ?? ''),
                'merchant_id' => $str($click['merchant_id'] ?? ''),
                'merchant_user_id' => $str($click['merchant_user_id'] ?? ''),
                'secret_key' => $str($click['secret_key'] ?? ''),
            ],
            'payme' => [
                'merchant_id' => $str($payme['merchant_id'] ?? ''),
                'key' => $str($payme['key'] ?? ''),
                'test_key' => $str($payme['test_key'] ?? ''),
                'test' => filter_var($payme['test'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ],
            'bots' => $bots,
            'remind_days' => max(0, min(10, (int) ($saved['remind_days'] ?? self::REMIND_DAYS))),
            'fiscal' => [
                'code' => $str($fiscal['code'] ?? ''),
                'package_code' => $str($fiscal['package_code'] ?? ''),
                'vat' => max(0, min(100, (int) ($fiscal['vat'] ?? 0))),
            ],
        ];
    }

    public function clickReady(): bool
    {
        $click = $this->current()['click'];

        return $click['service_id'] !== '' && $click['merchant_id'] !== '' && $click['secret_key'] !== '';
    }

    public function paymeReady(): bool
    {
        $payme = $this->current()['payme'];

        return $payme['merchant_id'] !== '' && $this->paymeKey() !== '';
    }

    /** The key Payme signs with now: the sandbox's in test mode. */
    public function paymeKey(): string
    {
        $payme = $this->current()['payme'];

        return $payme['test'] ? $payme['test_key'] : $payme['key'];
    }

    /** The bot asks for money: on, with a price, and a cashier to pay into. */
    public function ready(string $bot): bool
    {
        $one = $this->current()['bots'][$bot] ?? null;

        return $one !== null && $one['enabled'] && $one['price'] > 0 && ($this->clickReady() || $this->paymeReady());
    }

    /** @return array{enabled: bool, price: int, days: int} */
    public function bot(string $bot): array
    {
        return $this->current()['bots'][$bot] ?? ['enabled' => false, 'price' => 0, 'days' => self::DAYS];
    }

    /**
     * The panel's form: the bots' price and switch, the reminder, the
     * receipt. The cashiers are not saved here (.env).
     *
     * @param array<string, mixed> $values
     */
    public function save(array $values): void
    {
        $now = $this->current();
        $str = static fn (mixed $value, string $old): string => $value === null ? $old : (is_scalar($value) ? trim((string) $value) : $old);

        $fiscal = (array) ($values['fiscal'] ?? []);
        $bots = $now['bots'];

        foreach (self::BOTS as $bot) {
            if (is_array($values['bots'][$bot] ?? null)) {
                $one = $values['bots'][$bot];
                $bots[$bot] = [
                    'enabled' => filter_var($one['enabled'] ?? $bots[$bot]['enabled'], FILTER_VALIDATE_BOOLEAN),
                    'price' => max(0, (int) ($one['price'] ?? $bots[$bot]['price'])),
                    'days' => max(1, min(366, (int) ($one['days'] ?? $bots[$bot]['days']))),
                ];
            }
        }

        TelegramSetting::set(self::KEY, [
            'bots' => $bots,
            'remind_days' => array_key_exists('remind_days', $values) ? max(0, min(10, (int) $values['remind_days'])) : $now['remind_days'],
            'fiscal' => [
                'code' => $str($fiscal['code'] ?? null, $now['fiscal']['code']),
                'package_code' => $str($fiscal['package_code'] ?? null, $now['fiscal']['package_code']),
                'vat' => max(0, min(100, (int) ($fiscal['vat'] ?? $now['fiscal']['vat']))),
            ],
        ]);
    }

    /**
     * What the panel and the report may show: the keys only as their last
     * four characters.
     *
     * @return array<string, mixed>
     */
    public function shown(): array
    {
        $now = $this->current();
        $mask = static fn (string $key): ?string => $key === '' ? null : '••••' . mb_substr($key, -4);

        return [
            'click' => [...$now['click'], 'secret_key' => $mask($now['click']['secret_key']), 'ready' => $this->clickReady()],
            'payme' => [
                ...$now['payme'],
                'key' => $mask($now['payme']['key']),
                'test_key' => $mask($now['payme']['test_key']),
                'ready' => $this->paymeReady(),
            ],
            'bots' => array_map(
                fn (string $bot): array => [...$now['bots'][$bot], 'ready' => $this->ready($bot)],
                array_combine(self::BOTS, self::BOTS),
            ),
            'remind_days' => $now['remind_days'],
            'fiscal' => $now['fiscal'],
            'addresses' => [
                'click' => self::CLICK_URL,
                'payme' => self::PAYME_URL,
                'payme_field' => self::PAYME_FIELD,
            ],
        ];
    }
}
