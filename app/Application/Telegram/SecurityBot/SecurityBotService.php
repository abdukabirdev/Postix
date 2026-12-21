<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The profile bot (Zanjeer Security): a bot a person adds to their own
 * Telegram profile (Settings -> Telegram Business -> Chatbots). Telegram
 * then sends it every message of that profile's private chats as
 * business_message updates.
 *
 * The updates come by the webhook straight to our server, with SECRET in
 * X-Telegram-Bot-Api-Secret-Token; the webhook is set from the panel when
 * the token is connected. Every update is kept
 * (telegram_security_bot_updates) - of a profile without access only the
 * profile itself (SecurityBotAccess); what the owner is told comes after
 * (SecurityBotNotifier).
 *
 * 12-16: the site's certificate is back. Until then the updates went
 * through izicrm.uz, which sends the same secret as X-Postix-Secret: still
 * taken until the webhook is set again; TELEGRAM_SECURITY_BOT_WEBHOOK can
 * point it back.
 */
final class SecurityBotService
{
    /** Where Telegram sends the bot's updates (SecurityBotWebhookController). */
    public const WEBHOOK = 'https://postixai.uz/api/telegram/security-bot/webhook';

    /** The webhook's secret: Telegram sends it back with every update (izicrm sent the same). */
    public const SECRET = 'HeA0T1fbwkshVp795JrpdLIdUZSlnQDp6NDscJ0mOjs';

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

