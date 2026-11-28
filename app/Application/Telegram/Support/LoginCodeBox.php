<?php

declare(strict_types=1);

namespace App\Application\Telegram\Support;

use Illuminate\Support\Facades\Cache;

/**
 * "Код для входа" on the sessions page: someone logs into one of our
 * accounts from their own Telegram app, and Telegram sends the code into
 * the account itself (the "Telegram" service chat, 777000). The command
 * telegram:login-code reads it there; the page asks this box for it.
 *
 * Kept a few minutes only, in the cache - never in the database.
 */
final class LoginCodeBox
{
    public const PENDING = 'pending';
    public const FOUND = 'found';
    public const NONE = 'none';
    public const FAILED = 'failed';

    /** The service chat Telegram sends login codes from. */
    public const SERVICE_USER = 777000;

    /** A code older than this is not the one just asked for. */
    public const FRESH_MINUTES = 15;

    private const TTL_SECONDS = 600;

    /** The command never answered: it died. */
    private const PENDING_SECONDS = 150;

    public static function key(int $accountId): string
    {
        return 'telegram:login-code:' . $accountId;
    }

    public static function pending(int $accountId): void
    {
        self::put($accountId, ['state' => self::PENDING]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function put(int $accountId, array $data): void
    {
        Cache::put(self::key($accountId), [...$data, 'at' => now()->toIso8601String()], self::TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(int $accountId): ?array
    {
        $box = Cache::get(self::key($accountId));

        if (! is_array($box)) {
            return null;
        }

        if (($box['state'] ?? null) === self::PENDING && now()->subSeconds(self::PENDING_SECONDS)->gt($box['at'] ?? now())) {
            return ['state' => self::FAILED, 'error' => 'timeout', 'at' => $box['at'] ?? null];
        }

        return $box;
    }

    /**
     * The code out of Telegram's message: "Login code: 12345. Do not give
     * this code to anyone..." / "Код для входа в Telegram: 12345".
     */
    public static function codeIn(string $text): ?string
    {
        return preg_match('/(?<!\d)(\d{5,6})(?!\d)/', $text, $match) === 1 ? $match[1] : null;
    }
}
