<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\File;

/**
 * The files of the profiles' chats kept on our disk (the owner, 12-14):
 * every photo, voice, video, file up to 20 MB (what Telegram lets a bot
 * download), for 30 days - so a deleted one can still be shown and the
 * chat's file still has its pictures. Fetched by the scheduler, a minute
 * at most after the message came.
 *
 * Only the files go after 30 days: the messages' words are never taken
 * away, by the bot or by the owner (12-14: no /delete).
 */
final class SecurityBotMedia
{
    /** Telegram gives a bot files up to 20 MB. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    public const KEEP_DAYS = 30;

    /** Telegram unreachable: tried again with the notices' growing gaps (the owner, 12-16). */
    private const TRIES = SecurityBotNotifier::TRIES;

    public function __construct(private readonly SecurityBotSettings $settings) {}

    public static function root(): string
    {
        return storage_path('app/security-bot');
    }

    /** The file of a message on our disk, if it is there. */
    public static function path(TelegramSecurityBotUpdate $row): ?string
    {
        if ($row->media_path === null) {
            return null;
        }

        $path = self::root() . '/' . $row->media_path;

        return is_file($path) ? $path : null;
    }

    /**
     * The files not fetched yet, oldest first, within $seconds.
     *
     * @return int how many were saved
     */
    public function fetch(int $limit = 40, int $seconds = 40): int
    {
        $api = $this->settings->api();

        if ($api === null) {
            return 0;
        }

        $until = microtime(true) + $seconds;
        $saved = 0;

        $rows = TelegramSecurityBotUpdate::query()
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->whereNotNull('file_uid')
            ->whereNull('media_path')
            ->whereNull('media_error')
            ->where('media_tries', '<', self::TRIES)
            /* Never tried, or its gap after the last try is over. */
            ->where(fn ($q) => $q->where('media_tries', 0)->orWhere(fn ($late) => SecurityBotNotifier::due($late, 'media')))
            ->where('created_at', '>=', now()->subDays(self::KEEP_DAYS))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            if (microtime(true) > $until) {
                break;
            }

            $file = SecurityBotService::file($row->body());

            if ($file['id'] === null) {
                $row->forceFill(['media_error' => 'no file'])->save();

                continue;
            }

            if ($file['size'] !== null && $file['size'] > self::MAX_BYTES) {
                $row->forceFill(['media_error' => 'too big'])->save();

                continue;
            }

            /* A program (.apk, .exe): warned of, not kept on our disk. */
            if (SecurityBotGuard::dangerous($row->body()) !== null) {
                $row->forceFill(['media_error' => 'program'])->save();

                continue;
            }

            /* The same file came before (a forward, an edit): it is on the disk already. */
            $same = TelegramSecurityBotUpdate::query()
                ->where('file_uid', $row->file_uid)
                ->whereNotNull('media_path')
                ->where('connection_id', $row->connection_id)
                ->first();

            if ($same !== null && self::path($same) !== null) {
                $row->forceFill(['media_path' => $same->media_path, 'media_size' => $same->media_size, 'media_saved_at' => now()])->save();
                $saved++;

                continue;
            }

            $relative = self::folder($row) . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $row->file_uid) . self::extension($row, $file);
            $target = self::root() . '/' . $relative;
            File::ensureDirectoryExists(dirname($target));

            try {
                $api->download($file['id'], $target, 60);
            } catch (BotApiError $e) {
                $row->forceFill([
                    'media_tries' => $row->media_tries + 1,
                    'media_tried_at' => now(),
                    'media_error' => $e->transient && $row->media_tries + 1 < self::TRIES ? null : mb_substr($e->reason(), 0, 255),
                ])->save();

                continue;
            }

            $row->forceFill(['media_path' => $relative, 'media_size' => @filesize($target) ?: null, 'media_saved_at' => now(), 'media_error' => null])->save();
            $saved++;
        }

        return $saved;
    }

    /**
     * What is kept no longer: the files (photos, videos, voices,
     * documents) older than 30 days. The messages' words stay, the bot
     * taken off the profile or not (12-14: "смски не трогай").
     *
     * @return array{files: int}
     */
    public function cleanup(): array
    {
        $files = 0;

        TelegramSecurityBotUpdate::query()
            ->whereNotNull('media_path')
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'media_path'])
            ->each(function (TelegramSecurityBotUpdate $row) use (&$files): void {
                $this->forgetFile($row->media_path);
                TelegramSecurityBotUpdate::query()->whereKey($row->id)->update(['media_path' => null, 'media_error' => 'expired']);
                $files++;
            });

        return ['files' => $files];
    }

    /** @return array{files: int, bytes: int, waiting: int, errors: array<string, int>} */
    public static function stats(): array
    {
        return [
            'files' => TelegramSecurityBotUpdate::query()->whereNotNull('media_path')->count(),
            'bytes' => (int) TelegramSecurityBotUpdate::query()->whereNotNull('media_path')->sum('media_size'),
            'waiting' => TelegramSecurityBotUpdate::query()->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])->whereNotNull('file_uid')->whereNull('media_path')->whereNull('media_error')->count(),
            'errors' => TelegramSecurityBotUpdate::query()
                ->whereNotNull('media_error')
                ->selectRaw('media_error, COUNT(*) as cnt')
                ->groupBy('media_error')
                ->pluck('cnt', 'media_error')
                ->map(fn ($n) => (int) $n)
                ->all(),
        ];
    }

    /** A file no other message points at any more goes from the disk. */
    private function forgetFile(?string $relative): void
    {
        if ($relative === null) {
            return;
        }

        $others = TelegramSecurityBotUpdate::query()
            ->where('media_path', $relative)
            ->where('created_at', '>=', now()->subDays(self::KEEP_DAYS))
            ->exists();

        if (! $others) {
            @unlink(self::root() . '/' . $relative);
        }
    }

    /** One folder a profile, one a month under it. */
    private static function folder(TelegramSecurityBotUpdate $row): string
    {
        $profile = TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->value('id') ?? 0;

        return $profile . '/' . ($row->created_at ?? now())->format('Y-m');
    }

    private static function extension(TelegramSecurityBotUpdate $row, array $file): string
    {
        $fromName = $file['name'] !== null ? strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) : '';

        if ($fromName !== '' && preg_match('/^[a-z0-9]{1,8}$/', $fromName) === 1) {
            return '.' . $fromName;
        }

        return match ($row->kind) {
            'photo' => '.jpg',
            'video', 'video_note', 'animation' => '.mp4',
            'voice' => '.ogg',
            'audio' => '.mp3',
            'sticker' => '.webp',
            default => '.bin',
        };
    }
}
