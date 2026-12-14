<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the profile bot tells the profile's owner, in their private chat
 * with the bot:
 *
 *   - a message deleted in one of their chats: who it was from and what it
 *     said - the text, the photo, the voice... sent again by its file_id
 *     (the owner, 12-14);
 *   - the bot added to their profile: a greeting, so they know where the
 *     notices come;
 *   - /start in the bot: whether their profile is connected, and how.
 *
 * Runs after the webhook has answered (Telegram and izicrm do not wait for
 * it); a notice Telegram could not take is tried again by
 * telegram:security-bot-notices, at most TRIES times, for a day.
 */
final class SecurityBotNotifier
{
    public const TRIES = 3;

    /** A text message's room, a little under Telegram's 4096. */
    private const TEXT_LIMIT = 3800;

    /** A caption's room, a little under Telegram's 1024. */
    private const CAPTION_LIMIT = 1000;

    /** Files sent again of one deletion; the rest only counted (a whole chat cleared). */
    private const MEDIA_LIMIT = 10;

    /** Media sent again with the words under them: kind => [method, field]. */
    private const CAPTIONED = [
        'photo' => ['sendPhoto', 'photo'],
        'video' => ['sendVideo', 'video'],
        'animation' => ['sendAnimation', 'animation'],
        'document' => ['sendDocument', 'document'],
        'audio' => ['sendAudio', 'audio'],
        'voice' => ['sendVoice', 'voice'],
    ];

    /** Media Telegram sends without a caption: the words go just before. */
    private const BARE = [
        'sticker' => ['sendSticker', 'sticker'],
        'video_note' => ['sendVideoNote', 'video_note'],
    ];

    public function __construct(private readonly SecurityBotSettings $settings) {}

