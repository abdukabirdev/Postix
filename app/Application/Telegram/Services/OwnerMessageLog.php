<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramOwnerMessage;
use danog\MadelineProto\EventHandler\Media\AbstractSticker;
use danog\MadelineProto\EventHandler\Media\Gif;
use danog\MadelineProto\EventHandler\Media\Photo;
use danog\MadelineProto\EventHandler\Media\RoundVideo;
use danog\MadelineProto\EventHandler\Media\Video;
use danog\MadelineProto\EventHandler\Media\Voice;
use danog\MadelineProto\EventHandler\Message as TelegramMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps what Shohruh sends to a person by hand (OwnerTakeover told it from
 * ours): the text as it is, a voice or round video as a file the panel
 * plays, so someone can write down what he said (Driver Check > ИИ >
 * Голосовые Шохруха). The weekly look at how he talks reads them.
 *
 * Never throws: losing one of his messages must not touch the process.
 */
final class OwnerMessageLog
{
    /** Under storage/app. */
    public const DIRECTORY = 'telegram/owner-voices';

    /**
     * His message as Telegram handed it to the account.
     */
    public function fromTelegram(TelegramMessage $message, OperationUser $person, ?string $listenerKey): ?TelegramOwnerMessage
    {
        try {
            $media = $message->media;

            $kind = match (true) {
                $media === null => TelegramOwnerMessage::KIND_TEXT,
                $media instanceof Voice => TelegramOwnerMessage::KIND_VOICE,
                $media instanceof RoundVideo => TelegramOwnerMessage::KIND_VIDEO_NOTE,
                $media instanceof Gif => 'gif',
                $media instanceof AbstractSticker => 'sticker',
                $media instanceof Photo => 'photo',
                $media instanceof Video => 'video',
                default => 'file',
            };

            $row = $this->record(
                person: $person,
                listenerKey: $listenerKey,
                chatId: (int) $message->chatId,
                messageId: (int) $message->id,
                replyTo: $message->replyToMsgId,
                kind: $kind,
                text: $message->message,
                seconds: in_array($kind, TelegramOwnerMessage::SPOKEN, true) ? (int) round((float) $media->duration) : null,
                date: (int) $message->date,
            );

            if ($row !== null && $row->spoken() && $row->file === null) {
                $this->download($row, $media);
            }

            return $row;
        } catch (Throwable $e) {
            Log::warning('Owner message not kept', [
                'chat_id' => $message->chatId ?? null,
                'message_id' => $message->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * One message of his; the same Telegram message is kept once.
     */
    public function record(
        OperationUser $person,
        ?string $listenerKey,
        int $chatId,
        int $messageId,
        ?int $replyTo,
        string $kind,
        ?string $text,
        ?int $seconds,
        int $date = 0,
    ): ?TelegramOwnerMessage {
        try {
            $text = trim((string) $text);

            return TelegramOwnerMessage::query()->firstOrCreate(
                ['chat_id' => $chatId, 'message_id' => $messageId],
                [
                    'operation_user_id' => $person->id,
                    'listener_key' => $listenerKey,
                    'reply_to_message_id' => $replyTo ?: null,
                    'kind' => $kind,
                    'source' => TelegramOwnerMessage::SOURCE_AUTO,
                    'text' => $text === '' ? null : $text,
                    'seconds' => $seconds,
                    'sent_at' => $date > 0 ? Carbon::createFromTimestamp($date)->timezone(config('app.timezone')) : now(),
                ],
            );
        } catch (Throwable $e) {
            Log::warning('Owner message not kept', ['chat_id' => $chatId, 'message_id' => $messageId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public static function path(string $file): string
    {
        return storage_path('app' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file));
    }

    /**
     * The voice or round video into storage/app/telegram/owner-voices. Only
     * this fiber waits for it; a failure leaves the row without a file (the
     * panel says so, the words can still be written from the phone).
     */
    private function download(TelegramOwnerMessage $row, Voice|RoundVideo $media): void
    {
        try {
            $file = self::DIRECTORY . '/' . $row->id . ($media instanceof Voice ? '.ogg' : '.mp4');
            $path = self::path($file);
            $directory = dirname($path);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                throw new \RuntimeException("Cannot create {$directory}");
            }

            $media->downloadToFile($path . '.part');
            rename($path . '.part', $path);

            $row->forceFill(['file' => $file])->save();
        } catch (Throwable $e) {
            Log::warning('Owner voice not downloaded', ['id' => $row->id, 'error' => $e->getMessage()]);
        }
    }
}
