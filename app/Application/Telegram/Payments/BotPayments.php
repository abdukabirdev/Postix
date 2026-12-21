<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Application\Telegram\SecurityBot\SecurityBotPayments;
use App\Application\Telegram\Services\SenderBotPayments;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The bots' subscription (the owner, 12-15): a month for a price - to the
 * same day of the next month since 12-21 (shiftMonths), or some days - paid by
 * a Click or a Payme link the bot gives as buttons. Who pays: everyone but
 * ours, the ones let in before the payment existed and the ones the admin
 * lets in for free (they have no subscription row).
 *
 *   order()     an offer to one person; its id goes into both links
 *   buttons()   the two buttons, in the person's language
 *   pay()       Click's Complete / Payme's Perform: the month (or days)
 *               added on top of what is left, the bot lets the person in
 *               and tells them
 *   refund()    Payme took a payment back: its month (or days) taken off
 *   sweep()     every few minutes: "ends in 3 days" and "ended" (shut)
 *
 * Click and Payme call our server straight
 * (BotPaymentWebhookController -> ClickMerchant / PaymeMerchant).
 */
final class BotPayments
{
    /** The same open offer is given again within this time (its links stay the same), hours. */
    private const REUSE_HOURS = 24;

    /** Open offers older than this are closed, days. */
    private const ORDER_DAYS = 30;

    /** People told in one sweep at most, per bot and kind. */
    private const SWEEP_LIMIT = 100;

    public function __construct(private readonly BotPaymentSettings $settings) {}

    public function settings(): BotPaymentSettings
    {
        return $this->settings;
    }

    public function ready(string $bot): bool
    {
        return $this->settings->ready($bot);
    }

    public function target(string $bot): BotPaymentTarget
    {
        return match ($bot) {
            BotPaymentSettings::SENDER => app(SenderBotPayments::class),
            BotPaymentSettings::SECURITY => app(SecurityBotPayments::class),
        };
    }

    public function subscription(string $bot, int $userId): ?TelegramBotSubscription
    {
        return TelegramBotSubscription::query()->where('bot', $bot)->where('telegram_user_id', $userId)->first();
    }

    /** Paid and not over yet. */
    public function active(string $bot, int $userId): bool
    {
        return $this->subscription($bot, $userId)?->active() ?? false;
    }

    /**
     * The admin let the person in for free: whatever they paid stops
     * counting, so its end shuts nothing.
     */
    public function forget(string $bot, int $userId): void
    {
        TelegramBotSubscription::query()->where('bot', $bot)->where('telegram_user_id', $userId)->delete();
    }

    /**
     * The person's open offer at today's price, made when there is none.
     * The bill keeps the person's name as it is now: the ledger reads
     * without looking anything up.
     */
    public function order(string $bot, int $userId): TelegramBotOrder
    {
        $price = $this->settings->bot($bot);
        $term = $this->settings->term($bot);

        $open = TelegramBotOrder::query()
            ->where('bot', $bot)
            ->where('telegram_user_id', $userId)
            ->where('status', TelegramBotOrder::OPEN)
            ->where('amount', $price['price'])
            ->where('days', $term['days'])
            ->when($term['months'] !== null, static fn ($query) => $query->where('months', $term['months']), static fn ($query) => $query->whereNull('months'))
            ->where('created_at', '>=', now()->subHours(self::REUSE_HOURS))
            ->latest('id')
            ->first();

        return $open ?? TelegramBotOrder::query()->create([
            'bot' => $bot,
            'telegram_user_id' => $userId,
            ...$this->person($bot, $userId),
            'amount' => $price['price'],
            'days' => $term['days'],
            'months' => $term['months'],
            'status' => TelegramBotOrder::OPEN,
        ]);
    }

    /**
     * The person's name and username as the bot knows them now.
     *
     * @return array{name: string|null, username: string|null}
     */
    private function person(string $bot, int $userId): array
    {
        $found = $this->target($bot)->people([$userId])[$userId] ?? [];
        $name = is_string($found['name'] ?? null) ? trim($found['name']) : '';
        $username = is_string($found['username'] ?? null) ? ltrim(trim($found['username']), '@') : '';

        return [
            'name' => $name === '' ? null : mb_substr($name, 0, 255),
            'username' => $username === '' ? null : mb_substr($username, 0, 64),
        ];
    }

