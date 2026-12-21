<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUser;
use Illuminate\Support\Facades\Log;

/**
 * Who may use the profile bot (the owner, 12-14): everyone in
 * OperationUser (by Telegram id or @username), the admin (the one the
 * sender bot tells of requests), and whoever the admin lets in from the
 * panel or from the request the bot brings them. Of anyone else nothing is
 * kept but the profile itself.
 *
 * With the payment on (the owner, 12-15) the rest pay for 30 days
 * (SecurityBotPayments): paid - let in, the month over - expired. The admin
 * still lets anyone in for free; ours and the ones let in before pay
 * nothing.
 *
 * The panel sets a person's status by hand (the owner, 12-19), over all of
 * that: ban (the bot is silent to them), allowed (free), denied, waits for
 * the payment (works while paid - one of ours too). It holds for every
 * profile of the person, the ones added later too
 * (telegram_security_bot_users.status).
 */
final class SecurityBotAccess
{
    public const PENDING = 'pending';

    public const OPERATOR = 'operator';

    public const ALLOWED = 'allowed';

    public const DENIED = 'denied';

    public const ADMIN = 'admin';

    /** Let in by a paid subscription (BotPayments). */
    public const PAID = 'paid';

    /** The paid subscription ended: shut till paid again or let in by the admin. */
    public const EXPIRED = 'expired';

    /** Banned in the panel: the bot is silent to them, nothing of theirs kept. */
    public const BANNED = 'banned';

    /** The statuses the panel sets by hand (telegram_security_bot_users.status). */
    public const STATUS_BANNED = 'banned';

    public const STATUS_ALLOWED = 'allowed';

    public const STATUS_DENIED = 'denied';

    public const STATUS_PAY = 'pay';

    public const STATUSES = [self::STATUS_ALLOWED, self::STATUS_PAY, self::STATUS_DENIED, self::STATUS_BANNED];

    public function __construct(
        private readonly SenderBotSettings $sender,
        private readonly BotPayments $payments,
    ) {}

    public static function granted(?string $access): bool
    {
        return in_array($access, [self::OPERATOR, self::ALLOWED, self::ADMIN, self::PAID], true);
    }

    /** The admin's Telegram id (a person, not a group); null: requests only in the panel. */
    public function adminId(): ?int
    {
        $id = $this->sender->adminId();

        return $id !== null && $id > 0 ? $id : null;
    }

    /**
     * The profile's access, settled when it has none yet, is waiting, is
     * paid or ended (the subscription may have run out or been paid since),
     * or came from OperationUser ($recheck: the operator may have been taken
     * out of it since). Let in or shut out by the admin stays as it is.
     */
    public function settle(TelegramSecurityBotConnection $connection, bool $recheck = false): string
    {
        /* Set by hand in the panel: over everything the bot would decide. */
        $status = self::status($connection->user_id);

        if ($status !== null) {
            $access = $this->fromStatus($status, $connection->user_id);

            if ($access !== $connection->access) {
                $connection->forceFill(['access' => $access, 'access_at' => now()])->save();

                Log::info('Security bot access', ['profile' => $connection->id, 'user_id' => $connection->user_id, 'access' => $access, 'status' => $status]);
            }

            return $access;
        }

        $decided = [self::ALLOWED, self::DENIED, self::ADMIN, self::BANNED];

        if (in_array($connection->access, $decided, true) || ($connection->access === self::OPERATOR && ! $recheck)) {
            return $connection->access;
        }

        $operator = $this->operator($connection);

        $subscription = $operator === null ? $this->payments->subscription(BotPaymentSettings::SECURITY, $connection->user_id) : null;

        $access = match (true) {
            $this->adminId() !== null && $connection->user_id === $this->adminId() => self::ADMIN,
            $operator !== null => self::OPERATOR,
            $subscription?->active() === true => self::PAID,
            /* Paid once and over; with the payment switched off since, the admin decides again. */
            $subscription !== null && $this->payments->ready(BotPaymentSettings::SECURITY) => self::EXPIRED,
            default => self::PENDING,
        };

        if ($access !== $connection->access) {
            $connection->forceFill([
                'access' => $access,
                'access_at' => now(),
                'operation_user_id' => $operator?->id,
                'requested_at' => $access === self::PENDING ? ($connection->requested_at ?? now()) : $connection->requested_at,
            ])->save();

            Log::info('Security bot access', ['profile' => $connection->id, 'user_id' => $connection->user_id, 'access' => $access]);
        }

        return $access;
    }

