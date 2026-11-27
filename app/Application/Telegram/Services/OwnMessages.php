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

    /** How long a media send of ours is waited for, seconds. */
    private const MEDIA_TTL = 600;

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

    /**
     * Before our process sends a voice, a GIF or a video to $peer. Counted,
     * not timed like mark(): the owner often answers by voice right after
     * our text, and that voice must still read as his. Each media message
     * of ours that comes back takes one off (takeMedia()).
     */
    public static function markMedia(int|string $peer): void
    {
        try {
            $key = self::mediaKey($peer);

            Cache::put($key, ((int) Cache::get($key, 0)) + 1, self::MEDIA_TTL);
        } catch (Throwable) {
            /* Worst case: one voice of ours lands on the panel as his. */
        }
    }

    /**
     * Whether a media message that just went to this person was ours -
     * one sent after markMedia(); it is taken off the count.
     */
    public static function takeMedia(int $userId, ?string $username = null): bool
    {
        try {
            foreach ([$userId > 0 ? $userId : null, $username !== null && trim($username, ' @') !== '' ? $username : null] as $peer) {
                if ($peer === null) {
                    continue;
                }

                $key = self::mediaKey($peer);
                $count = (int) Cache::get($key, 0);

                if ($count > 0) {
                    $count === 1 ? Cache::forget($key) : Cache::put($key, $count - 1, self::MEDIA_TTL);

                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A text only the system writes - the penalty, the driver report copy
     * - is never the owner's, mark or no mark (a send site without one
     * made the report copies "his" on 2026-11-23..27).
     */
    public static function systemText(?string $text): bool
    {
        $text = ltrim((string) $text);

        return $text !== '' && preg_match('/^(?:📨\s*Копия отчёта|🆘|⚠️?\s*(?:Повторное\s+)?[Нн]апоминание|Проверка Telegram водителя)/u', $text) === 1;
    }

    private static function mediaKey(int|string $peer): string
    {
        return 'media:' . self::key($peer);
    }

    private static function key(int|string $peer): string
    {
        if (is_int($peer) || preg_match('/^-?\d+$/', (string) $peer) === 1) {
            return 'own-messages:id:' . (int) $peer;
        }

        return 'own-messages:u:' . mb_strtolower(ltrim(trim((string) $peer), '@'));
    }
}
