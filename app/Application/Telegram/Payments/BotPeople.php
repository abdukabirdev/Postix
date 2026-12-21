<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotCommands;
use App\Application\Telegram\SecurityBot\SecurityBotPayments;
use App\Application\Telegram\Services\SenderBotDialog;
use App\Application\Telegram\Services\SenderBotHistory;
use App\Application\Telegram\Services\SenderBotPayments;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUser;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotUser;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The people of a bot as the panel's «Подписчики» shows them (the owner,
 * 12-21: "переписать логику user management - легко контролировать
 * пользователей и их подписку"), the same for both bots:
 *
 *   status - what the admin decided: allowed (free), pay (on the payment),
 *            denied, banned; the bot's own decision when nobody set one;
 *   state  - where they stand now: new (has not seen the price yet),
 *            waiting (on the payment, never paid), active (paid till ...),
 *            ended (paid once, over), free, denied, banned.
 *
 * Every change is told to the person (setStatus, time given, the offer).
 */
final class BotPeople
{
    public const STATUSES = [self::ALLOWED, self::PAY, self::DENIED, self::BANNED];

    public const ALLOWED = 'allowed';

    public const PAY = 'pay';

    public const DENIED = 'denied';

    public const BANNED = 'banned';

    public const STATES = ['new', 'waiting', 'active', 'ended', 'free', 'denied', 'banned'];

    /** Audiences of a mailing (BotBroadcasts). */
    public const AUDIENCES = ['all', 'paying', 'waiting', 'free', 'chosen'];

    public function __construct(
        private readonly BotPayments $payments,
        private readonly SenderBotSettings $senderSettings,
    ) {}

    /**
     * Everyone of the bot, newest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function list(string $bot, ?array $only = null): Collection
    {
        $subscriptions = TelegramBotSubscription::query()
            ->where('bot', $bot)
            ->when($only !== null, static fn ($q) => $q->whereIn('telegram_user_id', $only))
            ->get()
            ->keyBy('telegram_user_id');

        $rows = $bot === BotPaymentSettings::SENDER
            ? $this->senderRows($subscriptions, $only)
            : $this->securityRows($subscriptions, $only);

        return $rows->sortByDesc('since')->values();
    }

    /** One person as the list shows them, null - not a person of this bot. @return array<string, mixed>|null */
    public function one(string $bot, int $userId): ?array
    {
        return $this->list($bot, [$userId])->first();
    }

    /** How many in each state. @return array<string, int> */
    public function counts(Collection $rows): array
    {
        $counts = array_fill_keys(self::STATES, 0);

        foreach ($rows as $row) {
            $counts[$row['state']]++;
        }

        return ['all' => $rows->count(), ...$counts];
    }

    /**
     * The people a mailing goes to: never the banned ones.
     *
     * @param list<int> $chosen
     *
     * @return list<int>
     */
    public function audience(string $bot, string $audience, array $chosen = []): array
    {
        $rows = $this->list($bot, $audience === 'chosen' ? array_values(array_map('intval', $chosen)) : null)
            ->reject(static fn (array $row) => $row['state'] === 'banned');

        return $rows->filter(static fn (array $row): bool => match ($audience) {
            'paying' => $row['state'] === 'active',
            'waiting' => in_array($row['state'], ['new', 'waiting', 'ended'], true),
            'free' => $row['state'] === 'free',
            default => true,
        })->pluck('id')->map(static fn ($id) => (int) $id)->values()->all();
    }

