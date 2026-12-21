<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotCard;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Auto-payment by a kept card (the owner, 12-19; Payme's Subscribe API,
 * PaymeSubscribe): the bot's third button opens our card page, the person
 * types the card, gets Payme's SMS code and types it; the card is kept at
 * Payme, we keep its token. The month is taken at once when nothing is
 * paid now, and then by itself a day before each end. Click and the plain
 * Payme link stay as they are.
 *
 *   url()       the card page of one person, signed, for a week
 *   start()     the card -> Payme sends the SMS code
 *   confirm()   the code -> the card kept, the month taken when due
 *   remove()    the card forgotten here and at Payme
 *   sweep()     a day before the end: taken; up to 3 tries 6 hours apart,
 *               the last one failed - the person told with the pay buttons
 */
final class BotCards
{
    /** The card page's link lives this long, days. */
    public const LINK_DAYS = 7;

    /** Taken this long before the paid month ends, hours. */
    public const AHEAD_HOURS = 24;

    /** Tries per month before the person is told. */
    public const TRIES = 3;

    /** Between the tries, hours. */
    public const TRY_GAP_HOURS = 6;

    public function __construct(
        private readonly BotPayments $payments,
        private readonly PaymeSubscribe $payme,
    ) {}

    public function ready(): bool
    {
        return $this->payments->settings()->subscribeReady();
    }

    /** The person's kept card in this bot. */
    public function card(string $bot, int $userId): ?TelegramBotCard
    {
        return TelegramBotCard::query()->where('bot', $bot)->where('telegram_user_id', $userId)->where('is_active', true)->first();
    }

    public function url(string $bot, int $userId, string $locale): string
    {
        return URL::temporarySignedRoute('telegram.card', now()->addDays(self::LINK_DAYS), [
            'bot' => $bot,
            'user' => $userId,
            'l' => in_array($locale, ['ru', 'uz'], true) ? $locale : 'ru',
        ]);
    }

    /**
     * The card typed in: Payme makes its token and sends the SMS code.
     *
     * @return array{token: string, phone: string, wait: int}
     *
     * @throws PaymeSubscribeError
     */
    public function start(string $number, string $expire): array
    {
        $card = $this->payme->createCard($number, $expire);
        $token = is_string($card['token'] ?? null) ? $card['token'] : '';

        if ($token === '') {
            throw new PaymeSubscribeError(0, 'no token');
        }

        $sent = $this->payme->sendCode($token);

        return [
            'token' => $token,
            'phone' => is_string($sent['phone'] ?? null) ? $sent['phone'] : '',
            'wait' => (int) ($sent['wait'] ?? 60000),
        ];
    }

    /**
     * The SMS code: the card is kept (an old one of the person's in this
     * bot forgotten) and, when nothing is paid now, the month taken.
     *
     * @return array{card: string, charged: bool, until: string|null, error: string|null}
     *
     * @throws PaymeSubscribeError a wrong code, a card Payme will not keep
     */
    public function confirm(string $bot, int $userId, string $token, string $code): array
    {
        $card = $this->payme->verify($token, $code);
        $checked = $this->payme->check($token);
        $card = [...$card, ...$checked];

        if (($card['verify'] ?? false) !== true) {
            throw new PaymeSubscribeError(0, 'not verified');
        }

        if (($card['recurrent'] ?? true) === false) {
            $this->quietRemove($token);

            throw new PaymeSubscribeError(-1, 'recurrent');
        }

        $old = $this->card($bot, $userId);

        $kept = TelegramBotCard::query()->updateOrCreate(
            ['bot' => $bot, 'telegram_user_id' => $userId],
            [
                'token' => $token,
                'number' => mb_substr((string) ($card['number'] ?? ''), 0, 32),
                'expire' => $this->expire((string) ($card['expire'] ?? '')),
                'is_active' => true,
                'charge_for' => null,
                'charge_tries' => 0,
                'error' => null,
                'removed_at' => null,
            ],
        );

        if ($old !== null && $old->token !== $token) {
            $this->quietRemove($old->token);
        }

        Log::info('Bot card kept', ['bot' => $bot, 'user_id' => $userId, 'card' => $kept->last4()]);

        $subscription = $this->payments->subscription($bot, $userId);

        if ($subscription !== null && $subscription->paid_until->isAfter(now()->addHours(self::AHEAD_HOURS))) {
            return ['card' => $kept->last4(), 'charged' => false, 'until' => $subscription->paid_until->format('d.m.Y'), 'error' => null];
        }

        $error = $this->charge($kept);
        $until = $this->payments->subscription($bot, $userId)?->paid_until;

        return ['card' => $kept->last4(), 'charged' => $error === null, 'until' => $until?->format('d.m.Y'), 'error' => $error];
    }

    public function remove(string $bot, int $userId): void
    {
        $card = $this->card($bot, $userId);

        if ($card === null) {
            return;
        }

        $this->quietRemove($card->token);
        $card->forceFill(['is_active' => false, 'removed_at' => now()])->save();

        Log::info('Bot card removed', ['bot' => $bot, 'user_id' => $userId, 'card' => $card->last4()]);
    }

