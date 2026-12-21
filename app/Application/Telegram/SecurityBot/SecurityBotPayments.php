<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPaymentTarget;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The profile bot's subscription (the owner, 12-15): a profile not let in
 * gets, after the terms, 30 days for a price with a Click and a Payme
 * button; paying lets every profile of that person in at once (access
 * paid), the admin only told. The admin can still let anyone in for free.
 * Free for good: ours (OperationUser), the admin, the ones let in before.
 *
 * The end of a paid month: access expired - the bot stops telling of
 * deleted messages, the buttons to pay again.
 */
final class SecurityBotPayments implements BotPaymentTarget
{
    private const BOT = BotPaymentSettings::SECURITY;

    public function __construct(
        private readonly BotPayments $payments,
        private readonly SecurityBotOut $out,
        private readonly SecurityBotAccess $access,
        private readonly SecurityBotSettings $settings,
    ) {}

    /** The bot asks the ones not let in for money now. */
    public function ready(): bool
    {
        return $this->payments->ready(self::BOT);
    }

    /**
     * The offer to the profile's owner: the words of $key
     * (security_bot.pay.*) with the price, the pay buttons under them.
     *
     * @throws BotApiError
     */
    public function offer(TelegramSecurityBotConnection $connection, string $key, array $replace = []): void
    {
        $locale = $connection->locale();
        $until = $this->payments->subscription(self::BOT, $connection->user_id)?->paid_until;

        $this->out->text($connection->ownerChat(), __('security_bot.pay.' . $key, [
            ...$this->payments->price(self::BOT),
            'until' => $until?->format('d.m.Y') ?? '',
            ...$replace,
        ], $locale), SecurityBotOut::keyboard($this->payments->buttons(self::BOT, $connection->user_id, $locale, $this->back())));
    }

    /** What the admin's request says now: waits for the payment, the free button. */
    public function adminLine(): string
    {
        return $this->ready() ? "\n\n" . __('security_bot.pay.admin_waits', [], 'ru') : '';
    }

    public function allowLabel(): string
    {
        return __($this->ready() ? 'security_bot.pay.allow_free' : 'security_bot.buttons.allow', [], 'ru');
    }

    /** Only the ones on the payment: not ours, not let in free, not denied or banned (12-19). */
    public function canPay(int $userId): bool
    {
        $connection = $this->latest($userId);

        return $connection === null
            || in_array($connection->access, [null, SecurityBotAccess::PENDING, SecurityBotAccess::EXPIRED, SecurityBotAccess::PAID], true);
    }

    public function paid(int $userId, Carbon $until, TelegramBotOrder $order): void
    {
        $connections = TelegramSecurityBotConnection::query()->where('user_id', $userId)->get();
        $closed = false;

        foreach ($connections as $connection) {
            if (in_array($connection->access, [null, SecurityBotAccess::PENDING, SecurityBotAccess::EXPIRED], true)) {
                $connection->forceFill(['access' => SecurityBotAccess::PAID, 'access_at' => now()])->save();
            }

            $closed = $closed || in_array($connection->access, [SecurityBotAccess::DENIED, SecurityBotAccess::BANNED], true);
        }

        Log::info('Security bot paid', ['user_id' => $userId, 'order' => $order->id, 'until' => $until->toIso8601String()]);

        $latest = $this->latest($userId);
        $price = BotPayments::sum($order->amount);

        if ($latest !== null && ! $closed) {
            $this->quietly(fn () => $this->out->text($latest->ownerChat(), __('security_bot.pay.paid', [
                'price' => $price,
                'until' => $until->format('d.m.Y'),
            ], $latest->locale()) . ($latest->is_enabled ? "\n\n" . __('security_bot.welcome', [], $latest->locale()) : '')));

            if ($latest->is_enabled) {
                $latest->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
            }
        }

        $admin = $this->access->adminId();

        if ($admin !== null && $admin !== $userId) {
            $person = TelegramSecurityBotUser::query()->where('user_id', $userId)->first();

            $this->quietly(fn () => $this->out->text($admin, __($closed ? 'security_bot.pay.admin_closed_paid' : 'security_bot.pay.admin_paid', [
                'price' => $price,
                'provider' => ucfirst((string) $order->provider),
                'who' => SecurityBotOut::person($userId, $person?->name ?? $latest?->name),
                'username' => ($person?->username ?? $latest?->username) !== null ? '@' . SecurityBotOut::e($person?->username ?? $latest?->username) : '',
                'id' => $userId,
                'until' => $until->format('d.m.Y'),
            ], 'ru')));
        }
    }

