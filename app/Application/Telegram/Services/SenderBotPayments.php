<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPaymentTarget;
use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The sender bot's subscription (the owner, 12-15): a new person, after
 * the language, is offered 30 days for a price with a Click and a Payme
 * button; paying lets them in at once (approved), the admin only told.
 * The admin can still let anyone in for free (the old «Разрешить»).
 * Free for good: ours, the admin, everyone let in before the payment.
 *
 * The end of a paid month: status expired - no new posts (the running ones
 * go on), the buttons to pay again.
 *
 * 12-21 (the owner): a coupon or time given in the panel lets in the same
 * way (granted()); a person put on the payment by hand (on_payment) pays
 * like anyone, one of ours too.
 */
final class SenderBotPayments implements BotPaymentTarget
{
    private const BOT = BotPaymentSettings::SENDER;

    public function __construct(
        private readonly SenderBotSettings $settings,
        private readonly BotPayments $payments,
    ) {}

    /** The bot asks new people for money now. */
    public function ready(): bool
    {
        return $this->payments->ready(self::BOT);
    }

    /** Has paid at least once and is not let in for free since. */
    public function paying(TelegramSenderBotUser $user): bool
    {
        return $this->payments->subscription(self::BOT, $user->telegram_user_id) !== null;
    }

    public function until(TelegramSenderBotUser $user): ?Carbon
    {
        return $this->payments->subscription(self::BOT, $user->telegram_user_id)?->paid_until;
    }

    /**
     * The offer: the words of $key (sender_bot.pay.*) with the price, and
     * the pay buttons under them.
     *
     * @throws BotApiError
     */
    public function offer(BotApi $api, TelegramSenderBotUser $user, string $key, array $replace = []): void
    {
        $locale = $user->locale();
        $until = $this->until($user);

        $api->call('sendMessage', array_filter([
            'chat_id' => $user->telegram_user_id,
            'parse_mode' => 'HTML',
            'text' => __('sender_bot.pay.' . $key, [
                ...$this->payments->price(self::BOT, $locale),
                'until' => $until?->format('d.m.Y') ?? '',
                ...$replace,
            ], $locale),
            'reply_markup' => ($rows = $this->payments->buttons(self::BOT, $user->telegram_user_id, $locale, $this->back())) !== []
                ? ['inline_keyboard' => $rows]
                : null,
        ], static fn ($value) => $value !== null));
    }

    /**
     * The paid month is over and the sweep has not come by yet: shut and
     * told now.
     *
     * @return bool shut just now
     */
    public function lapse(TelegramSenderBotUser $user): bool
    {
        return $this->payments->lapse(self::BOT, $user->telegram_user_id);
    }

    /** The admin of the bot asked to let in, as the request goes now. */
    public function adminLine(): string
    {
        return $this->ready() ? "\n\n" . __('sender_bot.pay.admin_waits', [], SenderBotDialog::ADMIN_LOCALE) : '';
    }

    /** The admin let the person in for free: what they paid stops counting. */
    public function letInFree(TelegramSenderBotUser $user): void
    {
        $this->payments->forget(self::BOT, $user->telegram_user_id);
    }

    public function canPay(int $userId): bool
    {
        $user = $this->user($userId);

        return $user !== null && ! in_array($user->status, [TelegramSenderBotUser::STATUS_REJECTED, TelegramSenderBotUser::STATUS_BLOCKED], true);
    }

    /**
     * Uses the bot for free: the admin, ours, or let in with no payment -
     * unless put on the payment by hand in the panel (on_payment, 12-21).
     */
    public function free(int $userId): bool
    {
        $user = $this->user($userId);

        if ($user === null || $user->on_payment) {
            return false;
        }

        return $this->settings->isAdmin($userId)
            || $user->operation_user_id !== null
            || ($user->status === TelegramSenderBotUser::STATUS_APPROVED && ! $this->paying($user));
    }

