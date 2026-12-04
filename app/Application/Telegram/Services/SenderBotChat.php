<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotMessage;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Support\Facades\Log;

/**
 * The sender bot's conversation with people (the owner, 12-02, after
 * competitors wrote to the bot): what a person writes to it is kept and
 * brought to the admin in the bot, and the admin answers -
 *
 * - in the bot: "Reply" to the person's message (or "↩️ Ответить" under
 *   it, then write); text, photo, voice - anything goes back as it is;
 * - in the panel: the page "Переписка", or "Написать через бота" on a user.
 *
 * Who is heard: one waiting for the admin's word, turned away, or new (their
 * words go to the admin, then the bot answers as before); a person let in
 * writes through "💬 Написать администратору". A blocked one is kept but not
 * brought. The admin's own messages are not.
 */
final class SenderBotChat
{
    /** What a message may be. */
    public const KINDS = ['text', 'photo', 'video', 'animation', 'document', 'voice', 'audio', 'video_note', 'sticker', 'contact', 'location'];

    /** The admin's "↩️ Ответить" prompts still answered: prompt message id => person id. */
    private const PROMPTS_KEY = 'sender_bot.chat_prompts';

    private const PROMPTS_KEPT = 30;

    /** A person's message brought to the admin at most this often, a flood beyond is only kept. */
    private const RELAY_PER_MINUTE = 10;

    public function __construct(private readonly SenderBotSettings $settings) {}

