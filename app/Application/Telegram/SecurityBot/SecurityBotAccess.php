<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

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
 */
final class SecurityBotAccess
{
    public const PENDING = 'pending';

    public const OPERATOR = 'operator';

    public const ALLOWED = 'allowed';

    public const DENIED = 'denied';

    public const ADMIN = 'admin';

    public function __construct(private readonly SenderBotSettings $sender) {}

    public static function granted(?string $access): bool
    {
        return in_array($access, [self::OPERATOR, self::ALLOWED, self::ADMIN], true);
    }

    /** The admin's Telegram id (a person, not a group); null: requests only in the panel. */
    public function adminId(): ?int
    {
        $id = $this->sender->adminId();

        return $id !== null && $id > 0 ? $id : null;
    }

    /**
     * The profile's access, settled when it has none yet, is waiting, or
     * came from OperationUser ($recheck: the operator may have been taken
     * out of it since). Let in or shut out by the admin stays as it is.
     */
    public function settle(TelegramSecurityBotConnection $connection, bool $recheck = false): string
    {
        $decided = [self::ALLOWED, self::DENIED, self::ADMIN];

        if (in_array($connection->access, $decided, true) || ($connection->access === self::OPERATOR && ! $recheck)) {
            return $connection->access;
        }

        $operator = $this->operator($connection);

        $access = match (true) {
            $this->adminId() !== null && $connection->user_id === $this->adminId() => self::ADMIN,
            $operator !== null => self::OPERATOR,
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
