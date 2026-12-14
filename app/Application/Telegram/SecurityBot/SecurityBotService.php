<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * The profile bot (Zanjeer Security): a bot a person adds to their own
 * Telegram profile (Settings -> Telegram Business -> Chatbots). Telegram
 * then sends it every message of that profile's private chats as
 * business_message updates.
 *
 * The updates come by the webhook to izicrm.uz, which forwards them here
 * (our server does not get Telegram's webhooks); the webhook is set from
 * the panel when the token is connected. For now every update is only
 * kept (telegram_security_bot_updates) - what is done with a message
 * comes on top of this.
 */
final class SecurityBotService
{
    /** izicrm.uz takes the bot's updates and forwards them to /api/telegram/security-bot/webhook. */
    public const WEBHOOK = 'https://izicrm.uz/api/telegram/postix-zanjeer-security';

    /** What Telegram sends the bot: the profiles' messages and the bot's own chat. */
    public const UPDATES = [
        'message',
        'edited_message',
        'callback_query',
        'my_chat_member',
        TelegramSecurityBotUpdate::BUSINESS_CONNECTION,
        TelegramSecurityBotUpdate::BUSINESS_MESSAGE,
        TelegramSecurityBotUpdate::BUSINESS_EDITED,
        TelegramSecurityBotUpdate::BUSINESS_DELETED,
    ];

    /** The message types whose author may be the profile's owner. */
    private const MESSAGES = [
        'message',
        'edited_message',
        TelegramSecurityBotUpdate::BUSINESS_MESSAGE,
        TelegramSecurityBotUpdate::BUSINESS_EDITED,
    ];

    /** What a message carries, first match wins; none of them = text. */
    private const KINDS = [
        'photo', 'video', 'video_note', 'voice', 'audio', 'document', 'animation',
        'sticker', 'contact', 'location', 'venue', 'poll', 'dice',
    ];

    private const TEXT_LIMIT = 4000;

    public function __construct(private readonly SecurityBotSettings $settings) {}

    /**
     * The token typed in the panel. Its webhook is pointed at izicrm.uz
     * (webhook_error: why that failed, null when done); the bot before it,
     * if another, stops getting updates.
     *
     * business: the business mode is on in @BotFather - without it nobody
     * can add the bot to a profile.
     *
     * @return array{id: int, username: string, name: string, business: bool, webhook_error: string|null}
     *
     * @throws DomainException taken
     * @throws BotApiError
     */
    public function connect(string $token): array
    {
        if (in_array($token, SecurityBotSettings::takenTokens(), true)) {
            throw new DomainException('taken');
        }

        $api = new BotApi($token);
        $bot = self::bot((array) $api->call('getMe'));

        $old = $this->settings->token();

        if ($old !== null && $old !== $token) {
            try {
                (new BotApi($old))->call('deleteWebhook');
            } catch (BotApiError) {
                /* Blocked or revoked: it sends nothing anyway. */
            }
        }

        $this->settings->saveToken($token, $bot);
        $bot['webhook_error'] = $this->setWebhook($api);

        return $bot;
    }

    /**
     * @return array{id: int, username: string, name: string, business: bool}
     */
    public static function bot(array $me): array
    {
        return [
            'id' => (int) ($me['id'] ?? 0),
            'username' => (string) ($me['username'] ?? ''),
            'name' => trim((string) ($me['first_name'] ?? '')),
            'business' => (bool) ($me['can_connect_to_business'] ?? false),
        ];
    }

    /** Where Telegram sends the bot's updates: izicrm.uz, which forwards them here. */
    public static function webhookUrl(): string
    {
        return (string) config('services.telegram.security_bot_webhook', self::WEBHOOK);
    }

    /**
     * Points the bot's webhook at izicrm.uz with the business updates
     * asked for. Null: done; else Telegram's reason.
     */
    public function setWebhook(?BotApi $api = null): ?string
    {
        $api ??= $this->settings->api();

        if ($api === null) {
            return 'no bot';
        }

        try {
            $api->call('setWebhook', ['url' => self::webhookUrl(), 'allowed_updates' => self::UPDATES]);
        } catch (BotApiError $e) {
            return $e->reason();
        }

        return null;
    }

    /**
     * The webhook as Telegram has it, for the panel; null without a bot.
     * The bot is asked again too: the business mode may have been turned
     * on in @BotFather since it was connected.
     *
     * business: the business updates are among the ones the webhook gets.
     *
     * @return array{url: string, ours: bool, business: bool, pending: int, error: string|null, error_at: string|null}|null
     *
     * @throws BotApiError
     */
    public function webhookInfo(): ?array
    {
        $api = $this->settings->api();

        if ($api === null) {
            return null;
        }

        try {
            $this->settings->saveBot(self::bot((array) $api->call('getMe')));
        } catch (BotApiError) {
            /* The webhook below says what is wrong. */
        }

        $info = (array) $api->call('getWebhookInfo');
        $url = (string) ($info['url'] ?? '');
        $allowed = is_array($info['allowed_updates'] ?? null) ? $info['allowed_updates'] : [];
        $errorAt = (int) ($info['last_error_date'] ?? 0);

        return [
            'url' => $url,
            'ours' => $url === self::webhookUrl(),
            /* None listed = every type but chat_member and the reactions. */
            'business' => $allowed === [] || in_array(TelegramSecurityBotUpdate::BUSINESS_MESSAGE, $allowed, true),
            'pending' => (int) ($info['pending_update_count'] ?? 0),
            'error' => isset($info['last_error_message']) ? (string) $info['last_error_message'] : null,
            'error_at' => $errorAt > 0 ? date(DATE_ATOM, $errorAt) : null,
        ];
    }

    /**
     * One update from the webhook, kept as it came. A business_connection
     * (the bot added to a profile, its rights changed, taken off) also
     * updates that profile; a deletion marks the messages it took away.
     * What the owner is told comes after (SecurityBotNotifier).
     *
     * @return TelegramSecurityBotUpdate|null the row kept; null: this update was kept before
     */
    public function handleUpdate(array $update): ?TelegramSecurityBotUpdate
    {
        $type = self::typeOf($update);
        $body = is_array($update[$type] ?? null) ? $update[$type] : [];
        $isMessage = in_array($type, self::MESSAGES, true);

        $connection = null;
        $connectionId = $type === TelegramSecurityBotUpdate::BUSINESS_CONNECTION
            ? (isset($body['id']) ? (string) $body['id'] : null)
            : (isset($body['business_connection_id']) ? (string) $body['business_connection_id'] : null);

        if ($type === TelegramSecurityBotUpdate::BUSINESS_CONNECTION && $connectionId !== null) {
            $connection = $this->keepConnection($body);
        } elseif ($connectionId !== null) {
            $connection = TelegramSecurityBotConnection::query()->where('connection_id', $connectionId)->first()
                ?? $this->fetchConnection($connectionId);
        }

        $chat = is_array($body['chat'] ?? null) ? $body['chat'] : (is_array($body['message']['chat'] ?? null) ? $body['message']['chat'] : null);
        $from = $type === TelegramSecurityBotUpdate::BUSINESS_CONNECTION ? ($body['user'] ?? null) : ($body['from'] ?? null);
        $from = is_array($from) ? $from : null;

        $now = now();

        $inserted = TelegramSecurityBotUpdate::query()->insertOrIgnore([
            'update_id' => (int) $update['update_id'],
            'type' => mb_substr($type, 0, 40),
            'connection_id' => $connectionId,
            'chat_id' => isset($chat['id']) ? (int) $chat['id'] : null,
            'chat_name' => self::name($chat),
            'from_id' => isset($from['id']) ? (int) $from['id'] : null,
            'from_name' => self::name($from),
            'outgoing' => $isMessage && $connection !== null && isset($from['id']) ? (int) $from['id'] === $connection->user_id : null,
            'message_id' => $isMessage && isset($body['message_id']) ? (int) $body['message_id'] : null,
            'kind' => $isMessage ? self::kind($body) : null,
            'text' => self::text($type, $body),
            'payload' => json_encode($update, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => $now,
        ]);

        if ($inserted === 0) {
            return null;
        }

        if ($connection !== null && $type !== TelegramSecurityBotUpdate::BUSINESS_CONNECTION) {
            $connection->forceFill(['last_update_at' => $now])->save();
        }

        if ($type === TelegramSecurityBotUpdate::BUSINESS_DELETED && $connectionId !== null && isset($chat['id'])) {
            TelegramSecurityBotUpdate::query()
                ->where('connection_id', $connectionId)
                ->where('chat_id', (int) $chat['id'])
                ->whereIn('message_id', self::deletedIds($body))
                ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $now]);
        }

        $this->settings->setState(['update_at' => $now->toIso8601String(), 'update_type' => $type]);

        return TelegramSecurityBotUpdate::query()->where('update_id', (int) $update['update_id'])->first();
    }

    /**
     * The ids of the messages a deleted_business_messages took away.
     *
     * @return list<int>
     */
    public static function deletedIds(array $body): array
    {
        return array_values(array_unique(array_map(
            'intval',
            is_array($body['message_ids'] ?? null) ? $body['message_ids'] : [],
        )));
    }

    /** The kind of an update: its one field besides update_id. */
    public static function typeOf(array $update): string
    {
        foreach (array_keys($update) as $key) {
            if ($key !== 'update_id') {
                return (string) $key;
            }
        }

        return 'unknown';
    }

    /**
     * The profile as Telegram sent it (business_connection or
     * getBusinessConnection).
     */
    private function keepConnection(array $found): TelegramSecurityBotConnection
    {
        $user = is_array($found['user'] ?? null) ? $found['user'] : [];

        return TelegramSecurityBotConnection::query()->updateOrCreate(
            ['connection_id' => (string) $found['id']],
            [
                'user_id' => (int) ($user['id'] ?? 0),
                'user_chat_id' => isset($found['user_chat_id']) ? (int) $found['user_chat_id'] : null,
                'name' => self::name($user),
                'username' => isset($user['username']) ? mb_substr((string) $user['username'], 0, 64) : null,
                /* Bot API 9: rights; before it only can_reply. */
                'rights' => is_array($found['rights'] ?? null) ? $found['rights'] : ['can_reply' => (bool) ($found['can_reply'] ?? false)],
                'is_enabled' => (bool) ($found['is_enabled'] ?? true),
                'language' => str_starts_with(strtolower((string) ($user['language_code'] ?? '')), 'uz') ? 'uz' : 'ru',
                'connected_at' => isset($found['date']) ? Carbon::createFromTimestamp((int) $found['date']) : now(),
            ],
        );
    }

    /** A message of a profile not seen yet (added before the webhook was ours): asked from Telegram. */
    private function fetchConnection(string $connectionId): ?TelegramSecurityBotConnection
    {
        $api = $this->settings->api();

        if ($api === null) {
            return null;
        }

        try {
            $found = $api->call('getBusinessConnection', ['business_connection_id' => $connectionId], 10);
        } catch (BotApiError) {
            return null;
        }

        return is_array($found) && isset($found['id']) ? $this->keepConnection($found) : null;
    }

    /** A person's or a chat's name as Telegram would show it. */
    private static function name(?array $who): ?string
    {
        if ($who === null) {
            return null;
        }

        $name = trim((string) ($who['title'] ?? trim(($who['first_name'] ?? '') . ' ' . ($who['last_name'] ?? ''))));

        if ($name === '' && isset($who['username'])) {
            $name = '@' . $who['username'];
        }

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    private static function kind(array $message): string
    {
        foreach (self::KINDS as $kind) {
            if (isset($message[$kind])) {
                return $kind;
            }
        }

        return isset($message['text']) ? 'text' : 'other';
    }

    /** What the panel shows of an update: the text or caption, a button's data, the messages deleted. */
    private static function text(string $type, array $body): ?string
    {
        $text = match (true) {
            $type === TelegramSecurityBotUpdate::BUSINESS_DELETED => implode(', ', array_map(
                static fn ($id) => '#' . (int) $id,
                is_array($body['message_ids'] ?? null) ? $body['message_ids'] : [],
            )),
            $type === 'callback_query' => (string) ($body['data'] ?? ''),
            default => (string) ($body['text'] ?? $body['caption'] ?? ''),
        };

        return $text === '' ? null : mb_substr($text, 0, self::TEXT_LIMIT);
    }
}