    /**
     * The offer as the person stands now (the panel's «Отправить счёт»):
     * paid - till when and how to add days; ended - to pay again; never
     * paid - the price.
     *
     * @throws BotApiError
     */
    public function offerPerson(TelegramSenderBotUser $user): void
    {
        $api = $this->settings->api() ?? throw new BotApiError('no bot', 0);
        $until = $this->until($user);

        $this->offer($api, $user, match (true) {
            $until !== null && $until->isFuture() => 'status',
            $until !== null => 'ended',
            default => 'needed',
        });
    }

    public function granted(int $userId, Carbon $until, string $kind, int $minutes): void
    {
        $user = $this->user($userId);

        if ($user === null || ! $this->canPay($userId)) {
            return;
        }

        if ($user->status !== TelegramSenderBotUser::STATUS_APPROVED) {
            $user->forceFill([
                'status' => TelegramSenderBotUser::STATUS_APPROVED,
                'decided_at' => now(),
                'requested_at' => $user->requested_at ?? now(),
            ])->save();
        }

        SenderBotHistory::add('granted', $kind === TelegramBotGrant::COUPON ? TelegramSenderBotEvent::ACTOR_USER : TelegramSenderBotEvent::ACTOR_ADMIN, $user, data: [
            'kind' => $kind,
            'time' => BotPayments::duration($minutes, 'ru'),
            'until' => BotPayments::when($until),
        ]);

        $api = $this->settings->api();

        if ($api === null) {
            return;
        }

        $locale = $user->locale();

        $this->quietly(fn () => $api->call('sendMessage', [
            'chat_id' => $user->telegram_user_id,
            'text' => __($kind === TelegramBotGrant::COUPON ? 'bot_payments.coupon.ok' : 'bot_payments.granted', [
                'time' => BotPayments::duration($minutes, $locale),
                'until' => BotPayments::when($until),
            ], $locale),
            'reply_markup' => app(SenderBotDialog::class)->menuKeyboard($user),
        ]));

        if ($kind === TelegramBotGrant::COUPON) {
            $this->tellAdmin($api, 'admin_coupon', $user, ['time' => BotPayments::duration($minutes, 'ru'), 'until' => BotPayments::when($until)]);
        }
    }

    public function paid(int $userId, Carbon $until, TelegramBotOrder $order): void
    {
        $user = $this->user($userId);

        if ($user === null) {
            return;
        }

        $blocked = $user->status === TelegramSenderBotUser::STATUS_BLOCKED;

        if (! $blocked) {
            $user->forceFill([
                'status' => TelegramSenderBotUser::STATUS_APPROVED,
                'decided_at' => now(),
                'requested_at' => $user->requested_at ?? now(),
            ])->save();
        }

        /* The panel's history puts these into its words as they are. */
        SenderBotHistory::add('paid', TelegramSenderBotEvent::ACTOR_USER, $user, data: [
            'order' => $order->id,
            'amount' => BotPayments::sum($order->amount),
            'provider' => ucfirst((string) $order->provider),
            'until' => $until->format('d.m.Y'),
        ]);

        $api = $this->settings->api();

        if ($api === null) {
            return;
        }

        if (! $blocked) {
            $this->quietly(fn () => $api->call('sendMessage', [
                'chat_id' => $user->telegram_user_id,
                'parse_mode' => 'HTML',
                'text' => __('sender_bot.pay.paid', ['price' => BotPayments::sum($order->amount), 'until' => $until->format('d.m.Y')], $user->locale()),
                'reply_markup' => app(SenderBotDialog::class)->menuKeyboard($user),
            ]));
        }

        $this->tellAdmin($api, $blocked ? 'admin_blocked_paid' : 'admin_paid', $user, [
            'price' => BotPayments::sum($order->amount),
            'provider' => ucfirst((string) $order->provider),
            'until' => $until->format('d.m.Y'),
        ]);
    }

