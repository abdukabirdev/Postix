<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramSenderBotMessage;
use App\Models\Telegram\TelegramSenderBotUser;

/**
 * The whole dialog of every person with the sender bot, for the page
 * "Переписка" (the owner, 12-04: "the conversation is not clear at all, I
 * want to see all their messages"): what they write, the buttons they
 * press, and everything the bot says to them - as it looks in Telegram.
 *
 * What is written to the admin is SenderBotChat's (to_admin, unread); the
 * rest is only kept, seen at once, the badge does not light for it. The
 * admin's own chat with the bot and drivers (not users) are not kept.
 */
final class SenderBotTranscript
{
    /** The bot's sends kept, method => kind. */
    private const SENDS = [
        'sendMessage' => 'text',
        'sendPhoto' => 'photo',
        'sendVideo' => 'video',
        'sendAnimation' => 'animation',
        'sendDocument' => 'document',
        'sendAudio' => 'audio',
        'sendVoice' => 'voice',
        'sendVideoNote' => 'video_note',
        'sendSticker' => 'sticker',
        'sendContact' => 'contact',
        'sendLocation' => 'location',
        'copyMessage' => TelegramSenderBotMessage::KIND_COPY,
        'forwardMessage' => TelegramSenderBotMessage::KIND_COPY,
    ];

    private const EDITS = ['editMessageText', 'editMessageCaption', 'editMessageReplyMarkup'];

    public function __construct(private readonly SenderBotSettings $settings) {}

    /** For BotApi::observed(): every successful call of the sender bot. */
    public static function observer(): \Closure
    {
        return static fn (string $method, array $params, mixed $result) => app(self::class)->sent($method, $params, $result);
    }

    /**
     * A message of a person in their chat with the bot. Kept once: a second
     * call for the same message gives the row kept before.
     */
    public function incoming(array $message): ?TelegramSenderBotMessage
    {
        $user = $this->person($message['from']['id'] ?? null);
        $kind = SenderBotChat::kind($message);

        if ($user === null || $kind === null) {
            return null;
        }

        $id = isset($message['message_id']) ? (int) $message['message_id'] : null;
        $kept = $id !== null ? self::keptIn($user, $id) : null;

        return $kept ?? TelegramSenderBotMessage::query()->create([
            'sender_bot_user_id' => $user->id,
            'direction' => TelegramSenderBotMessage::IN,
            'kind' => $kind,
            'text' => SenderBotChat::textOf($message),
            'file_id' => SenderBotChat::fileOf($message, $kind),
            'media' => SenderBotChat::mediaOf($message, $kind),
            'chat_message_id' => $id,
            'reply_to' => SenderBotChat::replyOf($message),
            'read_at' => now(),
        ]);
    }

    /** A button a person pressed under the bot's message: its label. */
    public function pressed(array $query): ?TelegramSenderBotMessage
    {
        $user = $this->person($query['from']['id'] ?? null);

        if ($user === null) {
            return null;
        }

        return TelegramSenderBotMessage::query()->create([
            'sender_bot_user_id' => $user->id,
            'direction' => TelegramSenderBotMessage::IN,
            'kind' => TelegramSenderBotMessage::KIND_BUTTON,
            'text' => self::label((array) ($query['message']['reply_markup'] ?? []), (string) ($query['data'] ?? '')),
            'read_at' => now(),
        ]);
    }