    /**
     * The links of an order: Click's payment page (click-button) and
     * Payme's checkout. $back: where the person returns after paying
     * (the bot's chat).
     *
     * @return array{click: string|null, payme: string|null}
     */
    public function links(TelegramBotOrder $order, string $locale, ?string $back = null): array
    {
        $cashClick = $this->settings->click($order->bot);
        $cashPayme = $this->settings->current()['payme'];
        $click = null;
        $payme = null;

        /* The order's bot's own Click (or the shared one) and the one Payme (BotPaymentSettings), each when switched on for the bot. */
        if ($this->settings->clickOn($order->bot)) {
            $click = 'https://my.click.uz/services/pay?' . http_build_query(array_filter([
                'service_id' => $cashClick['service_id'],
                'merchant_id' => $cashClick['merchant_id'],
                'merchant_user_id' => $cashClick['merchant_user_id'] !== '' ? $cashClick['merchant_user_id'] : null,
                'amount' => $order->amount,
                'transaction_param' => (string) $order->id,
                'return_url' => $back,
            ], static fn ($value) => $value !== null && $value !== ''));
        }

        if ($this->settings->paymeOn($order->bot)) {
            $params = array_filter([
                'm' => $cashPayme['merchant_id'],
                'ac.' . BotPaymentSettings::PAYME_FIELD => (string) $order->id,
                'a' => (string) $order->tiyin(),
                'l' => in_array($locale, ['ru', 'uz', 'en'], true) ? $locale : 'ru',
                'c' => $back,
            ], static fn ($value) => $value !== null && $value !== '');

            $pairs = [];

            foreach ($params as $key => $value) {
                $pairs[] = $key . '=' . $value;
            }

            $payme = ($cashPayme['test'] ? 'https://test.paycom.uz/' : 'https://checkout.paycom.uz/') . base64_encode(implode(';', $pairs));
        }

        return ['click' => $click, 'payme' => $payme];
    }

    /**
     * The pay buttons under a bot's message: one row per cashier filled in,
     * the card's (auto-payment) last.
     *
     * @return list<list<array{text: string, url: string}>>
     */
    public function buttons(string $bot, int $userId, string $locale, ?string $back = null): array
    {
        if (! $this->ready($bot)) {
            return [];
        }

        $links = $this->links($this->order($bot, $userId), $locale, $back);
        $rows = [];

        foreach (['click', 'payme'] as $provider) {
            if ($links[$provider] !== null) {
                $rows[] = [['text' => __('bot_payments.btn_' . $provider, [], $locale), 'url' => $links[$provider]]];
            }
        }

        /* Payme's Subscribe cashier: the card kept, each month taken by itself (BotCards; the owner, 12-19). */
        $cards = app(BotCards::class);

        if ($this->settings->cardOn($bot)) {
            $kept = $cards->card($bot, $userId);
            $rows[] = [[
                'text' => $kept !== null
                    ? __('bot_payments.btn_card_on', ['card' => '•••• ' . $kept->last4()], $locale)
                    : __('bot_payments.btn_card', [], $locale),
                'url' => $cards->url($bot, $userId, $locale),
            ]];
        }

        /* A coupon instead of the money (the owner, 12-21): only while the bot has a coupon that works. */
        if (app(BotCoupons::class)->hasActive($bot)) {
            $rows[] = [['text' => __('bot_payments.btn_coupon', [], $locale), 'callback_data' => BotCoupons::BUTTON[$bot]]];
        }

        return $rows;
    }

    /**
     * The words the bots put the price in: "30 000" for "1 месяц".
     *
     * @return array{price: string, period: string}
     */
    public function price(string $bot, string $locale = 'ru'): array
    {
        $one = $this->settings->bot($bot);

        return ['price' => self::sum($one['price']), 'period' => self::period($this->settings->term($bot), $locale)];
    }

    /**
     * A term in words: "1 месяц", "3 месяца", "30 дней".
     *
     * @param array{months: int|null, days: int} $term
     */
    public static function period(array $term, string $locale): string
    {
        return $term['months'] !== null
            ? trans_choice('bot_payments.period.months', $term['months'], ['count' => $term['months']], $locale)
            : trans_choice('bot_payments.duration.days', $term['days'], ['count' => $term['days']], $locale);
    }

