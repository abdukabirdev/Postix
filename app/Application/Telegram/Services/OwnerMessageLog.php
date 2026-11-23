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
 * Voices and videos go both ways (2026-11-23, "при отправке или получении
 * гс или видео"): his to a person and a person's to him, each kept with
 * its file for the words to be written down; the developer reads them
 * with the rest (/api/telegram/report/voices). Only the people we know
 * (operation_users), in the chat of the account that writes to them.
 *
 * Never throws: losing one of his messages must not touch the process.
 */
final class OwnerMessageLog
{
    /** Under storage/app. */
    public const DIRECTORY = 'telegram/owner-voices';

    /** A bigger video is kept without its file: the person's chat is linked instead. */
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;

    /**
     * What is kept from both sides: a voice, a round video, a video.
     */
    public static function watched(mixed $media): bool
    {
        return $media instanceof Voice || $media instanceof RoundVideo || $media instanceof Video;
    }

    /**
     * A voice, round video or video that went from the account to a person.
     * One of ours (the auto replies' voices and GIFs, OwnMessages::markMedia())
     * is passed by; his stands the automatic talk back and is kept.
     *
     * Returns false when the message is not for this path (text, a GIF or
     * a photo of his): the caller reads it as before.
     */
    public function outgoingMedia(TelegramMessage $message, ?string $listenerKey): bool
    {
        try {
            $media = $message->media;

            if (! self::watched($media) && ! $media instanceof Gif) {
                return false;
            }

            $chatId = (int) ($message->chatId ?? 0);
            $person = $this->person($chatId, $listenerKey);

            if (OwnMessages::takeMedia($chatId, $person?->telegramUsername())) {
                return true;
            }

            if (! self::watched($media)) {
                return false;
            }

            if ($person === null) {
                return true;
            }

            app(OwnerTakeover::class)->outgoing($chatId, $listenerKey, (int) ($message->date ?? 0), byHand: true);

            $this->fromTelegram($message, $person, $listenerKey);
        } catch (Throwable $e) {
            Log::warning('Owner voice not read', ['chat_id' => $message->chatId ?? null, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /**
     * A voice, round video or video a person sent to the account.
     */
    public function incomingMedia(TelegramMessage $message, ?string $listenerKey): void
    {
        try {
            if (! self::watched($message->media)) {
                return;
            }

            $person = $this->person((int) ($message->chatId ?? 0), $listenerKey);

            if ($person !== null) {
                $this->fromTelegram($message, $person, $listenerKey, TelegramOwnerMessage::DIRECTION_IN);
            }
        } catch (Throwable $e) {
            Log::warning('Incoming voice not read', ['chat_id' => $message->chatId ?? null, 'error' => $e->getMessage()]);
        }
    }

    /**
     * His message as Telegram handed it to the account.
     */
    public function fromTelegram(
        TelegramMessage $message,
        OperationUser $person,
        ?string $listenerKey,
        string $direction = TelegramOwnerMessage::DIRECTION_OUT,
    ): ?TelegramOwnerMessage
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
                $media instanceof Video => TelegramOwnerMessage::KIND_VIDEO,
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
                direction: $direction,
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
        string $direction = TelegramOwnerMessage::DIRECTION_OUT,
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
                    'direction' => $direction,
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
     * The file of a message read from a chat's history (OwnerMessageBackfill):
     * the raw MTProto media, downloaded with the account's API. Whether the
     * row has its file now.
     *
     * @param array<string, mixed> $media
     */
    public function downloadRaw(object $telegram, TelegramOwnerMessage $row, array $media): bool
    {
        if ($row->file !== null) {
            return true;
        }

        try {
            $bytes = (int) ($media['document']['size'] ?? 0);

            if ($bytes > self::MAX_FILE_BYTES) {
                Log::info('Voice log: the video is too big to keep', ['id' => $row->id, 'bytes' => $bytes]);

                return false;
            }

            $file = self::DIRECTORY . '/' . $row->id . ($row->kind === TelegramOwnerMessage::KIND_VOICE ? '.ogg' : '.mp4');
            $path = self::path($file);
            $directory = dirname($path);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                throw new \RuntimeException("Cannot create {$directory}");
            }

            $telegram->downloadToFile($media, $path . '.part');
            rename($path . '.part', $path);

            $row->forceFill(['file' => $file])->save();

            return true;
        } catch (Throwable $e) {
            Log::warning('Owner voice not downloaded', ['id' => $row->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The person we know in this private chat, when the account $listenerKey
     * is the one that writes to them (DutyOwners); null otherwise.
     */
    private function person(int $chatId, ?string $listenerKey): ?OperationUser
    {
        if ($chatId <= 0) {
            return null;
        }

        $person = OperationUser::query()->where('telegram_id', $chatId)->first();

        if ($person === null || app(DutyOwners::class)->penaltyOwner($person->roleOrDefault()) !== $listenerKey) {
            return null;
        }

        return $person;
    }

    /**
     * The voice or video into storage/app/telegram/owner-voices. Only this
     * fiber waits for it; a failure leaves the row without a file (the
     * panel says so and links the chat, the words can still be written
     * from the phone).
     */
    private function download(TelegramOwnerMessage $row, Voice|RoundVideo|Video $media): void
    {
        try {
            if ($media->size > self::MAX_FILE_BYTES) {
                Log::info('Voice log: the video is too big to keep', ['id' => $row->id, 'bytes' => $media->size]);

                return;
            }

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
