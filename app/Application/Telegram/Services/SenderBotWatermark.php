<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotUser;

/**
 * The watermark under every copy in the groups (panel switch "watermark"):
 *
 *   <the author's own text>
 *
 *   ➖➖➖➖➖➖➖➖➖➖
 *   👤 E'lon egasi: <the author, a link to their profile>   (AUTHOR_LINE, off now)
 *   <our channel line, a link to the channel>
 *
 * and the coloured buttons: write to the author (green), our channel (blue),
 * post your own (red). The text goes to the groups' readers, so it is in
 * Uzbek whatever the author's language.
 *
 * Entities are counted in UTF-16 units, as Telegram counts them; the
 * author's own ones stay where they were, the watermark's are added after.
 */
final class SenderBotWatermark
{
    /** The line between the author's text and ours; a forward is cut at it. */
    public const LINE = '➖➖➖➖➖➖➖➖➖➖';

    /**
     * The "👤 E'lon egasi: <author>" line. Off for now (the owner, 12-01);
     * the green "write to the author" button stays. true brings it back.
     */
    private const AUTHOR_LINE = false;

    /**
     * The "➖➖➖ / <our channel line>" link under the text. Off (the owner,
     * 12-02, after his account was blocked): no Telegram links in the text,
     * the buttons only. true brings it back.
     */
    private const CHANNEL_LINE = false;

    private const LOCALE = 'uz';

    private const TEXT_LIMIT = 4096;

    private const CAPTION_LIMIT = 1024;

    public function __construct(private readonly SenderBotSettings $settings) {}

    /**
     * What is sent into a group: the kept message with the watermark added.
     * Null: no watermark (switched off, nothing kept of the message, or it
     * would not fit) - the message is copied as it is.
     */
    public function payload(TelegramSenderBotPost $post): ?array
    {
        $payload = $post->payload;
        $author = $post->user;

        /* A request from the channel has no person of the bot: the manager's link is the green button. */
        if (! $this->on() || ! is_array($payload) || (! $author instanceof TelegramSenderBotUser && ! $post->isRelay())) {
            return null;
        }

        $isText = ($payload['kind'] ?? 'text') === 'text';
        [$textKey, $entitiesKey, $limit] = $isText
            ? ['text', 'entities', self::TEXT_LIMIT]
            : ['caption', 'caption_entities', self::CAPTION_LIMIT];

        $own = rtrim((string) ($payload[$textKey] ?? ''));
        $entities = is_array($payload[$entitiesKey] ?? null) ? $payload[$entitiesKey] : [];

        $text = $own === '' ? '' : $own . "\n\n";
        $add = function (string $part, ?array $entity = null) use (&$text, &$entities): void {
            if ($entity !== null) {
                $entities[] = ['offset' => self::units($text), 'length' => self::units($part), ...$entity];
            }

            $text .= $part;
        };

        $options = $this->settings->options();

        /* Nothing to add under the text: it goes as it is, with the buttons only. */
        if (! self::CHANNEL_LINE && ! (self::AUTHOR_LINE && $author instanceof TelegramSenderBotUser)) {
            return $payload;
        }

        $add(self::LINE . "\n");

        if (self::AUTHOR_LINE && $author instanceof TelegramSenderBotUser) {
            $add('👤 ');
            $add(__('sender_bot.wm_author', [], self::LOCALE), ['type' => 'bold']);
            $add(' ');
            $add($author->name(), $author->username
                ? ['type' => 'text_link', 'url' => 'https://t.me/' . $author->username]
                : ['type' => 'text_mention', 'user' => ['id' => (int) $author->telegram_user_id, 'is_bot' => false, 'first_name' => $author->first_name ?: $author->name()]]);
            $add("\n");
        }

        if (self::CHANNEL_LINE) {
            $line = $options['channel_text'];
            $add($line, ['type' => 'text_link', 'url' => $options['channel_url']]);
            $entities[] = ['type' => 'bold', 'offset' => self::units($text) - self::units($line), 'length' => self::units($line)];
        }

        if (self::units($text) > $limit) {
            return null;
        }

        return [...$payload, $textKey => $text, $entitiesKey => $entities];
    }

    /**
     * The buttons under a copy, each through our site (SenderBotLinks). Watermark on: author / channel / post your
     * own, coloured. Off: the old "Write to the author" one when the panel
     * turned it on. Null: none.
     */
    public function markup(TelegramSenderBotPost $post): ?array
    {
        $bot = (string) ($this->settings->current()['bot']['username'] ?? '');

        if (! $this->on()) {
            return $this->contactButton($post, $bot);
        }

        $author = $post->user;
        $authorUrl = match (true) {
            $post->isRelay() => $post->author_url ?: null,
            $author?->username !== null && $author->username !== '' => 'https://t.me/' . $author->username,
            $bot !== '' => 'https://t.me/' . $bot . '?start=p' . $post->id,
            default => null,
        };

        $rows = [];

        if ($authorUrl !== null) {
            $rows[] = [['text' => __('sender_bot.wm_btn_author', [], self::LOCALE), 'url' => SenderBotLinks::site($authorUrl, str_contains($authorUrl, '?start=p') ? 'p' : 'a'), 'style' => 'success']];
        }

        $row = [['text' => __('sender_bot.wm_btn_channel', [], self::LOCALE), 'url' => SenderBotLinks::site($this->settings->options()['channel_url'], 'c'), 'style' => 'primary']];

        if ($bot !== '') {
            $row[] = ['text' => __('sender_bot.wm_btn_post', [], self::LOCALE), 'url' => SenderBotLinks::site('https://t.me/' . $bot . '?start', 'b'), 'style' => 'danger'];
        }

        $rows[] = $row;

        return ['inline_keyboard' => $rows];
    }

    /**
     * The old button alone: it opens the bot with this post (start=p<id>),
     * and the bot gives the author's chat.
     */
    public function contactButton(TelegramSenderBotPost $post, ?string $bot = null): ?array
    {
        $bot ??= (string) ($this->settings->current()['bot']['username'] ?? '');

        /* A request from the channel: straight to the manager, when there is a link. */
        if ($post->isRelay()) {
            return $post->author_url && $this->settings->options()['contact_button']
                ? ['inline_keyboard' => [[['text' => __('sender_bot.btn_contact_author', [], 'uz'), 'url' => SenderBotLinks::site($post->author_url, 'a')]]]]
                : null;
        }

        if ($bot === '' || ! $this->settings->options()['contact_button']) {
            return null;
        }

        return ['inline_keyboard' => [[[
            'text' => __('sender_bot.btn_contact_author', [], $post->user?->locale() ?? 'uz'),
            'url' => SenderBotLinks::site('https://t.me/' . $bot . '?start=p' . $post->id, 'p'),
        ]]]];
    }

    /** A forwarded copy without our watermark: the author's own text. */
    public static function strip(string $text): string
    {
        $at = mb_strrpos($text, self::LINE);

        return $at === false ? $text : rtrim(mb_substr($text, 0, $at));
    }

    private function on(): bool
    {
        return $this->settings->options()['watermark'];
    }

    /** The length as Telegram counts it: UTF-16 code units. */
    private static function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