    /** The bot said or changed something in a person's chat. */
    public function sent(string $method, array $params, mixed $result): void
    {
        $edit = in_array($method, self::EDITS, true);

        if (! $edit && ! isset(self::SENDS[$method])) {
            return;
        }

        $user = $this->person($params['chat_id'] ?? null);

        if ($user === null) {
            return;
        }

        $buttons = self::buttons($params['reply_markup'] ?? null);

        if ($edit) {
            $this->edited($user, $method, $params, $buttons);

            return;
        }

        $kind = self::SENDS[$method];
        $text = $params['text'] ?? $params['caption'] ?? null;
        $file = null;
        $media = null;

        if ($kind === TelegramSenderBotMessage::KIND_COPY) {
            /* Their own message shown back to them (their post before it goes). */
            $source = (int) ($params['from_chat_id'] ?? 0) === $user->telegram_user_id
                ? self::keptIn($user, (int) ($params['message_id'] ?? 0))
                : null;

            if ($source !== null) {
                [$kind, $file, $media] = [$source->kind, $source->file_id, $source->media];
                $text = $params['caption'] ?? $source->text;
            }
        } elseif ($kind === 'location') {
            $text = ($params['latitude'] ?? '') . ', ' . ($params['longitude'] ?? '');
        } elseif ($kind === 'contact') {
            $text = trim(($params['first_name'] ?? '') . ' ' . ($params['phone_number'] ?? ''));
        } elseif ($kind !== 'text') {
            /* Telegram's answer has the file as it keeps it; the call may have had a link. */
            $given = $params[$kind] ?? null;
            $file = is_array($result) ? SenderBotChat::fileOf($result, $kind) : null;
            $file ??= is_string($given) && ! str_starts_with($given, 'http') ? mb_substr($given, 0, 255) : null;
            $media = is_array($result) ? SenderBotChat::mediaOf($result, $kind) : null;
        }

        TelegramSenderBotMessage::query()->create([
            'sender_bot_user_id' => $user->id,
            'direction' => TelegramSenderBotMessage::OUT,
            'kind' => $kind,
            'text' => is_string($text) && trim($text) !== '' ? mb_substr($text, 0, 4096) : null,
            'file_id' => $file,
            'media' => $media,
            'buttons' => $buttons,
            'chat_message_id' => is_array($result) && isset($result['message_id']) ? (int) $result['message_id'] : null,
            'reply_to' => is_numeric($params['reply_parameters']['message_id'] ?? $params['reply_to_message_id'] ?? null)
                ? (int) ($params['reply_parameters']['message_id'] ?? $params['reply_to_message_id'])
                : null,
            'via' => TelegramSenderBotMessage::VIA_AUTO,
        ]);
    }

    /** The bot changed one of its messages (a post card): the kept one shows it as it is now. */
    private function edited(TelegramSenderBotUser $user, string $method, array $params, ?array $buttons): void
    {
        $row = TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $user->id)
            ->where('direction', TelegramSenderBotMessage::OUT)
            ->where('chat_message_id', (int) ($params['message_id'] ?? 0))
            ->latest('id')
            ->first();

        if ($row === null) {
            return;
        }

        $text = $params['text'] ?? $params['caption'] ?? null;

        if ($method !== 'editMessageReplyMarkup' && is_string($text)) {
            $row->text = mb_substr($text, 0, 4096);
        }

        $row->buttons = $buttons;
        $row->save();
    }

    /** A person the dialog is kept for: a user of the bot, not the admin. */
    private function person(mixed $chatId): ?TelegramSenderBotUser
    {
        if (! is_numeric($chatId) || (int) $chatId <= 0 || $this->settings->isAdmin((int) $chatId)) {
            return null;
        }

        return TelegramSenderBotUser::query()->where('telegram_user_id', (int) $chatId)->first();
    }

    private static function keptIn(TelegramSenderBotUser $user, int $messageId): ?TelegramSenderBotMessage
    {
        return TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $user->id)
            ->where('direction', TelegramSenderBotMessage::IN)
            ->where('chat_message_id', $messageId)
            ->first();
    }

    /**
     * The labels of the buttons under a message, rows of strings; null:
     * none (or the keyboard taken away).
     *
     * @return list<list<string>>|null
     */
    private static function buttons(mixed $markup): ?array
    {
        if (is_string($markup)) {
            $markup = json_decode($markup, true);
        }

        $rows = is_array($markup) ? ($markup['inline_keyboard'] ?? $markup['keyboard'] ?? null) : null;

        if (! is_array($rows)) {
            return null;
        }

        $labels = [];

        foreach ($rows as $row) {
            $line = [];

            foreach ((array) $row as $button) {
                $text = is_array($button) ? ($button['text'] ?? null) : $button;

                if (is_string($text) && $text !== '') {
                    $line[] = mb_substr($text, 0, 64);
                }
            }

            if ($line !== []) {
                $labels[] = $line;
            }
        }

        return $labels !== [] ? $labels : null;
    }

    /** The label of the pressed button, found by its callback data. */
    private static function label(array $markup, string $data): ?string
    {
        foreach ((array) ($markup['inline_keyboard'] ?? []) as $row) {
            foreach ((array) $row as $button) {
                if (is_array($button) && ($button['callback_data'] ?? null) === $data && isset($button['text'])) {
                    return mb_substr((string) $button['text'], 0, 255);
                }
            }
        }

        return null;
    }
}