    /**
     * $months on from $base to the same day of the month (the owner, 12-21,
     * as Stripe and Netflix count): a day the month has not - its last day;
     * $anchor, the day the subscription is tied to, brings a month cut short
     * back (31.01 -> 28.02 -> 31.03). The time of day stays. $months may be
     * negative (a refund).
     *
     * @return array{0: Carbon, 1: int} the end and the day it is tied to now
     */
    public static function shiftMonths(Carbon $base, int $months, ?int $anchor = null): array
    {
        $day = $base->day;

        /* Cut short by a short month: the day it was tied to. */
        if ($anchor !== null && $anchor > $day && $day === $base->daysInMonth) {
            $day = $anchor;
        }

        $end = $base->copy()->setDay(1)->addMonths($months);
        $end->setDay(min($day, $end->daysInMonth));

        return [$end, $day];
    }

    /** A sum as the bots say it: 99 900 - with no-break spaces, so Telegram never cuts it in two (12-21). */
    public static function sum(int $amount): string
    {
        return number_format($amount, 0, '', "\u{00A0}");
    }

    /** An end as the bots say it: 21.01.2027 14:05 (time given may be minutes). */
    public static function when(Carbon $time): string
    {
        return $time->copy()->timezone(config('app.timezone'))->format('d.m.Y H:i');
    }

    /**
     * The order is paid (Click's Complete, Payme's Perform: $transaction,
     * done already), inside their transaction with the order locked: its
     * days go on top of what is left. The bot lets the person in and tells
     * them after the commit - and after the answer to Click or Payme, who
     * are waiting for it.
     */
    public function pay(TelegramBotOrder $order, TelegramBotTransaction $transaction): Carbon
    {
        $subscription = TelegramBotSubscription::query()
            ->where('bot', $order->bot)
            ->where('telegram_user_id', $order->telegram_user_id)
            ->lockForUpdate()
            ->first()
            ?? new TelegramBotSubscription(['bot' => $order->bot, 'telegram_user_id' => $order->telegram_user_id]);

        $now = now();
        $going = $subscription->exists && $subscription->paid_until->isFuture();
        $from = $going ? $subscription->paid_until->copy() : $now->copy();
        $anchor = $subscription->anchor_day;

        /* A month to the same day (12-21; tied to the day it started, a new start - today's), or days as before. */
        if ($order->months !== null && $order->months > 0) {
            [$until, $anchor] = self::shiftMonths($from, $order->months, $going ? $subscription->anchor_day : null);
        } else {
            $until = $from->copy()->addDays($order->days);
        }

        $person = $this->person($order->bot, $order->telegram_user_id);

        $subscription->forceFill([
            'paid_until' => $until,
            'anchor_day' => $anchor,
            'name' => $person['name'] ?? $order->name,
            'username' => $person['username'] ?? $order->username,
        ])->save();

        /* Paid twice (two cashiers at once): the order shows the last payment, the days are both; "from" stays the first. */
        $order->forceFill([
            'status' => TelegramBotOrder::PAID,
            'provider' => $transaction->provider,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'paid_at' => $now,
            'paid_from' => $order->paid_from ?? $from,
            'paid_until' => $until,
            'refunded_at' => null,
        ])->save();

        Log::info('Bot payment received', [
            'bot' => $order->bot,
            'order' => $order->id,
            'user_id' => $order->telegram_user_id,
            'amount' => $order->amount,
            'provider' => $transaction->provider,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'until' => $until->toIso8601String(),
        ]);

        $this->afterAnswer(fn () => $this->target($order->bot)->paid($order->telegram_user_id, $until->copy(), $order));

        return $until;
    }

    /**
     * Time of the subscription given without a payment (the owner, 12-21):
     * by hand in the panel ("+10 минут", "+7 дней") or by a coupon. It goes
     * on top of what is left, like a payment; the person is let in and
     * told. $by: the panel user, null - the person by a coupon.
     */
    public function grant(string $bot, int $userId, int $minutes, string $kind, ?int $couponId = null, ?int $by = null, ?string $note = null): Carbon
    {
        $until = DB::transaction(fn () => $this->extend($bot, $userId, $minutes, $kind, $couponId, $by, $note));

        $this->quietly(fn () => $this->target($bot)->granted($userId, $until->copy(), $kind, $minutes), $bot, 'granted');

        return $until;
    }