    public function ended(int $userId): void
    {
        $user = $this->user($userId);

        if ($user === null) {
            return;
        }

        /* Free by now (ours, the admin): the old payment shuts nothing - unless put on the payment by hand. */
        if (! $user->on_payment && ($user->operation_user_id !== null || $this->settings->isAdmin($user->telegram_user_id))) {
            $this->payments->forget(self::BOT, $userId);

            return;
        }

        if (! in_array($user->status, [TelegramSenderBotUser::STATUS_APPROVED, TelegramSenderBotUser::STATUS_EXPIRED], true)) {
            return;
        }

        $user->forceFill(['status' => TelegramSenderBotUser::STATUS_EXPIRED, 'step' => null, 'draft' => null])->save();
        SenderBotHistory::add('expired', TelegramSenderBotEvent::ACTOR_USER, $user);

        $api = $this->settings->api();

        if ($api !== null) {
            $this->quietly(fn () => $this->offer($api, $user, 'ended'));
        }
    }

    public function refunded(int $userId, ?Carbon $until, TelegramBotOrder $order): void
    {
        $user = $this->user($userId);

        if ($user === null) {
            return;
        }

        SenderBotHistory::add('refunded', TelegramSenderBotEvent::ACTOR_USER, $user, data: ['order' => $order->id, 'amount' => BotPayments::sum($order->amount)]);

        $api = $this->settings->api();
        $price = BotPayments::sum($order->amount);

        if ($until !== null) {
            if ($api !== null) {
                $this->quietly(fn () => $api->call('sendMessage', [
                    'chat_id' => $user->telegram_user_id,
                    'parse_mode' => 'HTML',
                    'text' => __('sender_bot.pay.refunded', ['price' => $price, 'until' => $until->format('d.m.Y')], $user->locale()),
                ]));
            }

            return;
        }

        if ($user->status === TelegramSenderBotUser::STATUS_APPROVED) {
            $user->forceFill(['status' => TelegramSenderBotUser::STATUS_EXPIRED, 'step' => null, 'draft' => null])->save();
        }

        if ($api !== null) {
            $this->quietly(fn () => $this->offer($api, $user, 'refunded_off', ['price' => $price]));
        }
    }

    public function cardFailed(int $userId, string $card): void
    {
        $user = $this->user($userId);
        $api = $this->settings->api();

        if ($user === null || $api === null) {
            return;
        }

        $this->quietly(fn () => $this->offer($api, $user, 'card_failed', ['card' => '•••• ' . $card]));
    }

    public function remind(int $userId, Carbon $until): void
    {
        $user = $this->user($userId);
        $api = $this->settings->api();

        if ($user === null || $api === null || $user->status !== TelegramSenderBotUser::STATUS_APPROVED) {
            return;
        }

        $this->offer($api, $user, 'ends_soon', ['until' => $until->format('d.m.Y')]);
    }

    public function people(array $userIds): array
    {
        return TelegramSenderBotUser::query()
            ->whereIn('telegram_user_id', $userIds)
            ->get()
            ->mapWithKeys(static fn (TelegramSenderBotUser $user): array => [
                $user->telegram_user_id => ['name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: null, 'username' => $user->username],
            ])
            ->all();
    }

    /** Back to the bot's chat after paying. */
    private function back(): ?string
    {
        $username = $this->settings->current()['bot']['username'] ?? null;

        return is_string($username) && $username !== '' ? 'https://t.me/' . $username : null;
    }

    private function user(int $userId): ?TelegramSenderBotUser
    {
        return TelegramSenderBotUser::query()->where('telegram_user_id', $userId)->first();
    }

    /** @param array<string, string> $replace */
    private function tellAdmin(BotApi $api, string $key, TelegramSenderBotUser $user, array $replace): void
    {
        $admin = $this->settings->adminId();

        if ($admin === null || $admin === $user->telegram_user_id || ! $this->settings->notify()['via_bot']) {
            return;
        }

        $this->quietly(fn () => $api->call('sendMessage', [
            'chat_id' => $admin,
            'text' => __('sender_bot.pay.' . $key, [
                ...$replace,
                'name' => $user->name(),
                'username' => $user->username !== null ? '@' . $user->username . "\n" : '',
                'id' => (string) $user->telegram_user_id,
            ], SenderBotDialog::ADMIN_LOCALE),
            'link_preview_options' => ['is_disabled' => true],
        ]));
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (BotApiError $e) {
            Log::info('Sender bot payments: not told', ['error' => $e->reason()]);
        }
    }
}
