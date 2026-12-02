<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\VendorNoticeShield;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramResolvedPhone;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotRelayAuthor;
use App\Models\Telegram\TelegramSetting;
use danog\MadelineProto\RPCErrorException;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The cargo requests of a channel (EGS GROUP, "Информация о грузах") posted
 * by the sender bot into every group that is on, on behalf of the manager
 * named in the request:
 *
 *   EGS22142
 *   🇺🇿 Наманган → 🇷🇺 Иваново
 *   ...
 *   📞💬 +998933891467
 *   MUSAYEV ISMOIL DILSHOD O'G'LI
 *
 * Run by the sender bot's listener (the one that tells the admin) on its
 * tick: the channel is read from the last request seen on (the first run
 * only remembers where the channel is), each new one becomes a post with
 * no person of the bot behind it. The manager's link (a "✍️ Telegram:
 * @username" line under their name and the green "write to the author"
 * button) is looked up by the phone: in our people by the
 * name, among the phones the driver check resolved, else Telegram is asked
 * by the phone. No link: the post goes without the button and the sender
 * bot itself tells the main admin, once a day per manager, to ask them for
 * a @username.
 *
 * A request posted again (the channel repeats some) goes once a day; one
 * found older than MAX_AGE (the listener was down) is passed by.
 */
final class SenderBotRelay
{
    public const SETTINGS_KEY = 'sender_bot.relay';

    public const CURSOR_KEY = 'sender_bot.relay_cursor';

    public const DEFAULTS = [
        'enabled' => true,
        'channel' => 'egsgrouplogisticsrequest',
        'times' => 1,
    ];

    /** A request older than this is not posted any more, seconds. */
    private const MAX_AGE = 7200;

    /** The same request code is posted once in this, hours. */
    private const REPEAT_HOURS = 24;

    /** A found link is looked up anew after this, hours (the @username may change). */
    private const FOUND_TTL_HOURS = 72;

    /** No link: looked up again on the next request after this, minutes. */
    private const MISS_TTL_MINUTES = 60;

    /** The admin hears of one manager without a link once in this, hours. */
    private const NOTIFY_HOURS = 24;

    private const PAGE = 30;

    /** Telegram's answers to a phone nobody has. */
    private const NOT_REGISTERED = ['PHONE_NOT_OCCUPIED', 'PHONE_NUMBER_UNOCCUPIED', 'PHONE_NUMBER_INVALID'];

    private static bool $running = false;

    public function __construct(private readonly SenderBotSettings $settings) {}

    /**
     * @return array{enabled: bool, channel: string, times: int}
     */
    public static function options(): array
    {
        $saved = TelegramSetting::get(self::SETTINGS_KEY);
        $saved = is_array($saved) ? $saved : [];

        $channel = self::channelName((string) ($saved['channel'] ?? ''));

        return [
            'enabled' => filter_var($saved['enabled'] ?? self::DEFAULTS['enabled'], FILTER_VALIDATE_BOOLEAN),
            'channel' => $channel !== '' ? $channel : self::DEFAULTS['channel'],
            'times' => max(1, min(20, (int) ($saved['times'] ?? self::DEFAULTS['times']))),
        ];
    }

    public static function save(bool $enabled, ?string $channel, int $times): void
    {
        $before = self::options()['channel'];
        $channel = self::channelName((string) $channel);

        TelegramSetting::set(self::SETTINGS_KEY, [
            'enabled' => $enabled,
            'channel' => $channel !== '' ? $channel : self::DEFAULTS['channel'],
            'times' => max(1, min(20, $times)),
        ]);

        /* Another channel: read from its newest request on, not from the old one's number. */
        if (self::options()['channel'] !== $before) {
            TelegramSetting::set(self::CURSOR_KEY, null);
        }
    }