    /**
     * The grant's part in the database, inside the caller's transaction
     * (the subscription row locked): the new end, and the grant kept.
     */
    public function extend(string $bot, int $userId, int $minutes, string $kind, ?int $couponId = null, ?int $by = null, ?string $note = null): Carbon
    {
        $subscription = TelegramBotSubscription::query()
            ->where('bot', $bot)
            ->where('telegram_user_id', $userId)
            ->lockForUpdate()
            ->first()
            ?? new TelegramBotSubscription(['bot' => $bot, 'telegram_user_id' => $userId]);

        $from = $subscription->exists && $subscription->paid_until->isFuture() ? $subscription->paid_until->copy() : now();
        $until = $from->copy()->addMinutes($minutes);
        $person = $this->person($bot, $userId);

        $subscription->forceFill([
            'paid_until' => $until,
            'name' => $person['name'] ?? $subscription->name,
            'username' => $person['username'] ?? $subscription->username,
        ])->save();

        TelegramBotGrant::query()->create([
            'bot' => $bot,
            'telegram_user_id' => $userId,
            ...$person,
            'kind' => $kind,
            'coupon_id' => $couponId,
            'minutes' => $minutes,
            'until' => $until,
            'by_user_id' => $by,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
        ]);

        Log::info('Bot time granted', ['bot' => $bot, 'user_id' => $userId, 'kind' => $kind, 'minutes' => $minutes, 'coupon' => $couponId, 'by' => $by, 'until' => $until->toIso8601String()]);

        return $until;
    }

    /**
     * A length of time in words: "10 минут", "7 дней", "1 час 30 минут".
     */
    public static function duration(int $minutes, string $locale): string
    {
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;
        $parts = [];

        foreach (['days' => $days, 'hours' => $hours, 'minutes' => $rest] as $unit => $count) {
            if ($count > 0) {
                $parts[] = trans_choice('bot_payments.duration.' . $unit, $count, ['count' => $count], $locale);
            }
        }

        return $parts !== [] ? implode(' ', $parts) : trans_choice('bot_payments.duration.minutes', 0, ['count' => 0], $locale);
    }

    /**
     * Payme took a done payment back ($transaction, refunded already): its
     * days come off the subscription; nothing left - the bot shuts the
     * person. The bill shows the refund unless another payment of it still
     * stands (paid twice).
     */
    public function refund(TelegramBotOrder $order, TelegramBotTransaction $transaction): void
    {
        $subscription = TelegramBotSubscription::query()
            ->where('bot', $order->bot)
            ->where('telegram_user_id', $order->telegram_user_id)
            ->lockForUpdate()
            ->first();

        $standing = $order->transactions()
            ->where('status', TelegramBotTransaction::DONE)
            ->whereKeyNot($transaction->id)
            ->latest('id')
            ->first();

        $order->forceFill($standing === null
            ? ['status' => TelegramBotOrder::REFUNDED, 'refunded_at' => now()]
            : ['provider' => $standing->provider, 'provider_transaction_id' => $standing->provider_transaction_id])->save();

        Log::info('Bot payment refunded', [
            'bot' => $order->bot,
            'order' => $order->id,
            'user_id' => $order->telegram_user_id,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'still_paid' => $standing !== null,
        ]);

        if ($subscription === null) {
            return;
        }

        $until = $order->months !== null && $order->months > 0
            ? self::shiftMonths($subscription->paid_until, -$order->months, $subscription->anchor_day)[0]
            : $subscription->paid_until->copy()->subDays($order->days);
        $left = $until->isFuture() ? $until : null;

        $subscription->forceFill([
            'paid_until' => $until,
            /* Told by refunded(): the sweep does not say "ended" again. */
            'ended_for' => $left === null ? $until : $subscription->ended_for,
        ])->save();

        $this->afterAnswer(fn () => $this->target($order->bot)->refunded($order->telegram_user_id, $left?->copy(), $order));
    }