    /** The admin's answer from the request's buttons in Telegram: allowed or denied, for the person. */
    public function decide(TelegramSecurityBotConnection $connection, bool $allow): void
    {
        $this->setStatus($connection->user_id, $allow ? self::STATUS_ALLOWED : self::STATUS_DENIED);
    }

    /** The status set by hand in the panel (or by the admin's buttons), null - none. */
    public static function status(?int $userId): ?string
    {
        if ($userId === null || $userId <= 0) {
            return null;
        }

        $status = TelegramSecurityBotUser::query()->where('user_id', $userId)->value('status');

        return in_array($status, self::STATUSES, true) ? $status : null;
    }

    public static function banned(?int $userId): bool
    {
        return self::status($userId) === self::STATUS_BANNED;
    }

    /**
     * The panel's choice for a person (the owner, 12-19): every profile of
     * theirs takes it at once. $by: the panel user, null - the admin's
     * button in Telegram.
     *
     * @return string the access the profiles have now
     */
    public function setStatus(int $userId, string $status, ?int $by = null): string
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown status ' . $status);
        }

        $person = TelegramSecurityBotUser::query()->firstOrNew(['user_id' => $userId]);

        if (! $person->exists) {
            $profile = TelegramSecurityBotConnection::query()->where('user_id', $userId)->latest('id')->first();
            $person->forceFill(['name' => $profile?->name, 'username' => $profile?->username]);
        }

        $was = $person->status;
        $person->forceFill(['status' => $status, 'status_by' => $by, 'status_at' => now()])->save();

        /* Let in by the admin: free for good, whatever was paid before (the owner, 12-15). */
        if ($status === self::STATUS_ALLOWED) {
            $this->payments->forget(BotPaymentSettings::SECURITY, $userId);
        }

        $access = $this->fromStatus($status, $userId);

        TelegramSecurityBotConnection::query()->where('user_id', $userId)->get()->each(static function (TelegramSecurityBotConnection $profile) use ($access, $status): void {
            $profile->forceFill([
                'access' => $access,
                'access_at' => now(),
                /* Put on the payment by hand: the admin is not asked about them again. */
                'request_notified_at' => $status === self::STATUS_PAY ? ($profile->request_notified_at ?? now()) : $profile->request_notified_at,
            ])->save();
        });

        Log::info('Security bot status set', ['user_id' => $userId, 'status' => $status, 'was' => $was, 'access' => $access, 'by' => $by]);

        return $access;
    }

    /**
     * What the panel shows as the person's status: the one set by hand, or
     * what the bot decided that means the same; null - the bot's own
     * (one of ours, the admin, waits for the admin's answer).
     */
    public static function shownStatus(?string $status, ?string $access): ?string
    {
        if (in_array($status, self::STATUSES, true)) {
            return $status;
        }

        return match ($access) {
            self::ALLOWED => self::STATUS_ALLOWED,
            self::DENIED => self::STATUS_DENIED,
            self::BANNED => self::STATUS_BANNED,
            self::PAID, self::EXPIRED => self::STATUS_PAY,
            default => null,
        };
    }

    /** The access a status gives: waits for the payment - paid now, paid once and over, or not yet. */
    private function fromStatus(string $status, int $userId): string
    {
        if ($status !== self::STATUS_PAY) {
            return match ($status) {
                self::STATUS_BANNED => self::BANNED,
                self::STATUS_ALLOWED => self::ALLOWED,
                default => self::DENIED,
            };
        }

        $subscription = $this->payments->subscription(BotPaymentSettings::SECURITY, $userId);

        return match (true) {
            $subscription?->active() === true => self::PAID,
            $subscription !== null => self::EXPIRED,
            default => self::PENDING,
        };
    }

    private function operator(TelegramSecurityBotConnection $connection): ?OperationUser
    {
        return self::operatorOf($connection->user_id, $connection->username);
    }

    /** One of ours (OperationUser) by the Telegram id or the @username - with a profile or not yet. */
    public static function operatorOf(int $userId, ?string $username): ?OperationUser
    {
        $username = ltrim(strtolower((string) $username), '@');

        return OperationUser::query()
            ->where('telegram_id', $userId)
            ->when($username !== '', fn ($query) => $query->orWhereRaw("LOWER(REPLACE(telegram_username, '@', '')) = ?", [$username]))
            ->first();
    }
}