    /** What the owner is told of an update just kept; never throws. */
    public function handle(TelegramSecurityBotUpdate $row): void
    {
        try {
            match (true) {
                $row->type === TelegramSecurityBotUpdate::BUSINESS_DELETED => $this->deletion($row),
                $row->type === TelegramSecurityBotUpdate::BUSINESS_CONNECTION => $this->welcome($row),
                $row->type === 'message' && self::isStart($row) => $this->start($row),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('Security bot notice failed', ['update_id' => $row->update_id, 'type' => $row->type, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The deletions whose notice did not go (Telegram unreachable, or the
     * run after the webhook never came), again.
     *
     * @return int how many were settled now
     */
    public function retry(): int
    {
        $rows = TelegramSecurityBotUpdate::query()
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
            ->whereNull('notice')
            ->where('notify_tries', '<', self::TRIES)
            ->where('created_at', '>=', now()->subDay())
            /* A fresh one untried is still being sent after the webhook. */
            ->where(fn ($q) => $q->where('notify_tries', '>', 0)->orWhere('created_at', '<', now()->subMinutes(2)))
            ->orderBy('id')
            ->limit(50)
            ->get();

        $settled = 0;

        foreach ($rows as $row) {
            try {
                $this->deletion($row);
            } catch (Throwable $e) {
                Log::error('Security bot notice failed', ['update_id' => $row->update_id, 'type' => $row->type, 'error' => $e->getMessage()]);
            }

            if ($row->fresh()?->notice !== null) {
                $settled++;
            }
        }

        return $settled;
    }

    /**
     * A deletion: the messages it took away, as the base has them, to the
     * owner. One message: one notice; several: a head and then each one.
     */
    public function deletion(TelegramSecurityBotUpdate $row): void
    {
        $tries = $row->notify_tries;

        /* Taken by this run only: the one after the webhook and the retry never send it twice. */
        $claimed = TelegramSecurityBotUpdate::query()
            ->whereKey($row->id)
            ->whereNull('notice')
            ->where('notify_tries', $tries)
            ->update(['notify_tries' => $tries + 1]);

        if ($claimed === 0) {
            return;
        }

        $tries++;
        $options = $this->settings->options();

        if (! $options['deleted']) {
            $this->settle($row, TelegramSecurityBotUpdate::NOTICE_OFF);

            return;
        }

        $api = $this->settings->api();
        $connection = $row->connection_id !== null
            ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first()
            : null;

        if ($api === null || $connection === null) {
            $this->failed($row, $tries, $api === null ? 'no bot' : 'no profile', false);

            return;
        }

        $ids = SecurityBotService::deletedIds((array) ($row->payload[TelegramSecurityBotUpdate::BUSINESS_DELETED] ?? []));
        $messages = $this->messages($row, $ids);
        $unknown = count($ids) - count($messages);
        $shown = array_values(array_filter($messages, static fn (array $m) => $m['row']->outgoing !== true || $options['own']));

        if ($shown === [] && $unknown <= 0) {
            $this->settle($row, TelegramSecurityBotUpdate::NOTICE_OWN);

            return;
        }

        $locale = $connection->locale();
        $who = $this->who($row);

        try {
            $this->send($api, $connection->ownerChat(), $locale, $who, $shown, max(0, $unknown));
        } catch (BotApiError $e) {
            $this->failed($row, $tries, $e->reason(), $e->transient);

            if ($e->getCode() === 403) {
                $connection->forceFill(['welcome_error' => mb_substr($e->reason(), 0, 255)])->save();
            }

            return;
        }

        $this->settle($row, TelegramSecurityBotUpdate::NOTICE_SENT);

        if ($connection->welcomed_at === null || $connection->welcome_error !== null) {
            $connection->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
        }
    }

    /**
     * The deleted messages the base has, oldest first: each as its last
     * version (an edit wins), and whether it was edited.
     *
     * @param list<int> $ids
     *
     * @return list<array{row: TelegramSecurityBotUpdate, edited: bool}>
     */
    private function messages(TelegramSecurityBotUpdate $deletion, array $ids): array
    {
        if ($ids === [] || $deletion->chat_id === null) {
            return [];
        }

        $found = [];

        $rows = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $deletion->connection_id)
            ->where('chat_id', $deletion->chat_id)
            ->whereIn('message_id', $ids)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->orderBy('id')
            ->get();

        foreach ($rows as $message) {
            $edited = isset($found[$message->message_id]) || $message->type === TelegramSecurityBotUpdate::BUSINESS_EDITED;
            $found[$message->message_id] = ['row' => $message, 'edited' => $edited];
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * @param list<array{row: TelegramSecurityBotUpdate, edited: bool}> $shown
     *
     * @throws BotApiError when a notice could not go at all
     */
    private function send(BotApi $api, int $chat, string $locale, string $who, array $shown, int $unknown): void
    {
        if (count($shown) === 1 && $unknown === 0) {
            $head = __('security_bot.deleted_one', ['who' => $who], $locale) . "\n" . $this->label($shown[0], $locale, null);
            $this->item($api, $chat, $locale, $head, $shown[0]);

            return;
        }

        $head = [__('security_bot.deleted_many', ['count' => count($shown) + $unknown, 'who' => $who], $locale)];

        if ($unknown > 0) {
            $head[] = __('security_bot.unknown', ['count' => $unknown], $locale);
        }

        $this->text($api, $chat, implode("\n", $head));

        $buffer = '';
        $files = 0;
        $skipped = 0;

        foreach ($shown as $n => $message) {
            $label = $this->label($message, $locale, $n + 1);

            if (self::isText($message['row'])) {
                foreach (self::pieces(self::words($message['row']), self::TEXT_LIMIT - 200) as $piece) {
                    $part = $label . "\n" . self::quote($piece);

                    if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($part) > self::TEXT_LIMIT) {
                        $this->text($api, $chat, $buffer);
                        $buffer = '';
                    }

                    $buffer .= ($buffer === '' ? '' : "\n\n") . $part;
                }

                continue;
            }

            /* The words so far first, so the order stays the chat's own. */
            if ($buffer !== '') {
                $this->text($api, $chat, $buffer);
                $buffer = '';
            }

            if ($files >= self::MEDIA_LIMIT) {
                $skipped++;

                continue;
            }

            $this->item($api, $chat, $locale, $label, $message);
            $files++;
        }

        if ($buffer !== '') {
            $this->text($api, $chat, $buffer);
        }

        if ($skipped > 0) {
            $this->text($api, $chat, __('security_bot.more_files', ['count' => $skipped], $locale));
        }
    }

    /**
     * One message under $head: the text in a quote, a file sent again by
     * its file_id with the words under it.
     *
     * @param array{row: TelegramSecurityBotUpdate, edited: bool} $message
     *
     * @throws BotApiError
     */
    private function item(BotApi $api, int $chat, string $locale, string $head, array $message): void
    {
        $row = $message['row'];
        $body = (array) ($row->payload[$row->type] ?? []);
        $words = self::words($row);
        $kind = (string) $row->kind;

        if (self::isText($row)) {
            $pieces = self::pieces($words, self::TEXT_LIMIT - mb_strlen($head) - 50);

            foreach ($pieces as $i => $piece) {
                $this->text($api, $chat, ($i === 0 ? $head . "\n" : '') . self::quote($piece));
            }

            return;
        }

        if (isset(self::CAPTIONED[$kind])) {
            [$method, $field] = self::CAPTIONED[$kind];
            $room = self::CAPTION_LIMIT - mb_strlen($head) - 40;
            $caption = $head . ($words !== '' ? "\n" . self::quote(self::cut($words, max(0, $room))) : '');

            try {
                $this->call($api, $method, ['chat_id' => $chat, $field => self::fileId($body, $kind), 'caption' => $caption, 'parse_mode' => 'HTML']);
            } catch (BotApiError $e) {
                if ($e->transient) {
                    throw $e;
                }

                $this->notForwarded($api, $chat, $locale, $head, $kind, $e, $words);

                return;
            }

            /* A long caption: the rest of the words after the file. */
            if (mb_strlen($words) > $room && $room > 0) {
                foreach (self::pieces(mb_substr($words, $room), self::TEXT_LIMIT) as $piece) {
                    $this->text($api, $chat, self::quote($piece));
                }
            }

            return;
        }

        $this->text($api, $chat, $head . ($words !== '' ? "\n" . self::quote(self::cut($words, self::TEXT_LIMIT - mb_strlen($head) - 50)) : self::described($body, $kind, $locale)));

        try {
            match (true) {
                isset(self::BARE[$kind]) => $this->call($api, self::BARE[$kind][0], ['chat_id' => $chat, self::BARE[$kind][1] => self::fileId($body, $kind)]),
                $kind === 'contact' => $this->call($api, 'sendContact', array_filter([
                    'chat_id' => $chat,
                    'phone_number' => (string) ($body['contact']['phone_number'] ?? ''),
                    'first_name' => (string) ($body['contact']['first_name'] ?? '?'),
                    'last_name' => $body['contact']['last_name'] ?? null,
                ], static fn ($value) => $value !== null)),
                $kind === 'venue' => $this->call($api, 'sendVenue', [
                    'chat_id' => $chat,
                    'latitude' => $body['venue']['location']['latitude'] ?? 0,
                    'longitude' => $body['venue']['location']['longitude'] ?? 0,
                    'title' => (string) ($body['venue']['title'] ?? '?'),
                    'address' => (string) ($body['venue']['address'] ?? ''),
                ]),
                $kind === 'location' => $this->call($api, 'sendLocation', [
                    'chat_id' => $chat,
                    'latitude' => $body['location']['latitude'] ?? 0,
                    'longitude' => $body['location']['longitude'] ?? 0,
                ]),
                default => null,
            };
        } catch (BotApiError $e) {
            if ($e->transient) {
                throw $e;
            }

            $this->notForwarded($api, $chat, $locale, null, $kind, $e, '');
        }
    }

    /** A file Telegram would not take (the owner forbids voices, say): said in words. */
    private function notForwarded(BotApi $api, int $chat, string $locale, ?string $head, string $kind, BotApiError $e, string $words): void
    {
        $line = __('security_bot.not_forwarded', [
            'kind' => __('security_bot.kinds.' . $kind, [], $locale),
            'reason' => e($e->reason()),
        ], $locale);

        $this->text($api, $chat, implode("\n", array_filter([
            $head,
            $line,
            $words !== '' ? self::quote(self::cut($words, self::TEXT_LIMIT - 400)) : null,
        ])));
    }

    /** A message's line: its number in the list, when it was written, edited or the owner's own. */
    private function label(array $message, string $locale, ?int $number): string
    {
        $row = $message['row'];
        $date = (int) ($row->payload[$row->type]['date'] ?? 0);
        $time = $date > 0
            ? Carbon::createFromTimestamp($date)->timezone(config('app.timezone'))->format('d.m.Y H:i')
            : $row->created_at?->timezone(config('app.timezone'))->format('d.m.Y H:i');

        $parts = array_filter([
            $number !== null ? '<b>' . $number . '.</b>' : null,
            '🕓 ' . __('security_bot.written', ['time' => $time ?? '?'], $locale),
            $message['edited'] ? __('security_bot.edited', [], $locale) : null,
            $row->outgoing === true ? __('security_bot.own', [], $locale) : null,
        ]);

        return implode(' · ', $parts);
    }

    /** The other side of the chat: name, @username, id. */
    private function who(TelegramSecurityBotUpdate $deletion): string
    {
        $chat = (array) ($deletion->payload[TelegramSecurityBotUpdate::BUSINESS_DELETED]['chat'] ?? []);
        $name = $deletion->chat_name ?? ('ID ' . ($deletion->chat_id ?? '?'));

        return implode(' ', array_filter([
            '<b>' . e($name) . '</b>',
            isset($chat['username']) ? '@' . e((string) $chat['username']) : null,
            $deletion->chat_id !== null ? '(ID ' . $deletion->chat_id . ')' : null,
        ]));
    }

    /** The greeting when the bot is added to a profile: the owner learns where the notices come. */
    private function welcome(TelegramSecurityBotUpdate $row): void
    {
        $connection = $row->connection_id !== null
            ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first()
            : null;

        if ($connection === null || ! $connection->is_enabled || $connection->welcomed_at !== null) {
            return;
        }

        $api = $this->settings->api();

        if ($api === null) {
            return;
        }

        try {
            $this->text($api, $connection->ownerChat(), __('security_bot.welcome', [], $connection->locale()));
            $connection->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
        } catch (BotApiError $e) {
            $connection->forceFill(['welcome_error' => mb_substr($e->reason(), 0, 255)])->save();
        }
    }

    /** /start in the bot: connected or not, and how. */
    private function start(TelegramSecurityBotUpdate $row): void
    {
        $api = $this->settings->api();

        if ($api === null || $row->chat_id === null) {
            return;
        }

        $connection = $row->from_id !== null
            ? TelegramSecurityBotConnection::query()->where('user_id', $row->from_id)->where('is_enabled', true)->latest('id')->first()
            : null;

        $from = (array) ($row->payload['message']['from'] ?? []);
        $locale = $connection?->locale() ?? (str_starts_with(strtolower((string) ($from['language_code'] ?? '')), 'uz') ? 'uz' : 'ru');
        $username = $this->settings->current()['bot']['username'] ?? '';

        try {
            $this->text($api, $row->chat_id, $connection !== null
                ? __('security_bot.start_on', [], $locale)
                : __('security_bot.start_off', ['bot' => $username !== '' ? '@' . $username : ''], $locale));
        } catch (BotApiError) {
            return;
        }

        $connection?->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
    }

    private function settle(TelegramSecurityBotUpdate $row, string $notice): void
    {
        TelegramSecurityBotUpdate::query()->whereKey($row->id)->update([
            'notice' => $notice,
            'notified_at' => now(),
            'notify_error' => null,
        ]);
    }

    /** Not sent: tried again later when Telegram may take it then, else given up. */
    private function failed(TelegramSecurityBotUpdate $row, int $tries, string $reason, bool $again): void
    {
        $over = ! $again || $tries >= self::TRIES;

        TelegramSecurityBotUpdate::query()->whereKey($row->id)->update([
            'notice' => $over ? TelegramSecurityBotUpdate::NOTICE_FAILED : null,
            'notified_at' => $over ? now() : null,
            'notify_error' => mb_substr($reason, 0, 255),
        ]);

        Log::warning('Security bot notice not sent', ['update_id' => $row->update_id, 'tries' => $tries, 'error' => $reason, 'again' => ! $over]);
    }

    /** @throws BotApiError */
    private function text(BotApi $api, int $chat, string $html): void
    {
        $this->call($api, 'sendMessage', [
            'chat_id' => $chat,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    /**
     * One call, with a breath between two (one chat takes about a message
     * a second).
     *
     * @throws BotApiError
     */
    private function call(BotApi $api, string $method, array $params): void
    {
        static $last = 0.0;

        $gap = (int) config('services.telegram.security_bot_gap_ms', 350) / 1000;
        $wait = $last + $gap - microtime(true);

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }

        try {
            $api->call($method, $params);
        } finally {
            $last = microtime(true);
        }
    }

    private static function isStart(TelegramSecurityBotUpdate $row): bool
    {
        return str_starts_with(trim((string) $row->text), '/start')
            && ($row->payload['message']['chat']['type'] ?? null) === 'private';
    }

    /** Only words to show (a text, or nothing that could be sent again). */
    private static function isText(TelegramSecurityBotUpdate $row): bool
    {
        return in_array($row->kind, ['text', null], true);
    }

    /** The whole text or caption of a message (the row keeps only the start of a long one). */
    private static function words(TelegramSecurityBotUpdate $row): string
    {
        $body = (array) ($row->payload[$row->type] ?? []);

        return trim((string) ($body['text'] ?? $body['caption'] ?? $row->text ?? ''));
    }

    private static function fileId(array $body, string $kind): string
    {
        if ($kind === 'photo') {
            $sizes = is_array($body['photo'] ?? null) ? $body['photo'] : [];

            return (string) (end($sizes)['file_id'] ?? '');
        }

        return (string) ($body[$kind]['file_id'] ?? '');
    }

    /** What a message without words or a file to send again was. */
    private static function described(array $body, string $kind, string $locale): string
    {
        $line = match ($kind) {
            'poll' => __('security_bot.poll', ['question' => e((string) ($body['poll']['question'] ?? ''))], $locale),
            'dice' => (string) ($body['dice']['emoji'] ?? '🎲') . ' ' . (int) ($body['dice']['value'] ?? 0),
            'contact', 'location', 'venue', 'sticker', 'video_note' => '',
            default => '[' . __('security_bot.kinds.' . ($kind !== '' ? $kind : 'other'), [], $locale) . ']',
        };

        return $line === '' ? '' : "\n" . $line;
    }

    private static function quote(string $text): string
    {
        return '<blockquote>' . htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</blockquote>';
    }

    private static function cut(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, max(0, $length - 1))) . '…' : $text;
    }

    /**
     * A long text in pieces that fit one message.
     *
     * @return list<string>
     */
    private static function pieces(string $text, int $size): array
    {
        if ($text === '') {
            return [''];
        }

        return mb_str_split($text, max(200, $size));
    }
}