    public static function kind(array $message): ?string
    {
        foreach (self::KINDS as $kind) {
            if (isset($message[$kind])) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * A person wrote to the bot: kept, and brought to the admin (not a
     * blocked one's, not the admin's own). Null: nothing to keep (a service
     * message).
     */
    public function incoming(BotApi $api, TelegramSenderBotUser $user, array $message): ?TelegramSenderBotMessage
    {
        $kind = self::kind($message);

        if ($kind === null || $this->settings->isAdmin($user->telegram_user_id)) {
            return null;
        }

        $blocked = $user->status === TelegramSenderBotUser::STATUS_BLOCKED;

        /* Already kept in their dialog (SenderBotTranscript): now it is to the admin. */
        $row = app(SenderBotTranscript::class)->incoming($message) ?? new TelegramSenderBotMessage([
            'sender_bot_user_id' => $user->id,
            'direction' => TelegramSenderBotMessage::IN,
            'kind' => $kind,
            'text' => self::textOf($message),
            'file_id' => self::fileOf($message, $kind),
            'chat_message_id' => isset($message['message_id']) ? (int) $message['message_id'] : null,
        ]);

        $row->forceFill([
            'to_admin' => true,
            /* A blocked one's words are kept, the admin is not bothered. */
            'read_at' => $blocked ? now() : null,
        ])->save();

        SenderBotHistory::add('chat_in', TelegramSenderBotEvent::ACTOR_USER, $user, data: array_filter([
            'kind' => $kind === 'text' ? null : $kind,
            'text' => $row->text !== null ? mb_substr($row->text, 0, 200) : null,
        ]));

        if (! $blocked && $this->recent($user) <= self::RELAY_PER_MINUTE) {
            $this->relay($api, $user, $row, $message);
        }

        return $row;
    }

    /**
     * The admin wrote in the bot: an answer to a person when it replies to
     * one of theirs (or to the "↩️ Ответить" prompt). False: not an answer,
     * the bot goes on as usual.
     */
    public function fromAdmin(BotApi $api, array $message): bool
    {
        if (! $this->settings->isAdmin($message['from']['id'] ?? null)) {
            return false;
        }

        $replyTo = (int) ($message['reply_to_message']['message_id'] ?? 0);
        $user = $replyTo > 0 ? $this->personOf($replyTo) : null;

        if ($user === null) {
            return false;
        }

        $chat = (int) ($message['chat']['id'] ?? $message['from']['id']);

        if (trim((string) ($message['text'] ?? '')) === '/cancel') {
            $this->quietly(fn () => $api->call('sendMessage', ['chat_id' => $chat, 'text' => __('sender_bot.chat_cancelled', [], SenderBotDialog::ADMIN_LOCALE)]));

            return true;
        }

        $row = $this->answer($api, $user, $message, $chat);

        $this->quietly(fn () => $api->call('sendMessage', [
            'chat_id' => $chat,
            'text' => $row->error === null
                ? __('sender_bot.chat_delivered', ['name' => $user->name()], SenderBotDialog::ADMIN_LOCALE)
                : __('sender_bot.chat_failed', ['name' => $user->name(), 'reason' => $row->error], SenderBotDialog::ADMIN_LOCALE),
            'reply_parameters' => ['message_id' => (int) ($message['message_id'] ?? 0), 'allow_sending_without_reply' => true],
        ]));

        return true;
    }

    /**
     * The buttons under a person's message in the admin's chat:
     * chat:r:<id> answer, chat:b:<id> block.
     *
     * @return string|null what the admin is shown on the button
     */
    public function callback(BotApi $api, array $query): ?string
    {
        $data = (string) ($query['data'] ?? '');
        $locale = SenderBotDialog::ADMIN_LOCALE;

        if (! $this->settings->isAdmin($query['from']['id'] ?? null)) {
            return __('sender_bot.admin_only', [], $locale);
        }

        if (preg_match('/^chat:([rb]):(\d+)$/', $data, $m) !== 1) {
            return null;
        }

        $user = TelegramSenderBotUser::query()->find((int) $m[2]);

        if ($user === null) {
            return __('sender_bot.chat_gone', [], $locale);
        }

        $chat = (int) ($query['message']['chat']['id'] ?? $query['from']['id']);

        if ($m[1] === 'b') {
            if ($user->status === TelegramSenderBotUser::STATUS_BLOCKED) {
                return __('sender_bot.chat_already_blocked', [], $locale);
            }

            app(SenderBotDialog::class)->decide($user, 'block');
            TelegramSenderBotMessage::query()->unread()->where('sender_bot_user_id', $user->id)->update(['read_at' => now()]);

            return __('sender_bot.chat_blocked', ['name' => $user->name()], $locale);
        }

        $prompt = $api->call('sendMessage', [
            'chat_id' => $chat,
            'text' => __('sender_bot.chat_prompt', ['name' => $user->name()], $locale),
            'reply_markup' => ['force_reply' => true, 'input_field_placeholder' => mb_substr(__('sender_bot.chat_placeholder', ['name' => $user->name()], $locale), 0, 64)],
        ]);

        if (is_array($prompt) && isset($prompt['message_id'])) {
            $this->rememberPrompt((int) $prompt['message_id'], $user->id);
        }

        return null;
    }

    /**
     * The admin's message from their chat with the bot, to the person: the
     * "from the administrator" line, then the message as it is.
     */
    public function answer(BotApi $api, TelegramSenderBotUser $user, array $message, int $fromChat): TelegramSenderBotMessage
    {
        /* Kept below as the admin's answer, not as the bot's own words. */
        $api = $api->plain();
        $kind = self::kind($message) ?? 'text';
        $text = self::textOf($message);
        $sent = null;
        $error = null;

        try {
            if ($kind === 'text') {
                $sent = $api->call('sendMessage', [
                    'chat_id' => $user->telegram_user_id,
                    'text' => __('sender_bot.admin_says', [], $user->locale()) . "\n\n" . $text,
                ]);
            } else {
                $api->call('sendMessage', ['chat_id' => $user->telegram_user_id, 'text' => __('sender_bot.admin_says', [], $user->locale())]);
                $sent = $api->call('copyMessage', [
                    'chat_id' => $user->telegram_user_id,
                    'from_chat_id' => $fromChat,
                    'message_id' => (int) $message['message_id'],
                ]);
            }
        } catch (BotApiError $e) {
            $error = mb_substr($e->reason(), 0, 255);
        }

        return $this->out($user, $kind, $text, self::fileOf($message, $kind), $sent, $error, TelegramSenderBotMessage::VIA_BOT);
    }

    /**
     * The admin's words from the panel to the person.
     */
    public function send(TelegramSenderBotUser $user, string $text): TelegramSenderBotMessage
    {
        $api = $this->settings->api()?->plain();
        $sent = null;
        $error = $api === null ? 'no bot' : null;

        if ($api !== null) {
            try {
                $sent = $api->call('sendMessage', [
                    'chat_id' => $user->telegram_user_id,
                    'text' => __('sender_bot.admin_says', [], $user->locale()) . "\n\n" . $text,
                ]);
            } catch (BotApiError $e) {
                $error = mb_substr($e->reason(), 0, 255);
            }
        }

        return $this->out($user, 'text', $text, null, $sent, $error, TelegramSenderBotMessage::VIA_PANEL);
    }

    /** The admin has seen what the person wrote. */
    public function markRead(TelegramSenderBotUser $user): int
    {
        return TelegramSenderBotMessage::query()->unread()->where('sender_bot_user_id', $user->id)->update(['read_at' => now()]);
    }

    public static function unreadCount(): int
    {
        return TelegramSenderBotMessage::query()->unread()->count();
    }

    /**
     * @param mixed $sent what Telegram answered (the message), or null
     */
    private function out(TelegramSenderBotUser $user, string $kind, ?string $text, ?string $file, mixed $sent, ?string $error, string $via): TelegramSenderBotMessage
    {
        $row = TelegramSenderBotMessage::query()->create([
            'sender_bot_user_id' => $user->id,
            'direction' => TelegramSenderBotMessage::OUT,
            'kind' => $kind,
            'text' => $text,
            'file_id' => $file,
            'chat_message_id' => is_array($sent) && isset($sent['message_id']) ? (int) $sent['message_id'] : null,
            'via' => $via,
            'error' => $error,
        ]);

        /* Answered: what they wrote is seen. */
        $this->markRead($user);

        SenderBotHistory::add('admin_message', TelegramSenderBotEvent::ACTOR_ADMIN, $user, data: array_filter([
            'text' => $text !== null ? mb_substr($text, 0, 200) : $kind,
            'error' => $error,
        ]));

        return $row;
    }

    /**
     * To the admin: who wrote (name, @username, id, where they are with
     * the bot) with Answer / Block, and the message itself under it.
     */
    private function relay(BotApi $api, TelegramSenderBotUser $user, TelegramSenderBotMessage $row, array $message): void
    {
        $admin = $this->settings->adminId();

        if ($admin === null) {
            return;
        }

        $locale = SenderBotDialog::ADMIN_LOCALE;
        $who = array_filter([
            $user->username ? '@' . $user->username : null,
            'id ' . $user->telegram_user_id,
            __('sender_bot.chat_statuses.' . $user->status, [], $locale),
        ]);

        try {
            $header = $api->call('sendMessage', [
                'chat_id' => $admin,
                'parse_mode' => 'HTML',
                'text' => __('sender_bot.chat_header', [
                    'name' => '<a href="tg://user?id=' . $user->telegram_user_id . '">' . e($user->name()) . '</a>',
                    'who' => e(implode(' · ', $who)),
                ], $locale),
                'reply_markup' => ['inline_keyboard' => [[
                    ['text' => __('sender_bot.btn_chat_answer', [], $locale), 'callback_data' => 'chat:r:' . $user->id],
                    ['text' => __('sender_bot.btn_chat_block', [], $locale), 'callback_data' => 'chat:b:' . $user->id],
                ]]],
            ]);

            $headerId = is_array($header) && isset($header['message_id']) ? (int) $header['message_id'] : null;

            $copy = $api->call('copyMessage', array_filter([
                'chat_id' => $admin,
                'from_chat_id' => $user->telegram_user_id,
                'message_id' => (int) $message['message_id'],
                'reply_parameters' => $headerId !== null ? ['message_id' => $headerId, 'allow_sending_without_reply' => true] : null,
            ], static fn ($v) => $v !== null));

            $row->forceFill([
                'admin_header_id' => $headerId,
                'admin_message_id' => is_array($copy) && isset($copy['message_id']) ? (int) $copy['message_id'] : null,
            ])->save();
        } catch (BotApiError $e) {
            Log::warning('Sender bot: a person\'s message was not brought to the admin', ['user' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** The person a message in the admin's chat is of: their copy, its header, or an answer prompt. */
    private function personOf(int $adminMessageId): ?TelegramSenderBotUser
    {
        $row = TelegramSenderBotMessage::query()
            ->where(fn ($q) => $q->where('admin_message_id', $adminMessageId)->orWhere('admin_header_id', $adminMessageId))
            ->latest('id')
            ->first();

        if ($row !== null) {
            return $row->user;
        }

        $prompts = TelegramSetting::get(self::PROMPTS_KEY);
        $userId = is_array($prompts) ? ($prompts[(string) $adminMessageId] ?? null) : null;

        return $userId !== null ? TelegramSenderBotUser::query()->find((int) $userId) : null;
    }

    private function rememberPrompt(int $promptId, int $userId): void
    {
        $prompts = TelegramSetting::get(self::PROMPTS_KEY);
        $prompts = is_array($prompts) ? $prompts : [];
        $prompts[(string) $promptId] = $userId;

        TelegramSetting::set(self::PROMPTS_KEY, array_slice($prompts, -self::PROMPTS_KEPT, null, true));
    }

    /** The person's messages of the last minute. */
    private function recent(TelegramSenderBotUser $user): int
    {
        return TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $user->id)
            ->where('direction', TelegramSenderBotMessage::IN)
            ->where('created_at', '>=', now()->subMinute())
            ->count();
    }

    public static function textOf(array $message): ?string
    {
        $text = $message['text'] ?? $message['caption'] ?? null;

        if (isset($message['contact'])) {
            $contact = (array) $message['contact'];
            $text = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? '') . ' ' . ($contact['phone_number'] ?? ''));
        } elseif (isset($message['location'])) {
            $text = ($message['location']['latitude'] ?? '') . ', ' . ($message['location']['longitude'] ?? '');
        }

        return is_string($text) && trim($text) !== '' ? mb_substr($text, 0, 4096) : null;
    }

    public static function fileOf(array $message, string $kind): ?string
    {
        $media = $message[$kind] ?? null;

        if ($kind === 'photo' && is_array($media)) {
            $media = end($media);
        }

        $id = is_array($media) ? ($media['file_id'] ?? null) : null;

        return is_string($id) ? mb_substr($id, 0, 255) : null;
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (BotApiError) {
            /* Only a notice. */
        }
    }
}