    /**
     * The scheduler (telegram:bot-payments, with BotPayments::sweep): the
     * cards whose month ends within a day, taken.
     *
     * @return int months taken
     */
    public function sweep(): int
    {
        if (! $this->ready()) {
            return 0;
        }

        $taken = 0;

        foreach (BotPaymentSettings::BOTS as $bot) {
            if (! $this->payments->ready($bot)) {
                continue;
            }

            TelegramBotCard::query()
                ->where('bot', $bot)
                ->where('is_active', true)
                ->whereExists(static fn ($query) => $query
                    ->from('telegram_bot_subscriptions')
                    ->whereColumn('telegram_bot_subscriptions.bot', 'telegram_bot_cards.bot')
                    ->whereColumn('telegram_bot_subscriptions.telegram_user_id', 'telegram_bot_cards.telegram_user_id')
                    ->where('paid_until', '<=', now()->addHours(self::AHEAD_HOURS)))
                ->limit(100)
                ->get()
                ->each(function (TelegramBotCard $card) use (&$taken): void {
                    $subscription = $this->payments->subscription($card->bot, $card->telegram_user_id);

                    /* Free now, denied or banned (12-19): the card waits, no tries counted, nobody told. */
                    if ($subscription === null || ! $this->payments->target($card->bot)->canPay($card->telegram_user_id)) {
                        return;
                    }

                    $for = $subscription->paid_until;
                    $same = $card->charge_for?->equalTo($for) ?? false;

                    /* This month's tries used up, or the last one too fresh. */
                    if ($same && ($card->charge_tries >= self::TRIES || ($card->tried_at?->isAfter(now()->subHours(self::TRY_GAP_HOURS)) ?? false))) {
                        return;
                    }

                    $card->forceFill(['charge_for' => $for, 'charge_tries' => $same ? $card->charge_tries + 1 : 1])->save();

                    if ($this->charge($card) === null) {
                        $taken++;

                        return;
                    }

                    if ($card->charge_tries >= self::TRIES) {
                        $this->payments->target($card->bot)->cardFailed($card->telegram_user_id, $card->last4());
                    }
                });
        }

        return $taken;
    }

    /** The people whose month is taken by itself: the "ends soon" reminder is not for them. */
    public static function excludeKept(mixed $query): void
    {
        $query->whereNotExists(static fn ($sub) => $sub
            ->from('telegram_bot_cards')
            ->whereColumn('telegram_bot_cards.bot', 'telegram_bot_subscriptions.bot')
            ->whereColumn('telegram_bot_cards.telegram_user_id', 'telegram_bot_subscriptions.telegram_user_id')
            ->where('telegram_bot_cards.is_active', true));
    }

    /**
     * One month from the card: Payme's bill, paid from the token; paid -
     * the days on top of what is left (BotPayments::pay), the bot tells.
     *
     * @return string|null why it failed; null - taken
     */
    private function charge(TelegramBotCard $card): ?string
    {
        $card->forceFill(['tried_at' => now()])->save();

        if (! $this->payments->target($card->bot)->canPay($card->telegram_user_id)) {
            return $this->failed($card, 'shut out by the admin');
        }

        $order = $this->payments->order($card->bot, $card->telegram_user_id);
        $receiptId = null;

        try {
            $receipt = $this->payme->createReceipt($order->tiyin(), $order->id, $this->payments->settings()->receiptDetail($order));
            $receiptId = is_string($receipt['_id'] ?? null) ? $receipt['_id'] : null;

            if ($receiptId === null) {
                throw new PaymeSubscribeError(0, 'no receipt id');
            }

            $paid = $this->payme->pay($receiptId, $card->token);
        } catch (PaymeSubscribeError $e) {
            if ($receiptId !== null) {
                $this->quietly(fn () => $this->payme->cancel($receiptId));
            }

            return $this->failed($card, trim($e->paymeCode . ' ' . $e->getMessage()));
        }

        if ((int) ($paid['state'] ?? 0) !== PaymeSubscribe::PAID) {
            $this->quietly(fn () => $this->payme->cancel($receiptId));

            return $this->failed($card, 'receipt state ' . ($paid['state'] ?? '?'));
        }

        DB::transaction(function () use ($order, $receiptId): void {
            $locked = TelegramBotOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $moment = TelegramBotTransaction::moment();

            $transaction = TelegramBotTransaction::query()->create([
                'order_id' => $locked->id,
                'provider' => TelegramBotTransaction::PAYME_CARD,
                'provider_transaction_id' => $receiptId,
                'status' => TelegramBotTransaction::DONE,
                'amount' => $locked->amount,
                'create_time' => $moment,
                'perform_time' => $moment,
            ]);

            $this->payments->pay($locked, $transaction);
        });

        $card->forceFill(['charged_at' => now(), 'charge_tries' => 0, 'charge_for' => null, 'error' => null])->save();

        return null;
    }

    private function failed(TelegramBotCard $card, string $why): string
    {
        $card->forceFill(['error' => mb_substr($why, 0, 255)])->save();

        Log::warning('Bot card: not taken', ['bot' => $card->bot, 'user_id' => $card->telegram_user_id, 'card' => $card->last4(), 'why' => $why]);

        return $why;
    }

    /** Payme's "0328" as 03/28. */
    private function expire(string $expire): ?string
    {
        $digits = preg_replace('/\D/', '', $expire) ?? '';

        return strlen($digits) === 4 ? substr($digits, 0, 2) . '/' . substr($digits, 2) : null;
    }

    private function quietRemove(string $token): void
    {
        $this->quietly(fn () => $this->payme->remove($token));
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (PaymeSubscribeError $e) {
            Log::info('Bot card: Payme said no', ['code' => $e->paymeCode, 'error' => $e->getMessage()]);
        }
    }
}
