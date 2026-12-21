<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramSetting;

/**
 * Payment in the bots (the owner, 12-15): the Click and Payme cashiers and,
 * per bot, whether it asks for money, how much (sum) and for how long (months to the same day, or days).
 *
 * Each bot has its own Click cashier (the owner, 12-16: "в клик для каждого
 * бота отдельная касса"): CLICK_SENDER_* and CLICK_SECURITY_*. A bot whose
 * own one is not filled in (no service id) uses the shared CLICK_*, as
 * before. Which bot a Click call is for is told by the cashier that signed
 * it (service id and secret) - a Click cashier sees only its bot's bills.
 * Payme is one cashier for both bots (PAYME_*; the owner, 12-16: "пайми как
 * раньше только с 1").
 *
 * The cashiers' ids and keys are in .env only (config/services.php click /
 * payme; the owner, 12-15): the panel shows whether they are filled in and
 * the keys by their last four characters, and never changes them. The
 * price, the switch, the reminder and the receipt are kept in the base
 * (TelegramSetting bot_payments) and set in the panel.
 *
 * A bot asks for money only when it is switched on, has a price and at
 * least one of its two cashiers is filled in (ready()); otherwise it lets
 * people in as before.
 */
final class BotPaymentSettings
{
    public const KEY = 'bot_payments';

    public const SENDER = 'sender';

    public const SECURITY = 'security';

    public const BOTS = [self::SENDER, self::SECURITY];

    /** The subscription's length when counted in days, by default (the owner, 12-15: 30). */
    public const DAYS = 30;

    /**
     * The subscription is counted in months to the same day (the owner,
     * 12-21: as Netflix, Stripe, Apple, Google) or in days. Months by default.
     */
    public const UNIT_MONTH = 'month';

    public const UNIT_DAY = 'day';

    public const UNITS = [self::UNIT_MONTH, self::UNIT_DAY];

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
     *     own: array<string, array{click: array{service_id: string, merchant_id: string, merchant_user_id: string, secret_key: string}}>,
     *     bots: array<string, array{enabled: bool, price: int, unit: string, months: int, days: int, use_click: bool, use_payme: bool}>,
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
        $own = [];

