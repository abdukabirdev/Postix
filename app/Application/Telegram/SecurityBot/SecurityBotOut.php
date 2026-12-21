<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;

/**
 * Everything the profile bot sends goes through here: a breath between
 * two calls (one chat takes about a message a second), Telegram's "wait N
 * seconds" waited once, and a button Telegram will not take (a tg:// link
 * the person's privacy hides) dropped instead of the whole message lost.
 * Plus the small pieces the messages are made of.
 */
final class SecurityBotOut
{
    /** Telegram's "retry after" waited at most this long, seconds. */
    private const MAX_WAIT = 5;

    /** A quote longer than this comes folded: tapped to open. */
    public const FOLD_AFTER = 600;

    private static float $last = 0.0;

    /** Calls Telegram did not take because it was out of reach (cURL), counted for SecurityBotHandler. */
    private static int $unreachable = 0;

    /** Calls Telegram took, counted the same way. */
    private static int $delivered = 0;

    /** How many calls found Telegram out of reach so far (compare before and after a piece of work). */
    public static function unreachable(): int
    {
        return self::$unreachable;
    }

    /** How many calls went through so far. */
    public static function delivered(): int
    {
        return self::$delivered;
    }

    public function __construct(private readonly SecurityBotSettings $settings) {}

    public function api(): ?BotApi
    {
        return $this->settings->api();
    }

    /**
     * @return int|null the message's id
     *
     * @throws BotApiError
     */
    public function text(int $chat, string $html, ?array $keyboard = null): ?int
    {
        return self::messageId($this->call('sendMessage', [
            'chat_id' => $chat,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $keyboard,
        ]));
    }

    /** The text and buttons of a message sent before; "not modified" is no error. */
    public function edit(int $chat, int $messageId, string $html, ?array $keyboard = null): void
    {
        try {
            $this->call('editMessageText', [
                'chat_id' => $chat,
                'message_id' => $messageId,
                'text' => $html,
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $keyboard ?? ['inline_keyboard' => []],
            ]);
        } catch (BotApiError $e) {
            if (! str_contains($e->getMessage(), 'not modified')) {
                throw $e;
            }
        }
    }

    /** The little note over the pressed button; never throws (the press may be too old). */
    public function answer(string $queryId, ?string $text = null, bool $alert = false): void
    {
        try {
            $this->call('answerCallbackQuery', ['callback_query_id' => $queryId, 'text' => $text, 'show_alert' => $alert ?: null]);
        } catch (BotApiError) {
            /* Pressed long ago: nothing to answer. */
        }
    }

    /**
     * @throws BotApiError
     */
    public function call(string $method, array $params): mixed
    {
        $api = $this->api() ?? throw new BotApiError('no bot', 0);
        $params = array_filter($params, static fn ($value) => $value !== null);

        try {
            return $this->once($api, $method, $params);
        } catch (BotApiError $e) {
            /* A tg:// button Telegram will not take: the message without it. */
            if (isset($params['reply_markup']) && $e->getCode() === 400 && str_contains(strtoupper($e->getMessage()), 'BUTTON')) {
                $keyboard = self::withoutTgLinks($params['reply_markup']);

                /* The same tg:// link in the words would not open either: plain words there. */
                foreach (self::tgLinks($params['reply_markup']) as $url) {
                    foreach (['text', 'caption'] as $field) {
                        if (isset($params[$field])) {
                            $params[$field] = (string) preg_replace('~<a href="' . preg_quote(htmlspecialchars($url, ENT_QUOTES), '~') . '">(.*?)</a>~su', '$1', (string) $params[$field]);
                        }
                    }
                }

                unset($params['reply_markup']);

                return $this->once($api, $method, $keyboard === null ? $params : [...$params, 'reply_markup' => $keyboard]);
            }

            throw $e;
        }
    }

    /**
     * A file from our disk.
     *
     * @return int|null the message's id
     *
     * @throws BotApiError
     */
    public function upload(string $method, array $params, string $field, string $path, string $name): ?int
    {
        $api = $this->api() ?? throw new BotApiError('no bot', 0);
        $this->breathe();

        try {
            $result = self::messageId($api->upload($method, array_filter($params, static fn ($value) => $value !== null), $field, $path, $name));
            self::$delivered++;

            return $result;
        } catch (BotApiError $e) {
            self::count($e);

            throw $e;
        } finally {
            self::$last = microtime(true);
        }
    }

