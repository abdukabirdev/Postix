<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramSecurityBotConnection;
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
        $decided = [self::ALLOWED, self::DENIED, self::ADMIN];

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

    /** The admin's answer, from the panel or from the request's buttons. */
    public function decide(TelegramSecurityBotConnection $connection, bool $allow): void
    {
        $connection->forceFill(['access' => $allow ? self::ALLOWED : self::DENIED, 'access_at' => now()])->save();

        /* Let in by the admin: free for good, whatever was paid before (the owner, 12-15). */
        if ($allow) {
            $this->payments->forget(BotPaymentSettings::SECURITY, $connection->user_id);
        }

        Log::info('Security bot access decided', ['profile' => $connection->id, 'user_id' => $connection->user_id, 'allowed' => $allow]);
    }

    private function operator(TelegramSecurityBotConnection $connection): ?OperationUser
    {
        $username = ltrim(strtolower((string) $connection->username), '@');

        return OperationUser::query()
            ->where('telegram_id', $connection->user_id)
            ->when($username !== '', fn ($query) => $query->orWhereRaw("LOWER(REPLACE(telegram_username, '@', '')) = ?", [$username]))
            ->first();
    }
}