    /**
     * "https://t.me/name", "@name", "t.me/name" -> "name"; '' when it is no channel name.
     */
    public static function channelName(string $value): string
    {
        $value = trim($value);
        $value = (string) preg_replace('~^(https?://)?(t\.me|telegram\.me)/~i', '', $value);
        $value = ltrim(trim($value, "/ \t"), '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $value) === 1 ? $value : '';
    }

    /**
     * @return array{last_id: int|null, chat_id: int|null, channel: string|null, checked_at: string|null, error: string|null}
     */
    public static function cursor(): array
    {
        $saved = TelegramSetting::get(self::CURSOR_KEY);
        $saved = is_array($saved) ? $saved : [];

        return [
            'last_id' => isset($saved['last_id']) ? (int) $saved['last_id'] : null,
            'chat_id' => isset($saved['chat_id']) ? (int) $saved['chat_id'] : null,
            'channel' => isset($saved['channel']) ? (string) $saved['channel'] : null,
            'checked_at' => $saved['checked_at'] ?? null,
            'error' => $saved['error'] ?? null,
        ];
    }

    /**
     * One look at the channel. $key is the listener asking: only the sender
     * bot's own listener reads it.
     */
    public function poll(SimpleEventHandler $telegram, string $key): void
    {
        if (self::$running) {
            return;
        }

        $options = self::options();

        if (! $options['enabled'] || $this->settings->token() === null || $this->settings->notifyListener()?->key !== $key) {
            return;
        }

        self::$running = true;

        try {
            $this->read($telegram, $options);
        } catch (Throwable $e) {
            Log::warning('Sender bot relay: the channel was not read', ['channel' => $options['channel'], 'error' => $e->getMessage()]);
            $this->remember(['error' => mb_substr($e->getMessage(), 0, 255)]);
        } finally {
            self::$running = false;
        }
    }

    /**
     * What a request says: its code, the phone and the manager; null when
     * the message is no request (no phone in it).
     *
     * @return array{ref: string|null, phone: string, name: string|null}|null
     */
    public static function parse(string $text): ?array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn ($l) => $l !== ''));

        if ($lines === []) {
            return null;
        }

        $phone = null;
        $phoneAt = null;

        foreach ($lines as $i => $line) {
            if (preg_match('/(\+?\d[\d\s()\-]{7,}\d)/u', $line, $m) === 1 && (str_contains($line, '📞') || $phone === null)) {
                $digits = preg_replace('/\D+/', '', $m[1]) ?? '';

                if (strlen($digits) >= 9 && strlen($digits) <= 15) {
                    $phone = strlen($digits) === 9 ? '+998' . $digits : TelegramAccount::normalizePhone($digits);
                    $phoneAt = $i;
                }
            }
        }

        if ($phone === null) {
            return null;
        }

        /* The manager: the line after the phone, else the last one that is a name. */
        $name = null;

        foreach (array_slice($lines, $phoneAt + 1) as $line) {
            if (preg_match('/\d/', $line) !== 1 && preg_match('/\p{L}/u', $line) === 1) {
                $name = mb_substr(preg_replace('/\s+/u', ' ', $line) ?? $line, 0, 255);

                break;
            }
        }

        $ref = preg_match('/^([A-Z]{2,6}\d+)\b/u', $lines[0], $m) === 1 ? $m[1] : null;

        return ['ref' => $ref, 'phone' => $phone, 'name' => $name];
    }

    /**
     * @param array{enabled: bool, channel: string, times: int} $options
     */
    private function read(SimpleEventHandler $telegram, array $options): void
    {
        $peer = '@' . $options['channel'];
        $cursor = self::cursor();

        if ($cursor['channel'] !== $options['channel']) {
            $cursor = ['last_id' => null, 'chat_id' => null, 'channel' => $options['channel'], 'checked_at' => null, 'error' => null];
        }

        $page = (array) $telegram->messages->getHistory([
            'peer' => $peer,
            'offset_id' => 0,
            'offset_date' => 0,
            'add_offset' => 0,
            'limit' => self::PAGE,
            'max_id' => 0,
            'min_id' => (int) ($cursor['last_id'] ?? 0),
            'hash' => 0,
        ]);

        $messages = array_values(array_filter((array) ($page['messages'] ?? []), static fn ($m) => is_array($m) && isset($m['id'])));
        usort($messages, static fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

        if ($cursor['chat_id'] === null && $messages !== []) {
            $cursor['chat_id'] = self::chatId($messages[0]['peer_id'] ?? null);
        }

        /* The first look: only where the channel is now, nothing old is posted. */
        if ($cursor['last_id'] === null) {
            $last = $messages === [] ? 0 : (int) end($messages)['id'];
            $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $options['channel'], 'error' => null]);

            return;
        }

        $last = (int) $cursor['last_id'];

        foreach ($messages as $message) {
            $id = (int) $message['id'];

            if ($id <= $last) {
                continue;
            }

            $this->take($telegram, $message, (int) ($cursor['chat_id'] ?? 0), $options);
            $last = $id;

            /* Saved after each one: a restart halfway never posts a request twice. */
            $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $options['channel'], 'error' => null]);
        }

        $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $options['channel'], 'error' => null]);
    }

    /**
     * @param array<string, mixed> $message
     * @param array{enabled: bool, channel: string, times: int} $options
     */
    private function take(SimpleEventHandler $telegram, array $message, int $chatId, array $options): void
    {
        if (($message['_'] ?? 'message') !== 'message') {
            return;
        }

        $text = trim((string) ($message['message'] ?? ''));
        $request = $text === '' ? null : self::parse($text);

        if ($request === null) {
            return;
        }

        if ((int) ($message['date'] ?? 0) < now()->getTimestamp() - self::MAX_AGE) {
            Log::info('Sender bot relay: an old request passed by', ['id' => $message['id'], 'ref' => $request['ref']]);

            return;
        }

        $ref = $request['ref'] ?? ('msg' . $message['id']);

        if (TelegramSenderBotPost::query()->where('relay_ref', $ref)->where('created_at', '>=', now()->subHours(self::REPEAT_HOURS))->exists()) {
            return;
        }

        $author = $this->author($telegram, $request['phone'], $request['name']);
        $url = $author->url();
        $payload = self::withLink($text, $request['name'], $url !== null ? (string) $author->username : null);

        $post = TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => null,
            'source_chat_id' => $chatId,
            'source_message_id' => (int) $message['id'],
            'kind' => 'text',
            'text' => $payload['text'],
            'group_ids' => null,
            'payload' => $payload,
            'times' => $options['times'],
            'interval_minutes' => $options['times'] > 1 ? max(1, $this->settings->limits()['min_interval']) : 0,
            'sent_times' => 0,
            'next_at' => now(),
            'status' => TelegramSenderBotPost::STATUS_ACTIVE,
            'relay_ref' => $ref,
            'author_name' => $request['name'],
            'author_phone' => $request['phone'],
            'author_url' => $url,
        ]);

        $author->forceFill(['posts' => $author->posts + 1, 'last_post_at' => now()])->save();

        SenderBotHistory::add('relay_post', post: $post, data: array_filter([
            'ref' => $ref,
            'author' => $request['name'] ?? $request['phone'],
            'link' => $url,
        ], static fn ($v) => $v !== null));

        if ($url === null) {
            $this->tellAdmin($author, $post);
        }
    }

    /**
     * What goes into the groups: the request with the manager's link put
     * into the text itself, on its own line under the manager's name (else
     * under the phone, else at the end):
     *
     *   📞💬 +998933891467
     *   MUSAYEV ISMOIL DILSHOD O'G'LI
     *   ✍️ Telegram: @IsmoilincoTruck
     *
     * The green button stays too; a copied text keeps the link. No link: the
     * text as it is.
     *
     * @return array{kind: string, text: string, entities: list<array<string, mixed>>}
     */
    public static function withLink(string $text, ?string $name, ?string $username): array
    {
        $username = ltrim(trim((string) $username), '@');

        if ($username === '') {
            return ['kind' => 'text', 'text' => $text, 'entities' => []];
        }

        $lines = preg_split('/\R/u', $text) ?: [$text];
        $collapse = static fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
        $at = null;

        if ($name !== null && $name !== '') {
            foreach ($lines as $i => $line) {
                if ($collapse($line) !== '' && $collapse($line) === $collapse($name)) {
                    $at = $i;

                    break;
                }
            }
        }

        if ($at === null) {
            foreach ($lines as $i => $line) {
                if (str_contains($line, '📞')) {
                    $at = $i;

                    break;
                }
            }
        }

        $at ??= count($lines) - 1;

        $prefix = '✍️ Telegram: ';
        $mention = '@' . $username;
        $before = implode("\n", array_slice($lines, 0, $at + 1)) . "\n";
        $after = array_slice($lines, $at + 1);

        return [
            'kind' => 'text',
            'text' => $before . $prefix . $mention . ($after === [] ? '' : "\n" . implode("\n", $after)),
            'entities' => [[
                'type' => 'text_link',
                'offset' => self::units($before . $prefix),
                'length' => self::units($mention),
                'url' => 'https://t.me/' . $username,
            ]],
        ];
    }

    /** The length in UTF-16 units, as Telegram counts entity offsets. */
    private static function units(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * The manager by the phone, with the link looked up when it is not
     * known yet or is old.
     */
    private function author(SimpleEventHandler $telegram, string $phone, ?string $name): TelegramSenderBotRelayAuthor
    {
        $author = TelegramSenderBotRelayAuthor::query()->firstOrNew(['phone' => $phone]);

        if ($name !== null) {
            $author->name = $name;
        }

        $fresh = $author->exists && $author->checked_at !== null && (
            $author->status === TelegramSenderBotRelayAuthor::STATUS_FOUND
                ? $author->checked_at->gt(now()->subHours(self::FOUND_TTL_HOURS))
                : $author->checked_at->gt(now()->subMinutes(self::MISS_TTL_MINUTES))
        );

        if ($fresh) {
            $author->save();

            return $author;
        }

        $author->fill(['error' => null, 'checked_at' => now()]);

        $username = $this->fromCrm($name);
        $source = TelegramSenderBotRelayAuthor::SOURCE_CRM;

        if ($username === null) {
            $username = $this->fromResolved($phone);
            $source = TelegramSenderBotRelayAuthor::SOURCE_RESOLVED;
        }

        if ($username !== null) {
            $author->fill(['status' => TelegramSenderBotRelayAuthor::STATUS_FOUND, 'username' => $username, 'source' => $source])->save();

            return $author;
        }

        $this->fromTelegram($telegram, $author);
        $author->save();

        return $author;
    }

    /** The @username of our person by this name (operation_users), if any. */
    private function fromCrm(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $person = OperationUser::query()
            ->where('name_normalized', OperationUser::normalizeName($name))
            ->whereNotNull('telegram_username')
            ->where('telegram_username', '!=', '')
            ->first();

        return $person?->telegramUsername();
    }

    /** The @username the driver check found for this phone, if any. */
    private function fromResolved(string $phone): ?string
    {
        $username = TelegramResolvedPhone::query()
            ->where('phone_normalized', $phone)
            ->whereNotNull('telegram_username')
            ->where('telegram_username', '!=', '')
            ->latest('resolved_at')
            ->value('telegram_username');

        $username = ltrim(trim((string) $username), '@');

        return $username !== '' ? $username : null;
    }

    /** Telegram asked by the phone, from this listener's account. */
    private function fromTelegram(SimpleEventHandler $telegram, TelegramSenderBotRelayAuthor $author): void
    {
        $author->source = TelegramSenderBotRelayAuthor::SOURCE_TELEGRAM;

        try {
            $result = VendorNoticeShield::guard(
                'contacts.resolvePhone',
                static fn () => $telegram->contacts->resolvePhone(phone: $author->phone, floodWaitLimit: 0),
            );
        } catch (Throwable $e) {
            $rpc = self::rpcError($e)?->rpc;

            if ($rpc !== null && in_array($rpc, self::NOT_REGISTERED, true)) {
                $author->fill(['status' => TelegramSenderBotRelayAuthor::STATUS_NOT_ON_TELEGRAM, 'username' => null]);

                return;
            }

            Log::info('Sender bot relay: the phone was not resolved', ['phone' => $author->phone, 'error' => $e->getMessage()]);
            $author->fill(['status' => TelegramSenderBotRelayAuthor::STATUS_ERROR, 'error' => mb_substr($e->getMessage(), 0, 255)]);

            return;
        }

        $user = is_array($result) ? ($result['users'][0] ?? null) : null;

        if (! is_array($user) || ! isset($user['id'])) {
            $author->fill(['status' => TelegramSenderBotRelayAuthor::STATUS_NOT_ON_TELEGRAM, 'username' => null]);

            return;
        }

        $username = self::usernameOf($user);

        $author->fill([
            'telegram_user_id' => (int) $user['id'],
            'username' => $username,
            'status' => $username !== null ? TelegramSenderBotRelayAuthor::STATUS_FOUND : TelegramSenderBotRelayAuthor::STATUS_NO_USERNAME,
        ]);
    }

    /** The user's @username: the main one, else the first active collectible one. */
    private static function usernameOf(array $user): ?string
    {
        $username = trim((string) ($user['username'] ?? ''));

        if ($username !== '') {
            return $username;
        }

        foreach ((array) ($user['usernames'] ?? []) as $one) {
            if (is_array($one) && ! empty($one['active']) && trim((string) ($one['username'] ?? '')) !== '') {
                return trim((string) $one['username']);
            }
        }

        return null;
    }

    /**
     * The admin hears that a request went without the manager's link, so
     * they can ask the manager for a @username. Once a day per manager,
     * from the sender bot.
     */
    private function tellAdmin(TelegramSenderBotRelayAuthor $author, TelegramSenderBotPost $post): void
    {
        $admin = $this->settings->adminId();

        if ($admin === null || ($author->notified_at !== null && $author->notified_at->gt(now()->subHours(self::NOTIFY_HOURS)))) {
            return;
        }

        $why = match ($author->status) {
            TelegramSenderBotRelayAuthor::STATUS_NO_USERNAME => 'в Telegram он есть, но без @username - ссылки на него нет',
            TelegramSenderBotRelayAuthor::STATUS_NOT_ON_TELEGRAM => 'Telegram не находит аккаунт по этому номеру (нет или скрыт настройками)',
            default => 'не удалось проверить номер: ' . ($author->error ?? '—'),
        };

        $text = "📦 Груз {$post->relay_ref} ушёл в группы без ссылки на автора.\n\n"
            . '👤 ' . ($author->name ?? '—') . "\n"
            . '📞 ' . $author->phone . "\n"
            . '❗️ ' . $why . ".\n\n"
            . 'Попросите его поставить имя пользователя (Настройки → Имя пользователя) - следующие грузы уйдут уже со ссылкой.';

        /* From the sender bot itself, straight to the main admin - never from Shohruh's account. */
        $token = $this->settings->token();

        if ($token === null) {
            return;
        }

        try {
            (new BotApi($token))->call('sendMessage', [
                'chat_id' => $admin,
                'text' => $text,
                'link_preview_options' => ['is_disabled' => true],
            ]);

            $author->forceFill(['notified_at' => now()])->save();
        } catch (Throwable $e) {
            Log::warning('Sender bot relay: the admin was not told', ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $values */
    private function remember(array $values): void
    {
        $saved = TelegramSetting::get(self::CURSOR_KEY);
        $saved = is_array($saved) ? $saved : [];

        TelegramSetting::set(self::CURSOR_KEY, [...$saved, ...$values, 'checked_at' => now()->toIso8601String()]);
    }

    /** The channel's Bot API id from a message's peer (an id already, or peerChannel). */
    private static function chatId(mixed $peer): ?int
    {
        if (is_int($peer) || (is_string($peer) && preg_match('/^-?\d+$/', $peer) === 1)) {
            return (int) $peer;
        }

        if (is_array($peer) && isset($peer['channel_id'])) {
            return (int) ('-100' . (int) $peer['channel_id']);
        }

        return null;
    }

    private static function rpcError(Throwable $e): ?RPCErrorException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RPCErrorException) {
                return $current;
            }
        }

        return null;
    }
}
