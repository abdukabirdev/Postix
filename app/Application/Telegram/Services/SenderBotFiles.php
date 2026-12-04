<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSenderBotMessage;

/**
 * The files of the page "Переписка" (photos, videos, voices, documents):
 * taken from Telegram by the bot when first opened and kept on the disk a
 * month. A file of an earlier bot (the token changed) cannot be taken -
 * a file_id belongs to its bot.
 */
final class SenderBotFiles
{
    private const DIR = 'app/private/sender-bot-files';

    private const KEPT_DAYS = 30;

    /** Telegram gives a bot files up to 20 MB. */
    public const MAX_SIZE = 20 * 1024 * 1024;

    private const MIMES = [
        'photo' => 'image/jpeg',
        'video' => 'video/mp4',
        'animation' => 'video/mp4',
        'video_note' => 'video/mp4',
        'voice' => 'audio/ogg',
        'audio' => 'audio/mpeg',
        'sticker' => 'image/webp',
    ];

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3',
        'application/pdf' => 'pdf',
    ];

    public function __construct(private readonly SenderBotSettings $settings) {}

    /**
     * The file on the disk, its type and a name for saving.
     *
     * @return array{path: string, mime: string, name: string}
     *
     * @throws BotApiError when Telegram does not give it
     */
    public function get(TelegramSenderBotMessage $message): array
    {
        $fileId = (string) $message->file_id;
        $path = storage_path(self::DIR . '/' . sha1($fileId));

        if (! is_file($path)) {
            if ((int) ($message->media['size'] ?? 0) > self::MAX_SIZE) {
                throw new BotApiError('file is too big', 400);
            }

            $api = $this->settings->api()?->plain();

            if ($api === null) {
                throw new BotApiError('no bot', 0);
            }

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }

            $api->download($fileId, $path . '.part');
            rename($path . '.part', $path);
            $this->sweep();
        } else {
            /* Opened again: kept another month. */
            @touch($path);
        }

        $mime = $this->mime($message, $path);

        return ['path' => $path, 'mime' => $mime, 'name' => $this->name($message, $mime)];
    }

    private function mime(TelegramSenderBotMessage $message, string $path): string
    {
        $mime = $message->media['mime'] ?? null;

        if ($message->kind === 'sticker') {
            $mime = ! empty($message->media['video']) ? 'video/webm' : (! empty($message->media['animated']) ? 'application/x-tgsticker' : 'image/webp');
        }

        $mime ??= self::MIMES[$message->kind] ?? null;

        if ($mime === null && function_exists('mime_content_type')) {
            $mime = mime_content_type($path) ?: null;
        }

        return $mime ?? 'application/octet-stream';
    }

    private function name(TelegramSenderBotMessage $message, string $mime): string
    {
        $name = $message->media['name'] ?? null;

        if (is_string($name) && $name !== '') {
            return $name;
        }

        return $message->kind . '-' . $message->id . '.' . (self::EXTENSIONS[$mime] ?? 'bin');
    }

    /** Now and then: the files not opened for a month are dropped. */
    private function sweep(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }

        $before = time() - self::KEPT_DAYS * 86400;

        foreach (glob(storage_path(self::DIR . '/*')) ?: [] as $file) {
            if (is_file($file) && @filemtime($file) < $before) {
                @unlink($file);
            }
        }
    }
}
