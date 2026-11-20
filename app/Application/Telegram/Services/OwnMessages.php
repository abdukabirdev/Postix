<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells our own messages in a private chat from the owner's.
 *
 * Telegram hands the account every message it sends - those of this
 * process too, not only what the owner types on his phone - and nothing
 * in the message says which one it was. So every place that writes to a
 * person marks the chat a moment before it sends (mark()); an outgoing
 * message to a chat without a fresh mark was typed by hand (OwnerTakeover).
 */
final class OwnMessages
{
    /** How long a mark lasts, seconds: an upload of a voice may take a while. */
    private const TTL = 180;

    /**
     * Before sending to $peer - a Telegram id or a username, with or
     * without "@".
     */
    public static function mark(int|string $peer): void
    {
        try {
            Cache::put(self::key($peer), now()->getTimestamp(), self::TTL);
        } catch (Throwable) {
            /*
             * Without the mark the worst case is one chat left alone for
             * a while (OwnerTakeover); the message itself must go.
             */
        }
    }

    /**
     * Whether something of ours went to this person a moment ago, by id or
     * by username.
     */
    public static function recent(int $userId, ?string $username = null): bool
    {
        try {
            if ($userId > 0 && Cache::has(self::key($userId))) {
                return true;
            }

            return $username !== null && trim($username, " @") !== '' && Cache::has(self::key($username));
        } catch (Throwable) {
            return true;
        }
    }

    private static function key(int|string $peer): string
    {
        if (is_int($peer) || preg_match('/^-?\d+$/', (string) $peer) === 1) {
            return 'own-messages:id:' . (int) $peer;
        }

        return 'own-messages:u:' . mb_strtolower(ltrim(trim((string) $peer), '@'));
    }
}