    /** Telegram out of reach (no connection, not a refusal): counted. */
    private static function count(BotApiError $e): void
    {
        if ($e->transient && $e->getCode() === 0) {
            self::$unreachable++;
        }
    }

    /** @throws BotApiError */
    private function once(BotApi $api, string $method, array $params): mixed
    {
        for ($try = 1; ; $try++) {
            $this->breathe();

            try {
                $result = $api->call($method, $params);
                self::$delivered++;

                return $result;
            } catch (BotApiError $e) {
                if ($try === 1 && $e->getCode() === 429 && $e->retryAfter > 0 && $e->retryAfter <= self::MAX_WAIT) {
                    usleep($e->retryAfter * 1_000_000);

                    continue;
                }

                self::count($e);

                throw $e;
            } finally {
                self::$last = microtime(true);
            }
        }
    }

    private function breathe(): void
    {
        $gap = (int) config('services.telegram.security_bot_gap_ms', 350) / 1000;
        $wait = self::$last + $gap - microtime(true);

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
    }

    private static function messageId(mixed $result): ?int
    {
        return is_array($result) && isset($result['message_id']) ? (int) $result['message_id'] : null;
    }

    /** @return list<string> */
    private static function tgLinks(array $keyboard): array
    {
        $urls = [];

        foreach ((array) ($keyboard['inline_keyboard'] ?? []) as $row) {
            foreach ((array) $row as $button) {
                if (str_starts_with((string) ($button['url'] ?? ''), 'tg://')) {
                    $urls[] = (string) $button['url'];
                }
            }
        }

        return $urls;
    }

    private static function withoutTgLinks(array $keyboard): ?array
    {
        $rows = [];

        foreach ((array) ($keyboard['inline_keyboard'] ?? []) as $row) {
            $row = array_values(array_filter((array) $row, static fn ($button) => ! str_starts_with((string) ($button['url'] ?? ''), 'tg://')));

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows === [] ? null : ['inline_keyboard' => $rows];
    }

    /* ---------------- the pieces of a message ---------------- */

    public static function e(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The words as they were; a long text folded. */
    public static function quote(string $text): string
    {
        $tag = mb_strlen($text) > self::FOLD_AFTER ? '<blockquote expandable>' : '<blockquote>';

        return $tag . self::e($text) . '</blockquote>';
    }

    /** @param list<string|null> $lines */
    public static function join(array $lines): string
    {
        return implode("\n", array_filter($lines, static fn ($line) => $line !== null && $line !== ''));
    }

    public static function cut(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, max(0, $length - 1))) . '…' : $text;
    }

    /**
     * A long text in pieces that fit one message.
     *
     * @return list<string>
     */
    public static function pieces(string $text, int $size): array
    {
        return $text === '' ? [] : mb_str_split($text, max(200, $size));
    }

    /** A person's name that opens their profile. */
    public static function person(?int $id, ?string $name): string
    {
        $name = trim((string) $name);

        if ($id === null) {
            return '<b>' . self::e($name !== '' ? $name : '?') . '</b>';
        }

        return '<a href="tg://user?id=' . $id . '">' . self::e($name !== '' ? $name : 'ID ' . $id) . '</a>';
    }

    /** @param list<list<array>> $rows */
    public static function keyboard(array $rows): ?array
    {
        $rows = array_values(array_filter(array_map(static fn ($row) => array_values(array_filter($row)), $rows)));

        return $rows === [] ? null : ['inline_keyboard' => $rows];
    }

    public static function button(string $text, string $data): array
    {
        return ['text' => $text, 'callback_data' => mb_substr($data, 0, 64)];
    }

    public static function link(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }

    /** The chat with a person: by @username when there is one (always opens), else by id. */
    public static function chatLink(int $chatId, ?string $username): string
    {
        return $username !== null && $username !== '' ? 'https://t.me/' . $username : 'tg://user?id=' . $chatId;
    }
}