    /**
     * Over now and not told yet: shut and told at once (a person writing
     * to the bot before the sweep came by).
     *
     * @return bool shut just now
     */
    public function lapse(string $bot, int $userId): bool
    {
        if (! $this->ready($bot)) {
            return false;
        }

        $subscription = $this->subscription($bot, $userId);

        if ($subscription === null || $subscription->active() || $subscription->ended_for?->equalTo($subscription->paid_until)) {
            return false;
        }

        $subscription->forceFill(['ended_for' => $subscription->paid_until])->save();
        $this->target($bot)->ended($userId);

        return true;
    }

    /**
     * Every few minutes (telegram:bot-payments): the ended subscriptions
     * shut and told, the ones ending in a few days reminded (once each),
     * old open offers closed. A bot that does not ask for money now shuts
     * nobody.
     *
     * @return int people told
     */
    public function sweep(): int
    {
        $told = 0;
        $remind = $this->settings->current()['remind_days'];

        /* The kept cards first: a month taken a day ahead is never shut. */
        app(BotCards::class)->sweep();

        foreach (BotPaymentSettings::BOTS as $bot) {
            if (! $this->ready($bot)) {
                continue;
            }

            $target = $this->target($bot);

            TelegramBotSubscription::query()
                ->where('bot', $bot)
                ->where('paid_until', '<=', now())
                ->where(static fn ($query) => $query->whereNull('ended_for')->orWhereColumn('ended_for', '!=', 'paid_until'))
                ->orderBy('paid_until')
                ->limit(self::SWEEP_LIMIT)
                ->get()
                ->each(function (TelegramBotSubscription $subscription) use ($target, $bot, &$told): void {
                    $subscription->forceFill(['ended_for' => $subscription->paid_until])->save();
                    $told += $this->quietly(fn () => $target->ended($subscription->telegram_user_id), $bot, 'ended');
                });

            if ($remind === 0) {
                continue;
            }

            TelegramBotSubscription::query()
                ->where('bot', $bot)
                ->where('paid_until', '>', now())
                ->where('paid_until', '<=', now()->addDays($remind))
                ->where(static fn ($query) => $query->whereNull('reminded_for')->orWhereColumn('reminded_for', '!=', 'paid_until'))
                /* A kept card pays by itself: no "pay before the end". */
                ->where(static fn ($query) => BotCards::excludeKept($query))
                ->orderBy('paid_until')
                ->limit(self::SWEEP_LIMIT)
                ->get()
                ->each(function (TelegramBotSubscription $subscription) use ($target, $bot, &$told): void {
                    $subscription->forceFill(['reminded_for' => $subscription->paid_until])->save();
                    $told += $this->quietly(fn () => $target->remind($subscription->telegram_user_id, $subscription->paid_until->copy()), $bot, 'remind');
                });
        }

        TelegramBotOrder::query()
            ->where('status', TelegramBotOrder::OPEN)
            ->where('created_at', '<', now()->subDays(self::ORDER_DAYS))
            ->whereDoesntHave('transactions', static fn ($query) => $query->where('status', TelegramBotTransaction::CREATED))
            ->update(['status' => TelegramBotOrder::CANCELLED, 'cancelled_at' => now(), 'updated_at' => now()]);

        return $told;
    }

    /**
     * Work for after the answer to Click or Payme (and after the commit):
     * telling the person in Telegram takes its time, and they are waiting.
     * From the console (the sweep, tests) it runs at once.
     */
    private function afterAnswer(Closure $work): void
    {
        DB::afterCommit(function () use ($work): void {
            if (app()->runningInConsole()) {
                $this->quietly($work, 'any', 'after answer');

                return;
            }

            $done = false;

            /* Once: a long-lived app runs every callback ever registered at each end. */
            app()->terminating(function () use ($work, &$done): void {
                if ($done) {
                    return;
                }

                $done = true;
                $this->quietly($work, 'any', 'after answer');
            });
        });
    }

    private function quietly(Closure $work, string $bot, string $what): int
    {
        try {
            $work();

            return 1;
        } catch (Throwable $e) {
            Log::warning('Bot payments: telling failed', ['bot' => $bot, 'what' => $what, 'error' => $e->getMessage()]);

            return 0;
        }
    }
}