    public function ended(int $userId): void
    {
        $connections = TelegramSecurityBotConnection::query()->where('user_id', $userId)->get();

        /* Free by now (ours, the admin, let in by the admin): the old payment shuts nothing. */
        if ($connections->contains(static fn ($c) => in_array($c->access, [SecurityBotAccess::OPERATOR, SecurityBotAccess::ALLOWED, SecurityBotAccess::ADMIN], true))) {
            $this->payments->forget(self::BOT, $userId);

            return;
        }

        $shut = 0;

        foreach ($connections as $connection) {
            if (in_array($connection->access, [SecurityBotAccess::PAID, SecurityBotAccess::EXPIRED], true)) {
                $connection->forceFill(['access' => SecurityBotAccess::EXPIRED, 'access_at' => now()])->save();
                $shut++;
            }
        }

        $latest = $this->latest($userId);

        if ($shut > 0 && $latest !== null) {
            Log::info('Security bot subscription ended', ['user_id' => $userId]);
            $this->quietly(fn () => $this->offer($latest, 'ended'));
        }
    }

    public function refunded(int $userId, ?Carbon $until, TelegramBotOrder $order): void
    {
        $latest = $this->latest($userId);
        $price = BotPayments::sum($order->amount);

        if ($until !== null) {
            if ($latest !== null) {
                $this->quietly(fn () => $this->out->text($latest->ownerChat(), __('security_bot.pay.refunded', ['price' => $price, 'until' => $until->format('d.m.Y')], $latest->locale())));
            }

            return;
        }

        TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->where('access', SecurityBotAccess::PAID)
            ->update(['access' => SecurityBotAccess::EXPIRED, 'access_at' => now()]);

        if ($latest !== null) {
            $this->quietly(fn () => $this->offer($latest->fresh() ?? $latest, 'refunded_off', ['price' => $price]));
        }
    }

    public function cardFailed(int $userId, string $card): void
    {
        $latest = $this->latest($userId);

        if ($latest === null) {
            return;
        }

        $this->quietly(fn () => $this->offer($latest, 'card_failed', ['card' => '•••• ' . $card]));
    }

    public function remind(int $userId, Carbon $until): void
    {
        $latest = $this->latest($userId);

        if ($latest === null || $latest->access !== SecurityBotAccess::PAID || ! $latest->is_enabled) {
            return;
        }

        $this->offer($latest, 'ends_soon', ['until' => $until->format('d.m.Y')]);
    }

    public function people(array $userIds): array
    {
        $people = TelegramSecurityBotUser::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $profiles = TelegramSecurityBotConnection::query()->whereIn('user_id', $userIds)->latest('id')->get()->unique('user_id')->keyBy('user_id');

        $found = [];

        foreach ($userIds as $id) {
            $found[$id] = [
                'name' => $people->get($id)?->name ?? $profiles->get($id)?->name,
                'username' => $people->get($id)?->username ?? $profiles->get($id)?->username,
            ];
        }

        return $found;
    }

    /** The person's profile the bot speaks through: switched on first, then the newest. */
    private function latest(int $userId): ?TelegramSecurityBotConnection
    {
        return TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->orderByDesc('is_enabled')
            ->orderByDesc('id')
            ->first();
    }

    /** Back to the bot's chat after paying. */
    private function back(): ?string
    {
        $username = $this->settings->current()['bot']['username'] ?? null;

        return is_string($username) && $username !== '' ? 'https://t.me/' . $username : null;
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (BotApiError $e) {
            Log::info('Security bot payments: not told', ['error' => $e->reason()]);
        }
    }
}
