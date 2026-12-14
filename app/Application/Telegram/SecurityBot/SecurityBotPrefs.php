<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Models\Telegram\TelegramSecurityBotConnection;

/**
 * The owner's own settings, changed in the bot (/settings), kept on their
 * profile (connections.settings). Not changed by the owner: the panel's
 * defaults (deleted / own) or the ones below.
 *
 *   deleted     the other side's deleted messages
 *   own         the owner's own deleted messages too
 *   edits       edited messages, "было -> стало"
 *   warnings    a dangerous file (.apk), a code asked for, a suspicious link, a new name
 *   apk_delete  a .apk / .exe from the other side deleted from the chat at once
 *   no_reply    "no answer for an hour" reminders
 *   paused      nothing is told (still kept)
 *   muted       chats nothing is told about (warnings still are)
 *   language    ru / uz chosen by hand
 */
final class SecurityBotPrefs
{
    public const SWITCHES = ['deleted', 'own', 'edits', 'warnings', 'apk_delete', 'no_reply', 'paused'];

    private const DEFAULTS = [
        'deleted' => true,
        'own' => false,
        'edits' => true,
        'warnings' => true,
        'apk_delete' => false,
        'no_reply' => false,
        'paused' => false,
    ];

    public function __construct(private readonly SecurityBotSettings $settings) {}

    /** @return array<string, bool> */
    public function all(TelegramSecurityBotConnection $connection): array
    {
        $saved = (array) ($connection->settings ?? []);
        $panel = $this->settings->options();
        $all = [];

        foreach (self::DEFAULTS as $key => $default) {
            $fallback = array_key_exists($key, $panel) ? $panel[$key] : $default;
            $all[$key] = array_key_exists($key, $saved) ? (bool) $saved[$key] : $fallback;
        }

        return $all;
    }

    public function on(TelegramSecurityBotConnection $connection, string $key): bool
    {
        return $this->all($connection)[$key] ?? false;
    }

    /** @return bool the new state */
    public function toggle(TelegramSecurityBotConnection $connection, string $key): bool
    {
        $now = ! $this->on($connection, $key);
        $this->put($connection, $key, $now);

        return $now;
    }

    public function put(TelegramSecurityBotConnection $connection, string $key, mixed $value): void
    {
        $saved = (array) ($connection->settings ?? []);
        $saved[$key] = $value;

        $connection->forceFill(['settings' => $saved])->save();
    }

    /** @return list<int> */
    public function muted(TelegramSecurityBotConnection $connection): array
    {
        return array_values(array_map('intval', (array) (($connection->settings ?? [])['muted'] ?? [])));
    }

    public function isMuted(TelegramSecurityBotConnection $connection, ?int $chatId): bool
    {
        return $chatId !== null && in_array($chatId, $this->muted($connection), true);
    }

    public function mute(TelegramSecurityBotConnection $connection, int $chatId, bool $muted): void
    {
        $list = array_values(array_diff($this->muted($connection), [$chatId]));

        if ($muted) {
            $list[] = $chatId;
        }

        $this->put($connection, 'muted', $list);
    }
}
