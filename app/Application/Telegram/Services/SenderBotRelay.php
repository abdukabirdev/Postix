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
 * Run by Driver Check's process on Shohruh's account (subscribed to the
 * channel): on each new post of it, which comes as an update, and every
 * 5 min to catch up - whatever listeners are on (the owner, 12-02 - it was the sender bot's listener,
 * and the channel went unread once none was on): the channel is read from the last request seen on (the first run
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
 * found older than MAX_AGE (Driver Check was down) is passed by.
 *
 * Each request goes `times` rounds `interval` minutes apart (the owner,
 * 12-02: 5 times, every hour). With the CRM's login in .env it goes every
 * `interval` minutes for as long as the CRM calls it actual, and is
 * stopped once it is not, its copies left in the groups (SenderBotCrm, the
 * owner, 12-10, 12-14); a
 * request of the test channel still goes `times` rounds. Its manager, when they are in the bot,
 * gets its card there and may stop it (SenderBotCargo); one who turned
 * their cargo off finds it waiting paused.
 */
final class SenderBotRelay
{
    public const SETTINGS_KEY = 'sender_bot.relay';

    public const CURSOR_KEY = 'sender_bot.relay_cursor';

    /** Where the test channel was read up to (see "test_channel"). */
    public const TEST_CURSOR_KEY = 'sender_bot.relay_test_cursor';

    public const DEFAULTS = [
        'enabled' => true,
        'channel' => 'egsgrouplogisticsrequest',
        /*
         * A second channel read the same way, for the owner's own test
         * requests imitating the real one (12-03); '' = none. Its requests
         * go like any other, only a code seen before is posted again.
         */
        'test_channel' => '',
        'times' => 5,
        'interval' => 60,
        /* "4 times in the next 4 hours": the manager's button under a request. */
        'quick_times' => 4,
        'quick_interval' => 60,
        /* The manager in the bot hears of each new and finished request of theirs. */
        'notify_authors' => true,
    ];

    public const MAX_TIMES = 20;

    public const MAX_INTERVAL = 1440;

    /** A request older than this is not posted any more, seconds. */
    private const MAX_AGE = 7200;

    /** The "✍️ Telegram: @username" line in a request (false since 12-07: buttons only, no links in the text). */
    private const TEXT_LINE = false;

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

    /** A new post came while a look was under way: look once more. */
    private static bool $again = false;

    public function __construct(
        private readonly SenderBotSettings $settings,
        private readonly SenderBotCargo $cargo,
    ) {}

    /**
     * @return array{enabled: bool, channel: string, test_channel: string, times: int, interval: int, quick_times: int, quick_interval: int, notify_authors: bool}
     */
    public static function options(): array
    {
        $saved = TelegramSetting::get(self::SETTINGS_KEY);
        $saved = is_array($saved) ? $saved : [];

        $channel = self::channelName((string) ($saved['channel'] ?? ''));
        $number = static fn (string $key, int $max): int => max(1, min($max, (int) ($saved[$key] ?? self::DEFAULTS[$key])));

        return [
            'enabled' => filter_var($saved['enabled'] ?? self::DEFAULTS['enabled'], FILTER_VALIDATE_BOOLEAN),
            'channel' => $channel !== '' ? $channel : self::DEFAULTS['channel'],
            'test_channel' => self::channelName((string) ($saved['test_channel'] ?? '')),
            'times' => $number('times', self::MAX_TIMES),
            'interval' => $number('interval', self::MAX_INTERVAL),
            'quick_times' => $number('quick_times', self::MAX_TIMES),
            'quick_interval' => $number('quick_interval', self::MAX_INTERVAL),
            'notify_authors' => filter_var($saved['notify_authors'] ?? self::DEFAULTS['notify_authors'], FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * The panel's card. What $more does not give keeps its saved value.
     *
     * @param array{interval?: int|null, quick_times?: int|null, quick_interval?: int|null, notify_authors?: bool|null, test_channel?: string|null} $more
     */
    public static function save(bool $enabled, ?string $channel, int $times, array $more = []): void
    {
        $current = self::options();
        $before = $current['channel'];
        $testBefore = $current['test_channel'];
        $channel = self::channelName((string) $channel);
        $more = array_filter($more, static fn ($v) => $v !== null);

        TelegramSetting::set(self::SETTINGS_KEY, [
            'enabled' => $enabled,
            'channel' => $channel !== '' ? $channel : self::DEFAULTS['channel'],
            'times' => max(1, min(self::MAX_TIMES, $times)),
            'interval' => max(1, min(self::MAX_INTERVAL, (int) ($more['interval'] ?? $current['interval']))),
            'quick_times' => max(1, min(self::MAX_TIMES, (int) ($more['quick_times'] ?? $current['quick_times']))),
            'quick_interval' => max(1, min(self::MAX_INTERVAL, (int) ($more['quick_interval'] ?? $current['quick_interval']))),
            'notify_authors' => (bool) ($more['notify_authors'] ?? $current['notify_authors']),
            'test_channel' => self::channelName((string) ($more['test_channel'] ?? $current['test_channel'])),
        ]);

        /* Another channel: read from its newest request on, not from the old one's number. */
        if (self::options()['channel'] !== $before) {
            TelegramSetting::set(self::CURSOR_KEY, null);
        }

        if (self::options()['test_channel'] !== $testBefore) {
            TelegramSetting::set(self::TEST_CURSOR_KEY, null);
        }
    }

    /**
     * "https://t.me/name", "@name", "t.me/name" -> "name"; '' when it is no channel name.
     *
     * A private channel has no name (the owner, 12-03: the test channel went
     * private and its link died), so its ID is taken too: "-1001234567890",
     * "1234567890" (the channel's own number, as in its post links) or a
     * post link "https://t.me/c/1234567890/15" -> "-1001234567890".
     */
    public static function channelName(string $value): string
    {
        $value = trim($value);

        if (preg_match('~^(?:https?://)?(?:t\.me|telegram\.me)/c/(\d{5,15})(?:[/?#].*)?$~i', $value, $m) === 1) {
            return '-100' . $m[1];
        }

        if (preg_match('/^-?\d{5,20}$/', $value) === 1) {
            return str_starts_with($value, '-') ? $value : '-100' . $value;
        }

        $value = (string) preg_replace('~^(https?://)?(t\.me|telegram\.me)/~i', '', $value);
        $value = ltrim(trim($value, "/ \t"), '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $value) === 1 ? $value : '';
    }

    /** The channel is given by its ID (a private one), not by its @username. */
    public static function isChannelId(string $channel): bool
    {
        return preg_match('/^-\d+$/', $channel) === 1;
    }

    /**
     * @return array{last_id: int|null, chat_id: int|null, channel: string|null, checked_at: string|null, error: string|null}
     */
    public static function cursor(bool $test = false): array
    {
        $saved = TelegramSetting::get($test ? self::TEST_CURSOR_KEY : self::CURSOR_KEY);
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
     * One look at the channel, on Driver Check's session (Shohruh's account):
     * on each new post of it (an update) and every few minutes. A post that
     * comes while a look is under way makes one more look right after it.
     */
    public function poll(SimpleEventHandler $telegram): void
    {
        if (self::$running) {
            self::$again = true;

            return;
        }

        $options = self::options();

        if (! $options['enabled'] || $this->settings->token() === null) {
            return;
        }

        self::$running = true;

        try {
            do {
                self::$again = false;
                $this->readSafely($telegram, $options, false);

                if ($options['test_channel'] !== '' && $options['test_channel'] !== $options['channel']) {
                    $this->readSafely($telegram, $options, true);
                }
            } while (self::$again);
        } finally {
            self::$running = false;
            self::$again = false;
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
     * One channel read; its failure is kept on its own cursor and the other
     * channel is still read.
     *
     * @param array<string, mixed> $options
     */
    private function readSafely(SimpleEventHandler $telegram, array $options, bool $test): void
    {
        try {
            $this->read($telegram, $options, $test);
        } catch (Throwable $e) {
            $channel = $test ? $options['test_channel'] : $options['channel'];
            Log::warning('Sender bot relay: the channel was not read', ['channel' => $channel, 'error' => $e->getMessage()]);
            $this->remember(['error' => mb_substr($e->getMessage(), 0, 255)], $test);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function read(SimpleEventHandler $telegram, array $options, bool $test = false): void
    {
        $channel = $test ? $options['test_channel'] : $options['channel'];
        $cursor = self::cursor($test);

        if ($cursor['channel'] !== $channel) {
            $cursor = ['last_id' => null, 'chat_id' => null, 'channel' => $channel, 'checked_at' => null, 'error' => null];
        }

        if ($cursor['chat_id'] === null && self::isChannelId($channel)) {
            $cursor['chat_id'] = (int) $channel;
        }

        $page = $this->history($telegram, $channel, $cursor['chat_id'], (int) ($cursor['last_id'] ?? 0));

        $messages = array_values(array_filter((array) ($page['messages'] ?? []), static fn ($m) => is_array($m) && isset($m['id'])));
        usort($messages, static fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

        if ($cursor['chat_id'] === null && $messages !== []) {
            $cursor['chat_id'] = self::chatId($messages[0]['peer_id'] ?? null);
        }

        /* The first look: only where the channel is now, nothing old is posted. */
        if ($cursor['last_id'] === null) {
            $last = $messages === [] ? 0 : (int) end($messages)['id'];
            $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $channel, 'error' => null], $test);

            return;
        }

        $last = (int) $cursor['last_id'];

        foreach ($messages as $message) {
            $id = (int) $message['id'];

            if ($id <= $last) {
                continue;
            }

            $this->take($telegram, $message, (int) ($cursor['chat_id'] ?? 0), $options, $test);
            $last = $id;

            /* Saved after each one: a restart halfway never posts a request twice. */
            $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $channel, 'error' => null], $test);
        }

        $this->remember(['last_id' => $last, 'chat_id' => $cursor['chat_id'], 'channel' => $channel, 'error' => null], $test);
    }

    /**
     * The channel's posts after $minId. By its ID when it is known - an ID
     * never changes, and a channel made private loses its @username (the
     * owner, 12-03) - else, or when the ID did not work, by the @username.
     *
     * @return array<string, mixed>
     */
    private function history(SimpleEventHandler $telegram, string $channel, ?int $chatId, int $minId): array
    {
        $query = static fn (int|string $peer): array => (array) $telegram->messages->getHistory([
            'peer' => $peer,
            'offset_id' => 0,
            'offset_date' => 0,
            'add_offset' => 0,
            'limit' => self::PAGE,
            'max_id' => 0,
            'min_id' => $minId,
            'hash' => 0,
        ]);

        if (self::isChannelId($channel)) {
            return $query((int) $channel);
        }

        if ($chatId !== null) {
            try {
                return $query($chatId);
            } catch (Throwable $e) {
                Log::info('Sender bot relay: the channel was not read by its ID, trying its @username', ['channel' => $channel, 'chat_id' => $chatId, 'error' => $e->getMessage()]);
            }
        }

        return $query('@' . $channel);
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $options
     */
    private function take(SimpleEventHandler $telegram, array $message, int $chatId, array $options, bool $test = false): void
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

        /* A test request may use a code again: the owner repeats the same test. */
        if (! $test && TelegramSenderBotPost::query()->where('relay_ref', $ref)->where('created_at', '>=', now()->subHours(self::REPEAT_HOURS))->exists()) {
            return;
        }

        /* Still going (under the CRM a request may go for days): not a second time. */
        if (! $test && TelegramSenderBotPost::query()->where('relay_ref', $ref)->whereIn('status', TelegramSenderBotPost::OPEN)->exists()) {
            return;
        }

        $untilCrm = ! $test && SenderBotCrm::knowsNumber($request['ref'] ?? null);

        $author = $this->author($telegram, $request['phone'], $request['name']);
        $url = $author->url();
        $payload = self::withLink($text, $request['name'], $url !== null ? (string) $author->username : null);
        $operatorId = $this->operatorId($request['name'], $author);

        /* A manager of it in the bot turned their cargo off: it waits for them, paused. */
        $held = $this->cargo->ownersOf($author->telegram_user_id, $operatorId, $url)->contains(fn ($owner) => (bool) $owner->cargo_off);

        $post = TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => null,
            'source_chat_id' => $chatId,
            'source_message_id' => (int) $message['id'],
            'kind' => 'text',
            'text' => $payload['text'],
            'group_ids' => null,
            'payload' => $payload,
            'times' => $options['times'],
            'interval_minutes' => $untilCrm || $options['times'] > 1 ? $options['interval'] : 0,
            'sent_times' => 0,
            'next_at' => now(),
            'status' => $held ? TelegramSenderBotPost::STATUS_PAUSED : TelegramSenderBotPost::STATUS_ACTIVE,
            'paused_at' => $held ? now() : null,
            'relay_ref' => $ref,
            'until_crm' => $untilCrm,
            'author_name' => $request['name'],
            'author_phone' => $request['phone'],
            'author_url' => $url,
            'author_operation_user_id' => $operatorId,
            'author_telegram_id' => $author->telegram_user_id,
        ]);

        $author->forceFill(['posts' => $author->posts + 1, 'last_post_at' => now()])->save();

        SenderBotHistory::add('relay_post', post: $post, data: array_filter([
            'ref' => $ref,
            'author' => $request['name'] ?? $request['phone'],
            'link' => $url,
            'held' => $held ? true : null,
        ], static fn ($v) => $v !== null));

        if ($url === null) {
            $this->tellAdmin($author, $post);
        }

        $this->cargo->announce($post);
    }

    /**
     * Our person (operation_users) the request is of: by the name in it,
     * else by the manager's Telegram id or @username found.
     */
    private function operatorId(?string $name, TelegramSenderBotRelayAuthor $author): ?int
    {
        if ($name !== null && trim($name) !== '') {
            $id = OperationUser::query()->where('name_normalized', OperationUser::normalizeName($name))->value('id');

            if ($id !== null) {
                return (int) $id;
            }
        }

        if ($author->telegram_user_id === null && ($author->username === null || $author->username === '')) {
            return null;
        }

        return $this->cargo->operatorOf((int) $author->telegram_user_id, $author->username)?->id;
    }

    /**
     * What goes into the groups: the request as it is when the manager's
     * name is in it - no link on the name (the owner, 12-03, it was one
     * since 12-02); the green button under the post leads to them.
     *
     * The name not found in the text: a "✍️ Telegram: @username" line
     * under the phone (else at the end) - only while TEXT_LINE is on
     * (off since 12-07: buttons only, no links in the text). No link: the
     * text as it is.
     *
     * @return array{kind: string, text: string, entities: list<array<string, mixed>>}
     */
    public static function withLink(string $text, ?string $name, ?string $username): array
    {
        $username = ltrim(trim((string) $username), '@');

        if ($username === '' || ! self::TEXT_LINE) {
            return ['kind' => 'text', 'text' => $text, 'entities' => []];
        }

        $url = SenderBotLinks::site('https://t.me/' . $username, 'a');
        $lines = preg_split('/\R/u', $text) ?: [$text];
        $collapse = static fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line) ?? $line);

        if ($name !== null && $collapse($name) !== '') {
            foreach ($lines as $line) {
                /* The name stays plain text, no link on it (the owner, 12-03); the green button leads to them. */
                if ($collapse($line) === $collapse($name)) {
                    return ['kind' => 'text', 'text' => implode("\n", $lines), 'entities' => []];
                }
            }
        }

        $at = null;

        foreach ($lines as $i => $line) {
            if (str_contains($line, '📞')) {
                $at = $i;

                break;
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
                'url' => $url,
            ]],
        ];
    }

    /**
     * A kept request (queued while the manager's name was a link) with the
     * link taken off the name: the rounds still to go leave without it.
     *
     * @template T of array|null
     *
     * @param T $payload
     *
     * @return T
     */
    public static function unlinkName(?array $payload, ?string $name): ?array
    {
        $collapse = static fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line) ?? $line);

        if ($payload === null || $name === null || $collapse($name) === '' || ! is_array($payload['entities'] ?? null)) {
            return $payload;
        }

        $utf16 = (string) mb_convert_encoding((string) ($payload['text'] ?? ''), 'UTF-16LE', 'UTF-8');

        $payload['entities'] = array_values(array_filter($payload['entities'], static function (mixed $entity) use ($utf16, $collapse, $name): bool {
            if (! is_array($entity) || ($entity['type'] ?? null) !== 'text_link') {
                return true;
            }

            $part = (string) mb_convert_encoding(substr($utf16, (int) ($entity['offset'] ?? 0) * 2, (int) ($entity['length'] ?? 0) * 2), 'UTF-8', 'UTF-16LE');

            return $collapse($part) !== $collapse($name);
        }));

        return $payload;
    }

    /**
     * A kept request without any link in its text (queued before 12-07):
     * the "✍️ Telegram: @username" line and every text link are taken off,
     * the green button still leads to the manager.
     *
     * @template T of array|null
     *
     * @param T $payload
     *
     * @return T
     */
    public static function withoutLinks(?array $payload): ?array
    {
        if ($payload === null || self::TEXT_LINE) {
            return $payload;
        }

        $text = (string) ($payload['text'] ?? '');
        $plain = preg_replace('/\R✍️ Telegram: @\S*/u', '', $text) ?? $text;
        $entities = is_array($payload['entities'] ?? null) ? $payload['entities'] : [];

        /* The line gone: the offsets after it are off, so the request's own entities go too (it had none but the link). */
        $payload['entities'] = $plain !== $text ? [] : array_values(array_filter(
            $entities,
            static fn (mixed $entity): bool => ! is_array($entity) || ($entity['type'] ?? null) !== 'text_link',
        ));
        $payload['text'] = $plain;

        return $payload;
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
    private function remember(array $values, bool $test = false): void
    {
        $key = $test ? self::TEST_CURSOR_KEY : self::CURSOR_KEY;
        $saved = TelegramSetting::get($key);
        $saved = is_array($saved) ? $saved : [];

        TelegramSetting::set($key, [...$saved, ...$values, 'checked_at' => now()->toIso8601String()]);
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
