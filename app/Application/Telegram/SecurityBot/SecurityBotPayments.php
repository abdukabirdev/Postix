<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPaymentTarget;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The profile bot's subscription (the owner, 12-15): 30 days for a price
 * with a Click and a Payme button; paying lets every profile of that
 * person in at once (access paid), the admin only told. The admin can
 * still let anyone in for free. Free for good: ours (OperationUser), the
 * admin, the ones let in before.
 *
 * 12-21 (the owner): the price comes right after «Приступить к
 * использованию», before the bot is added to the profile - the person pays
 * first, then adds it. A coupon or time given in the panel lets them in the
 * same way (granted()). The end of a paid month: access expired - for a
 * week the chats are still kept and nothing told (SecurityBotGrace); paid
 * again, what was held comes at once.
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
        $this->offerTo($connection->user_id, $connection->ownerChat(), $connection->locale(), $key, $replace);
    }

    /**
     * The offer to a person, with a profile or without one yet (the price
     * comes before the bot is added, 12-21).
     *
     * @throws BotApiError
     */
    public function offerTo(int $userId, int $chat, string $locale, string $key, array $replace = []): void
    {
        $until = $this->payments->subscription(self::BOT, $userId)?->paid_until;

        $this->out->text($chat, __('security_bot.pay.' . $key, [
            ...$this->payments->price(self::BOT, $locale),
            'until' => $until !== null ? BotPayments::when($until) : '',
            'grace' => SecurityBotGrace::DAYS,
            ...$replace,
        ], $locale), SecurityBotOut::keyboard($this->payments->buttons(self::BOT, $userId, $locale, $this->back())));
    }

    /** The offer to whoever the person is now (the panel's «Отправить счёт»). @throws BotApiError */
    public function offerPerson(int $userId): void
    {
        $latest = $this->latest($userId);
        $until = $this->payments->subscription(self::BOT, $userId)?->paid_until;

        $this->offerTo($userId, $latest?->ownerChat() ?? $userId, $this->localeOf($userId, $latest), match (true) {
            $until !== null && $until->isFuture() => 'status',
            $until !== null => 'ended',
            default => 'needed',
        });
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
        if (in_array(SecurityBotAccess::status($userId), [SecurityBotAccess::STATUS_DENIED, SecurityBotAccess::STATUS_BANNED], true)) {
            return false;
        }

        $connection = $this->latest($userId);

        return $connection === null
            || in_array($connection->access, [null, SecurityBotAccess::PENDING, SecurityBotAccess::EXPIRED, SecurityBotAccess::PAID], true);
    }

    public function free(int $userId): bool
    {
        $status = SecurityBotAccess::status($userId);

        if ($status !== null) {
            return $status === SecurityBotAccess::STATUS_ALLOWED;
        }

        if ($this->access->adminId() === $userId) {
            return true;
        }

        $accesses = TelegramSecurityBotConnection::query()->where('user_id', $userId)->pluck('access');

        if ($accesses->contains(static fn ($a) => in_array($a, [SecurityBotAccess::OPERATOR, SecurityBotAccess::ALLOWED, SecurityBotAccess::ADMIN], true))) {
            return true;
        }

        $username = TelegramSecurityBotUser::query()->where('user_id', $userId)->value('username');

        return SecurityBotAccess::operatorOf($userId, $username) !== null;
    }

    public function paid(int $userId, Carbon $until, TelegramBotOrder $order): void
    {
        $closed = $this->letIn($userId);

        Log::info('Security bot paid', ['user_id' => $userId, 'order' => $order->id, 'until' => $until->toIso8601String()]);

        $price = BotPayments::sum($order->amount);

        if (! $closed) {
            $this->welcomeAfter($userId, fn (string $locale) => __('security_bot.pay.paid', ['price' => $price, 'until' => $until->format('d.m.Y')], $locale));
        }

        $this->tellAdmin($closed ? 'admin_closed_paid' : 'admin_paid', $userId, [
            'price' => $price,
            'provider' => ucfirst((string) $order->provider),
            'until' => $until->format('d.m.Y'),
        ]);
    }

    public function granted(int $userId, Carbon $until, string $kind, int $minutes): void
    {
        if ($this->letIn($userId)) {
            return;
        }

        $this->welcomeAfter($userId, fn (string $locale) => __($kind === TelegramBotGrant::COUPON ? 'bot_payments.coupon.ok' : 'bot_payments.granted', [
            'time' => BotPayments::duration($minutes, $locale),
            'until' => BotPayments::when($until),
        ], $locale));

        if ($kind === TelegramBotGrant::COUPON) {
            $this->tellAdmin('admin_coupon', $userId, ['time' => BotPayments::duration($minutes, 'ru'), 'until' => BotPayments::when($until)]);
        }
    }

    public function ended(int $userId): void
    {
        /* Free by now (ours, the admin, let in by the admin): the old payment shuts nothing. */
        if ($this->free($userId)) {
            $this->payments->forget(self::BOT, $userId);

            return;
        }

        TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->whereIn('access', [SecurityBotAccess::PAID, SecurityBotAccess::PENDING])
            ->update(['access' => SecurityBotAccess::EXPIRED, 'access_at' => now()]);

        if (! $this->canPay($userId)) {
            return;
        }

        Log::info('Security bot subscription ended', ['user_id' => $userId]);

        $latest = $this->latest($userId);
        $this->quietly(fn () => $this->offerTo($userId, $latest?->ownerChat() ?? $userId, $this->localeOf($userId, $latest), 'ended'));
    }

    public function refunded(int $userId, ?Carbon $until, TelegramBotOrder $order): void
    {
        $latest = $this->latest($userId);
        $price = BotPayments::sum($order->amount);
        $chat = $latest?->ownerChat() ?? $userId;
        $locale = $this->localeOf($userId, $latest);

        if ($until !== null) {
            $this->quietly(fn () => $this->out->text($chat, __('security_bot.pay.refunded', ['price' => $price, 'until' => $until->format('d.m.Y')], $locale)));

            return;
        }

        TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->where('access', SecurityBotAccess::PAID)
            ->update(['access' => SecurityBotAccess::EXPIRED, 'access_at' => now()]);

        $this->quietly(fn () => $this->offerTo($userId, $chat, $locale, 'refunded_off', ['price' => $price]));
    }

    public function cardFailed(int $userId, string $card): void
    {
        $latest = $this->latest($userId);

        $this->quietly(fn () => $this->offerTo($userId, $latest?->ownerChat() ?? $userId, $this->localeOf($userId, $latest), 'card_failed', ['card' => '•••• ' . $card]));
    }

    public function remind(int $userId, Carbon $until): void
    {
        $latest = $this->latest($userId);

        if ($latest !== null && $latest->access !== SecurityBotAccess::PAID) {
            return;
        }

        $this->offerTo($userId, $latest?->ownerChat() ?? $userId, $this->localeOf($userId, $latest), 'ends_soon', ['until' => $until->format('d.m.Y')]);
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

    /**
     * Every profile of the person waiting or ended: paid now.
     *
     * @return bool shut out by the admin (denied, banned): nobody let in
     */
    private function letIn(int $userId): bool
    {
        $connections = TelegramSecurityBotConnection::query()->where('user_id', $userId)->get();
        $closed = in_array(SecurityBotAccess::status($userId), [SecurityBotAccess::STATUS_DENIED, SecurityBotAccess::STATUS_BANNED], true);

        foreach ($connections as $connection) {
            if (! $closed && in_array($connection->access, [null, SecurityBotAccess::PENDING, SecurityBotAccess::EXPIRED], true)) {
                $connection->forceFill(['access' => SecurityBotAccess::PAID, 'access_at' => now()])->save();
            }

            $closed = $closed || in_array($connection->access, [SecurityBotAccess::DENIED, SecurityBotAccess::BANNED], true);
        }

        return $closed;
    }

    /**
     * Let in: the words, then the greeting when the bot is in the profile
     * already, or how to add it when not yet; then what the week after an
     * ended month held (SecurityBotGrace).
     *
     * @param \Closure(string): string $headline the words in the person's language
     */
    private function welcomeAfter(int $userId, \Closure $headline): void
    {
        $latest = $this->latest($userId);
        $chat = $latest?->ownerChat() ?? $userId;
        $locale = $this->localeOf($userId, $latest);
        $words = $headline($locale);

        if ($latest !== null && $latest->is_enabled) {
            $this->quietly(fn () => $this->out->text($chat, $words . "\n\n" . __('security_bot.welcome', [], $locale)));
            $latest->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
        } else {
            $this->quietly(function () use ($chat, $words, $locale): void {
                $this->out->text($chat, $words);
                app(SecurityBotOnboarding::class)->howTo($chat, $locale);
            });
        }

        try {
            app(SecurityBotGrace::class)->release($userId);
        } catch (\Throwable $e) {
            Log::warning('Security bot: the held week not released', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /** @param array<string, string> $replace */
    private function tellAdmin(string $key, int $userId, array $replace): void
    {
        $admin = $this->access->adminId();

        if ($admin === null || $admin === $userId) {
            return;
        }

        $person = TelegramSecurityBotUser::query()->where('user_id', $userId)->first();
        $latest = $this->latest($userId);
        $username = $person?->username ?? $latest?->username;

        $this->quietly(fn () => $this->out->text($admin, __('security_bot.pay.' . $key, [
            ...$replace,
            'who' => SecurityBotOut::person($userId, $person?->name ?? $latest?->name),
            'username' => $username !== null ? '@' . SecurityBotOut::e($username) : '',
            'id' => $userId,
        ], 'ru')));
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

    private function localeOf(int $userId, ?TelegramSecurityBotConnection $latest): string
    {
        if ($latest !== null) {
            return $latest->locale();
        }

        $language = TelegramSecurityBotUser::query()->where('user_id', $userId)->value('language');

        return in_array($language, ['ru', 'uz'], true) ? $language : 'ru';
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