    /**
     * The admin's choice for a person, told to them when it changed.
     *
     * @return string|null why they were not told
     *
     * @throws DomainException pay_off (the payment is off: nothing to pay with) | unknown
     */
    public function setStatus(string $bot, int $userId, string $status, ?int $by): ?string
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new DomainException('unknown');
        }

        if ($status === self::PAY && ! $this->payments->ready($bot)) {
            throw new DomainException('pay_off');
        }

        if ($bot === BotPaymentSettings::SECURITY) {
            return app(SecurityBotCommands::class)->changeStatus($userId, $status, $by);
        }

        $user = TelegramSenderBotUser::query()->where('telegram_user_id', $userId)->first() ?? throw new DomainException('unknown');

        return $this->senderStatus($user, $status, $by);
    }

    /**
     * Time given by hand ("10 минут или 7 дней"): added to what is paid,
     * the person told. Only for the ones on the payment.
     *
     * @throws DomainException free (free anyway: put on the payment first) | closed (denied, banned) | unknown
     */
    public function give(string $bot, int $userId, int $minutes, ?int $by, ?string $note = null): Carbon
    {
        $target = $this->payments->target($bot);

        if ($this->one($bot, $userId) === null) {
            throw new DomainException('unknown');
        }

        if (! $target->canPay($userId)) {
            throw new DomainException('closed');
        }

        if ($target->free($userId)) {
            throw new DomainException('free');
        }

        return $this->payments->grant($bot, $userId, $minutes, TelegramBotGrant::MANUAL, null, $by, $note);
    }

    /**
     * The offer sent now (the panel's «Отправить счёт»): the price and the
     * buttons, or till when it is paid.
     *
     * @throws DomainException pay_off | free | closed | unknown
     * @throws BotApiError
     */
    public function offer(string $bot, int $userId): void
    {
        if (! $this->payments->ready($bot)) {
            throw new DomainException('pay_off');
        }

        $target = $this->payments->target($bot);

        if (! $target->canPay($userId)) {
            throw new DomainException('closed');
        }

        if ($target->free($userId)) {
            throw new DomainException('free');
        }

        if ($bot === BotPaymentSettings::SECURITY) {
            app(SecurityBotPayments::class)->offerPerson($userId);

            return;
        }

        $user = TelegramSenderBotUser::query()->where('telegram_user_id', $userId)->first() ?? throw new DomainException('unknown');
        app(SenderBotPayments::class)->offerPerson($user);
    }

    /* ---------------- the sender bot ---------------- */

    /**
     * allowed - let in free (on_payment off, what was paid forgotten);
     * pay - on the payment by hand (on_payment): paid now - stays in, paid
     * once - ended, never - waits, the price sent; denied, banned - as the
     * admin's buttons.
     */
    private function senderStatus(TelegramSenderBotUser $user, string $status, ?int $by): ?string
    {
        if ($this->senderShown($user, $this->payments->subscription(BotPaymentSettings::SENDER, $user->telegram_user_id)) === $status) {
            /* The same, but not marked yet as on the payment: marked, nothing to tell. */
            if ($status === self::PAY && ! $user->on_payment) {
                $user->forceFill(['on_payment' => true])->save();
            }

            return null;
        }

        $dialog = app(SenderBotDialog::class);

        if ($status !== self::PAY) {
            if ($status === self::ALLOWED) {
                $user->forceFill(['on_payment' => false])->save();
            }

            return $dialog->decide($user, match ($status) {
                self::ALLOWED => 'approve',
                self::DENIED => 'reject',
                default => 'block',
            }, $by);
        }

        $subscription = $this->payments->subscription(BotPaymentSettings::SENDER, $user->telegram_user_id);

        $user->forceFill([
            'on_payment' => true,
            'status' => match (true) {
                $subscription?->active() === true => TelegramSenderBotUser::STATUS_APPROVED,
                $subscription !== null => TelegramSenderBotUser::STATUS_EXPIRED,
                default => TelegramSenderBotUser::STATUS_PENDING,
            },
            'decided_at' => now(),
            'decided_by' => $by,
            'requested_at' => $user->requested_at ?? now(),
            'step' => null,
            'draft' => null,
        ])->save();

        SenderBotHistory::add('on_payment', TelegramSenderBotEvent::ACTOR_ADMIN, $user);

        try {
            app(SenderBotPayments::class)->offerPerson($user);
        } catch (BotApiError $e) {
            return $e->reason();
        }

        return null;
    }

    private function senderShown(TelegramSenderBotUser $user, ?TelegramBotSubscription $subscription): string
    {
        return match (true) {
            $user->status === TelegramSenderBotUser::STATUS_BLOCKED => self::BANNED,
            $user->status === TelegramSenderBotUser::STATUS_REJECTED => self::DENIED,
            $user->on_payment => self::PAY,
            $this->senderSettings->isAdmin($user->telegram_user_id) || $user->operation_user_id !== null => self::ALLOWED,
            $user->status === TelegramSenderBotUser::STATUS_APPROVED && $subscription === null => self::ALLOWED,
            default => self::PAY,
        };
    }

    /** @param Collection<int, TelegramBotSubscription> $subscriptions @return Collection<int, array<string, mixed>> */
    private function senderRows(Collection $subscriptions, ?array $only): Collection
    {
        return TelegramSenderBotUser::query()
            ->when($only !== null, static fn ($q) => $q->whereIn('telegram_user_id', $only))
            ->get()
            ->map(function (TelegramSenderBotUser $user) use ($subscriptions): array {
                $subscription = $subscriptions->get($user->telegram_user_id);
                $status = $this->senderShown($user, $subscription);

                return $this->row(
                    id: $user->telegram_user_id,
                    name: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: null,
                    username: $user->username,
                    language: $user->language,
                    status: $status,
                    fresh: $user->status === TelegramSenderBotUser::STATUS_NEW,
                    subscription: $subscription,
                    ours: $user->operation_user_id !== null,
                    since: $user->created_at,
                    seen: $user->last_seen_at,
                    extra: ['ref' => $user->id, 'bot_status' => $user->status],
                );
            });
    }

    /* ---------------- the profile bot ---------------- */

    /** @param Collection<int, TelegramBotSubscription> $subscriptions @return Collection<int, array<string, mixed>> */
    private function securityRows(Collection $subscriptions, ?array $only): Collection
    {
        $people = TelegramSecurityBotUser::query()
            ->when($only !== null, static fn ($q) => $q->whereIn('user_id', $only))
            ->get()
            ->keyBy('user_id');

        $profiles = TelegramSecurityBotConnection::query()
            ->when($only !== null, static fn ($q) => $q->whereIn('user_id', $only))
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id');

        $ids = $people->keys()->merge($profiles->keys())->unique()->values();
        $admin = app(SecurityBotAccess::class)->adminId();
        $ours = $this->ours($ids->all(), $people->pluck('username')->merge($profiles->flatten()->pluck('username'))->filter()->all());

        return $ids->map(function ($id) use ($people, $profiles, $subscriptions, $admin, $ours): array {
            $id = (int) $id;
            $person = $people->get($id);
            /** @var Collection<int, TelegramSecurityBotConnection> $own */
            $own = $profiles->get($id, collect());
            $latest = $own->sortByDesc('is_enabled')->first();
            $username = $person?->username ?? $latest?->username;
            $isOurs = $own->contains(static fn ($p) => $p->access === SecurityBotAccess::OPERATOR)
                || in_array($id, $ours['ids'], true)
                || ($username !== null && in_array(strtolower(ltrim($username, '@')), $ours['usernames'], true));

            $set = in_array($person?->status, SecurityBotAccess::STATUSES, true) ? $person->status : null;
            $status = $set ?? match (true) {
                $own->contains(static fn ($p) => $p->access === SecurityBotAccess::BANNED) => self::BANNED,
                $own->contains(static fn ($p) => $p->access === SecurityBotAccess::DENIED) => self::DENIED,
                $isOurs || $id === $admin || $own->contains(static fn ($p) => in_array($p->access, [SecurityBotAccess::ALLOWED, SecurityBotAccess::ADMIN], true)) => self::ALLOWED,
                default => self::PAY,
            };

            return $this->row(
                id: $id,
                name: $person?->name ?? $latest?->name,
                username: $username,
                language: $person?->language ?? $latest?->language,
                status: $status,
                fresh: ($person?->agreed_at === null) && $own->isEmpty(),
                subscription: $subscriptions->get($id),
                ours: $isOurs,
                since: $person?->created_at ?? $own->min('created_at'),
                seen: $own->max('last_update_at') ?? $person?->updated_at,
                extra: [
                    'profiles' => $own->count(),
                    'profiles_on' => $own->where('is_enabled', true)->count(),
                    'agreed' => $person?->agreed_at !== null,
                ],
            );
        });
    }

    /**
     * Ours among them (OperationUser by the Telegram id or the username).
     *
     * @return array{ids: list<int>, usernames: list<string>}
     */
    private function ours(array $ids, array $usernames): array
    {
        $usernames = array_values(array_unique(array_map(static fn ($u) => strtolower(ltrim((string) $u, '@')), $usernames)));

        $found = OperationUser::query()
            ->where(static fn ($q) => $q->whereIn('telegram_id', $ids === [] ? [0] : $ids)
                ->when($usernames !== [], static fn ($w) => $w->orWhereIn(DB::raw("LOWER(REPLACE(telegram_username, '@', ''))"), $usernames)))
            ->get(['telegram_id', 'telegram_username']);

        return [
            'ids' => $found->pluck('telegram_id')->filter()->map(static fn ($id) => (int) $id)->values()->all(),
            'usernames' => $found->pluck('telegram_username')->filter()->map(static fn ($u) => strtolower(ltrim((string) $u, '@')))->values()->all(),
        ];
    }

    /* ---------------- one row ---------------- */

    /** @return array<string, mixed> */
    private function row(
        int $id,
        ?string $name,
        ?string $username,
        ?string $language,
        string $status,
        bool $fresh,
        ?TelegramBotSubscription $subscription,
        bool $ours,
        mixed $since,
        mixed $seen,
        array $extra = [],
    ): array {
        $until = $subscription?->paid_until;

        $state = match (true) {
            $status === self::BANNED => 'banned',
            $status === self::DENIED => 'denied',
            $status === self::ALLOWED => 'free',
            $until !== null && $until->isFuture() => 'active',
            $until !== null => 'ended',
            $fresh => 'new',
            default => 'waiting',
        };

        return [
            'id' => $id,
            'name' => $name,
            'username' => $username,
            'language' => $language,
            'status' => $status,
            'state' => $state,
            'paid_until' => $until?->toIso8601String(),
            'left_minutes' => $until !== null && $until->isFuture() ? (int) now()->diffInMinutes($until) : null,
            'ours' => $ours,
            'since' => $since !== null ? Carbon::parse($since)->toIso8601String() : null,
            'seen' => $seen !== null ? Carbon::parse($seen)->toIso8601String() : null,
            ...$extra,
        ];
    }
}