    /** The business messages: kept only for a profile let in. */
    private const PROFILE_MESSAGES = [
        TelegramSecurityBotUpdate::BUSINESS_MESSAGE,
        TelegramSecurityBotUpdate::BUSINESS_EDITED,
        TelegramSecurityBotUpdate::BUSINESS_DELETED,
    ];

    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotAccess $access,
    ) {}

    /**
     * The token typed in the panel. Its webhook is pointed at our server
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

    /** Where Telegram sends the bot's updates: our server, unless .env says another address. */
    public static function webhookUrl(): string
    {
        $url = config('services.telegram.security_bot_webhook');

        return is_string($url) && $url !== '' ? $url : self::WEBHOOK;
    }

    /**
     * Points the bot's webhook at our server with the secret and the
     * business updates asked for. Null: done; else Telegram's reason.
     */
    public function setWebhook(?BotApi $api = null): ?string
    {
        $api ??= $this->settings->api();

        if ($api === null) {
            return 'no bot';
        }

        try {
            $api->call('setWebhook', ['url' => self::webhookUrl(), 'allowed_updates' => self::UPDATES, 'secret_token' => self::SECRET]);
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
    /**
     * The webhook's address checked from outside, as Telegram reaches it:
     * a test update to it over the internet (the name, the certificate,
     * the web server), with the secret as Telegram sends it; the webhook
     * takes it, keeps nothing and notes it came. Through izicrm (the
     * address in .env) izicrm hands it back with its own header.
     *
     * @return array{url: string, status: int|null, location: string|null, body: string|null, error: string|null, came_back: bool, ms: int}
     */
    public function ping(): array
    {
        $id = Str::random(24);
        $started = microtime(true);
        $status = $location = $body = $error = null;

        try {
            $response = Http::timeout(20)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])
                ->acceptJson()
                ->asJson()
                ->post(self::webhookUrl(), ['update_id' => 0, 'postix_ping' => $id]);

            $status = $response->status();
            $location = $response->header('Location') ?: null;
            $body = mb_substr($response->body(), 0, 300);
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 300);
        }

        return [
            'url' => self::webhookUrl(),
            'status' => $status,
            'location' => $location,
            'body' => $body,
            'error' => $error,
            'came_back' => $this->settings->lastPing()['id'] === $id,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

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
     * @return TelegramSecurityBotUpdate|null the row kept; null: kept before, or of a profile without access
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
            $this->access->settle($connection, recheck: true);
        } elseif ($connectionId !== null) {
            $connection = TelegramSecurityBotConnection::query()->where('connection_id', $connectionId)->first()
                ?? $this->fetchConnection($connectionId);
        }

        /*
         * Someone not let in (yet), or who has not accepted the terms: their
         * chats are not ours to keep. The week after a paid month they still
         * are, quietly (SecurityBotGrace).
         */
        if (in_array($type, self::PROFILE_MESSAGES, true)
            && ($connection === null
                || ! SecurityBotOnboarding::agreed($connection->user_id)
                || ! (SecurityBotAccess::granted($this->access->settle($connection)) || SecurityBotGrace::keeps($connection)))) {
            return null;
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
            'file_uid' => $isMessage ? self::file($body)['uid'] : null,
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
            $this->markDeleted($connectionId, (int) $chat['id'], self::deletedIds($body), (int) $update['update_id'], $now);
        }

        $this->settings->setState(['update_at' => $now->toIso8601String(), 'update_type' => $type]);

        return TelegramSecurityBotUpdate::query()->where('update_id', (int) $update['update_id'])->first();
    }

    /**
     * The messages a deletion took away: marked deleted, and by whom as
     * far as it can be told - the owner's own messages by the owner, the
     * other side's by the other side, both at once: the chat cleared.
     */
    private function markDeleted(string $connectionId, int $chatId, array $ids, int $updateId, Carbon $now): void
    {
        $originals = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connectionId)
            ->where('chat_id', $chatId)
            ->whereIn('message_id', $ids)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->whereNull('deleted_at');

        $own = (clone $originals)->where('outgoing', true)->distinct()->pluck('message_id')->all();
        $other = (clone $originals)->where(fn ($q) => $q->where('outgoing', false)->orWhereNull('outgoing'))->distinct()->pluck('message_id')->all();

        (clone $originals)->where('outgoing', true)->update(['deleted_at' => $now, 'deleted_by' => TelegramSecurityBotUpdate::DELETED_BY_OWNER]);
        (clone $originals)->update(['deleted_at' => $now, 'deleted_by' => TelegramSecurityBotUpdate::DELETED_BY_OTHER]);

        $by = match (true) {
            $own !== [] && $other !== [] => TelegramSecurityBotUpdate::DELETED_BY_MIXED,
            $own !== [] => TelegramSecurityBotUpdate::DELETED_BY_OWNER,
            $other !== [] => TelegramSecurityBotUpdate::DELETED_BY_OTHER,
            default => null,
        };

        TelegramSecurityBotUpdate::query()->where('update_id', $updateId)->update(['deleted_by' => $by]);

        Log::info('Security bot deletion', [
            'profile' => $connectionId,
            'chat' => $chatId,
            'messages' => count($ids),
            'own' => count($own),
            'other' => count($other),
            'unknown' => count($ids) - count($own) - count($other),
            'by' => $by,
        ]);
    }

    /**
     * The file a message carries: the largest photo, or the one file of its
     * kind - its id to send again, its lasting id, size, name and type.
     *
     * @return array{id: string|null, uid: string|null, size: int|null, name: string|null, mime: string|null}
     */
    public static function file(array $message): array
    {
        $file = null;

        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            $sizes = $message['photo'];
            $file = end($sizes);
        } else {
            foreach (['video', 'video_note', 'voice', 'audio', 'document', 'animation', 'sticker'] as $kind) {
                if (is_array($message[$kind] ?? null)) {
                    $file = $message[$kind];

                    break;
                }
            }
        }

        $file = is_array($file) ? $file : [];

        return [
            'id' => isset($file['file_id']) ? (string) $file['file_id'] : null,
            'uid' => isset($file['file_unique_id']) ? mb_substr((string) $file['file_unique_id'], 0, 64) : null,
            'size' => isset($file['file_size']) ? (int) $file['file_size'] : null,
            'name' => isset($file['file_name']) ? (string) $file['file_name'] : null,
            'mime' => isset($file['mime_type']) ? (string) $file['mime_type'] : null,
        ];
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
        $enabled = (bool) ($found['is_enabled'] ?? true);
        $before = TelegramSecurityBotConnection::query()->where('connection_id', (string) $found['id'])->value('disconnected_at');

        return TelegramSecurityBotConnection::query()->updateOrCreate(
            ['connection_id' => (string) $found['id']],
            [
                'user_id' => (int) ($user['id'] ?? 0),
                'user_chat_id' => isset($found['user_chat_id']) ? (int) $found['user_chat_id'] : null,
                'name' => self::name($user),
                'username' => isset($user['username']) ? mb_substr((string) $user['username'], 0, 64) : null,
                /* Bot API 9: rights; before it only can_reply. */
                'rights' => is_array($found['rights'] ?? null) ? $found['rights'] : ['can_reply' => (bool) ($found['can_reply'] ?? false)],
                'is_enabled' => $enabled,
                /* Taken off the profile: when, for the data kept 30 days after. */
                'disconnected_at' => $enabled ? null : ($before ?? now()),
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