        foreach (self::BOTS as $bot) {
            /* The bot's own Click cashier (services.click.bots.sender ...): empty - the shared one. */
            $myClick = is_array($click['bots'][$bot] ?? null) ? $click['bots'][$bot] : [];
            $own[$bot] = [
                'click' => [
                    'service_id' => $str($myClick['service_id'] ?? ''),
                    'merchant_id' => $str($myClick['merchant_id'] ?? ''),
                    'merchant_user_id' => $str($myClick['merchant_user_id'] ?? ''),
                    'secret_key' => $str($myClick['secret_key'] ?? ''),
                ],
            ];

            $one = is_array($saved['bots'][$bot] ?? null) ? $saved['bots'][$bot] : [];
            $bots[$bot] = [
                'enabled' => filter_var($one['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'price' => max(0, (int) ($one['price'] ?? 0)),
                'unit' => in_array($one['unit'] ?? null, self::UNITS, true) ? $one['unit'] : self::UNIT_MONTH,
                'months' => max(1, min(12, (int) ($one['months'] ?? 1))),
                'days' => max(1, min(366, (int) ($one['days'] ?? self::DAYS))),
                /* The way to pay shown in the bot, switched on the page (the owner, 12-21); on until switched off. */
                'use_click' => filter_var($one['use_click'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'use_payme' => filter_var($one['use_payme'] ?? true, FILTER_VALIDATE_BOOLEAN),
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
            'own' => $own,
            'bots' => $bots,
            'remind_days' => max(0, min(10, (int) ($saved['remind_days'] ?? self::REMIND_DAYS))),
            'fiscal' => [
                'code' => $str($fiscal['code'] ?? ''),
                'package_code' => $str($fiscal['package_code'] ?? ''),
                'vat' => max(0, min(100, (int) ($fiscal['vat'] ?? 0))),
            ],
        ];
    }

    /**
     * The bot's Click cashier: its own when its service id is filled in,
     * else the shared one.
     *
     * @return array{service_id: string, merchant_id: string, merchant_user_id: string, secret_key: string, own: bool}
     */
    public function click(string $bot): array
    {
        $now = $this->current();
        $own = $now['own'][$bot]['click'] ?? null;

        return $own !== null && $own['service_id'] !== '' ? [...$own, 'own' => true] : [...$now['click'], 'own' => false];
    }

    public function clickReady(string $bot): bool
    {
        $click = $this->click($bot);

        return $click['service_id'] !== '' && $click['merchant_id'] !== '' && $click['secret_key'] !== '';
    }

    /** The Payme cashier, one for both bots. */
    public function paymeReady(): bool
    {
        return $this->current()['payme']['merchant_id'] !== '' && $this->paymeKey() !== '';
    }

    /**
     * Payme's Subscribe cashier (cards kept, each month taken by itself):
     * its id, the key it is called with now (the sandbox's in test mode),
     * the address of its API.
     *
     * @return array{id: string, key: string, url: string, test: bool}
     */
    public function subscribe(): array
    {
        $sub = (array) config('services.payme.subscribe', []);
        $test = $this->current()['payme']['test'];
        $str = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

        return [
            'id' => $str($sub['id'] ?? ''),
            'key' => $str($test ? ($sub['test_key'] ?? '') : ($sub['key'] ?? '')),
            'url' => $test ? 'https://checkout.test.paycom.uz/api' : 'https://checkout.paycom.uz/api',
            'test' => $test,
        ];
    }

    /** The Subscribe cashier is filled in: the card button is shown. */
    public function subscribeReady(): bool
    {
        $sub = $this->subscribe();

        return $sub['id'] !== '' && $sub['key'] !== '';
    }

    /**
     * The receipt's line for Payme (the Merchant API's check, the Subscribe
     * API's bill), when the panel has the product's code (ИКПУ); else none.
     *
     * @return array<string, mixed>|null
     */
    public function receiptDetail(TelegramBotOrder $order): ?array
    {
        $fiscal = $this->current()['fiscal'];

        if ($fiscal['code'] === '') {
            return null;
        }

        return [
            'receipt_type' => 0,
            'items' => [array_filter([
                'title' => __('bot_payments.receipt.' . $order->bot, ['period' => $order->period('ru')], 'ru'),
                'price' => $order->tiyin(),
                'count' => 1,
                'code' => $fiscal['code'],
                'package_code' => $fiscal['package_code'] !== '' ? $fiscal['package_code'] : null,
                'vat_percent' => $fiscal['vat'],
            ], static fn ($value) => $value !== null)],
        ];
    }

    /** The key Payme signs with now: the sandbox's in test mode. */
    public function paymeKey(): string
    {
        $payme = $this->current()['payme'];

        return $payme['test'] ? $payme['test_key'] : $payme['key'];
    }

    /**
     * The bots whose Click cashier has this service id (two bots on one
     * shared cashier: both).
     *
     * @return list<string>
     */
    public function clickBots(string $serviceId): array
    {
        return array_values(array_filter(
            self::BOTS,
            fn (string $bot): bool => $serviceId !== '' && $this->clickReady($bot) && $this->click($bot)['service_id'] === $serviceId,
        ));
    }

    /** The bot asks for money: on, with a price, and a way to pay switched on and filled in (its Click, Payme, or Payme's card cashier). */
    public function ready(string $bot): bool
    {
        $one = $this->current()['bots'][$bot] ?? null;

        return $one !== null && $one['enabled'] && $one['price'] > 0 && $this->works($bot, $one['use_click'], $one['use_payme']);
    }

    /** Some way to pay is left with these switches: a switched-on one whose cashier is filled in. */
    public function works(string $bot, bool $useClick, bool $usePayme): bool
    {
        return ($useClick && $this->clickReady($bot)) || ($usePayme && ($this->paymeReady() || $this->subscribeReady()));
    }

    /** The bot shows the Click button: switched on and filled in. */
    public function clickOn(string $bot): bool
    {
        return $this->bot($bot)['use_click'] && $this->clickReady($bot);
    }

    /** The bot shows the Payme link: switched on and filled in. */
    public function paymeOn(string $bot): bool
    {
        return $this->bot($bot)['use_payme'] && $this->paymeReady();
    }

    /** The bot shows «Привязать карту» (Payme's Subscribe cashier): the Payme switch counts for it too. */
    public function cardOn(string $bot): bool
    {
        return $this->bot($bot)['use_payme'] && $this->subscribeReady();
    }

    /** @return array{enabled: bool, price: int, unit: string, months: int, days: int, use_click: bool, use_payme: bool} */
    public function bot(string $bot): array
    {
        return $this->current()['bots'][$bot] ?? ['enabled' => false, 'price' => 0, 'unit' => self::UNIT_MONTH, 'months' => 1, 'days' => self::DAYS, 'use_click' => true, 'use_payme' => true];
    }

    /**
     * What one payment gives now: months to the same day, or days.
     *
     * @return array{months: int|null, days: int}
     */
    public function term(string $bot): array
    {
        $one = $this->bot($bot);

        return $one['unit'] === self::UNIT_MONTH ? ['months' => $one['months'], 'days' => 0] : ['months' => null, 'days' => $one['days']];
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
                    'unit' => in_array($one['unit'] ?? null, self::UNITS, true) ? $one['unit'] : $bots[$bot]['unit'],
                    'months' => max(1, min(12, (int) ($one['months'] ?? $bots[$bot]['months']))),
                    'days' => max(1, min(366, (int) ($one['days'] ?? $bots[$bot]['days']))),
                    'use_click' => filter_var($one['use_click'] ?? $bots[$bot]['use_click'], FILTER_VALIDATE_BOOLEAN),
                    'use_payme' => filter_var($one['use_payme'] ?? $bots[$bot]['use_payme'], FILTER_VALIDATE_BOOLEAN),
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

        $clickShown = static fn (array $click): array => [...$click, 'secret_key' => $mask($click['secret_key'])];
        $paymeShown = static fn (array $payme): array => [...$payme, 'key' => $mask($payme['key']), 'test_key' => $mask($payme['test_key'])];

        return [
            /* The shared Click (CLICK_*: the bots without their own pay into it) and Payme, one for both. */
            'click' => [...$clickShown($now['click']), 'ready' => $now['click']['service_id'] !== '' && $now['click']['merchant_id'] !== '' && $now['click']['secret_key'] !== ''],
            'payme' => [...$paymeShown($now['payme']), 'ready' => $this->paymeReady()],
            /* Payme's Subscribe cashier: the card kept, each month taken by itself. */
            'subscribe' => (function () use ($mask): array {
                $sub = (array) config('services.payme.subscribe', []);
                $str = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

                return [
                    'id' => $str($sub['id'] ?? ''),
                    'key' => $mask($str($sub['key'] ?? '')),
                    'test_key' => $mask($str($sub['test_key'] ?? '')),
                    'test' => $this->subscribe()['test'],
                    'ready' => $this->subscribeReady(),
                ];
            })(),
            /* Each bot: its price and the Click cashier it pays into (own: its own, else the shared). */
            'bots' => array_map(
                fn (string $bot): array => [
                    ...$now['bots'][$bot],
                    'ready' => $this->ready($bot),
                    'click' => [...$clickShown($this->click($bot)), 'ready' => $this->clickReady($bot)],
                    /* Payme here: its link or its card cashier filled in (one switch for both). */
                    'payme_ready' => $this->paymeReady() || $this->subscribeReady(),
                ],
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
