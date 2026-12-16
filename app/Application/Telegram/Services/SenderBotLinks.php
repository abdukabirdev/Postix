<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

/**
 * The links in the sender bot's copies lead to our site, never straight
 * to Telegram (the owner, 12-02, after his account was blocked; 12-03, after
 * a complaint about the bot: the "straight t.me" switch is gone): the page
 * /t/{name} shows the channel or the person and a button that opens Telegram.
 *
 *   https://t.me/egsgrouplogisticsrequest  ->  https://postixai.uz/t/egsgrouplogisticsrequest?k=c
 *   https://t.me/our_bot?start=p12         ->  https://postixai.uz/t/our_bot?k=p&start=p12
 *
 * Anything that is not a plain t.me/<name> link (tg://user?id=...) stays as it is.
 *
 * 12-07: the site's SSL certificate died - the links went straight to t.me
 * (buttons only, no links in the text: see SenderBotWatermark). 12-16: the
 * certificate is back, so are the links through our site (VIA_SITE true);
 * the names in the text stay without links. TELEGRAM_SENDER_BOT_VIA_SITE=false
 * (config services.telegram.sender_bot_via_site) sends them straight again.
 *
 * Each copy's links also carry the post and the group (&p=12&g=3, see tag()):
 * the page counts who opened it and who went on to Telegram (TelegramLinkClick).
 */
final class SenderBotLinks
{
    public const SITE = 'https://postixai.uz';

    /** Links through our site (true; 12-16 again) or straight to t.me (false, 12-07..12-16: the SSL certificate was dead). */
    private const VIA_SITE = true;

    /** What the button is about: the page says it in its heading. */
    public const KINDS = ['a', 'c', 'b', 'p'];

    /** A Telegram public name: 4-32 letters, digits, underscores. */
    public const NAME = '[A-Za-z][A-Za-z0-9_]{3,31}';

    /** A start parameter: up to 64 of these. */
    public const START = '[A-Za-z0-9_-]{0,64}';

    /** The link through our site; the given one when it is no t.me/<name> link or no site is set. */
    public static function site(string $url, string $kind): string
    {
        $site = self::base();

        if ($site === '' || ! preg_match('~^https?://t\.me/(' . self::NAME . ')/?(?:\?start(?:=(' . self::START . '))?)?$~', $url, $m)) {
            return $url;
        }

        $query = ['k' => in_array($kind, self::KINDS, true) ? $kind : 'a'];

        if (str_contains($url, '?start')) {
            $query['start'] = $m[2] ?? '';
        }

        return $site . '/t/' . $m[1] . '?' . http_build_query($query);
    }

    /**
     * Every link to our page in a payload or a keyboard (any "url" value,
     * at any depth) with the post and the group added: &p={post}&g={group}.
     * Other links, and null, as they are.
     *
     * @template T of array|null
     *
     * @param T $value
     *
     * @return T
     */
    public static function tag(?array $value, int $postId, ?int $groupId): ?array
    {
        if ($value === null) {
            return null;
        }

        $site = self::base();

        if ($site === '') {
            return $value;
        }

        array_walk_recursive($value, static function (mixed &$item, int|string $key) use ($site, $postId, $groupId): void {
            if ($key === 'url' && is_string($item) && str_starts_with($item, $site . '/t/') && ! preg_match('/[?&]p=/', $item)) {
                $item .= (str_contains($item, '?') ? '&' : '?') . http_build_query(array_filter(['p' => $postId, 'g' => $groupId]));
            }
        });

        return $value;
    }

    /** Our site, '' when none is set or the links go straight to t.me. */
    public static function base(): string
    {
        if (! (bool) config('services.telegram.sender_bot_via_site', self::VIA_SITE)) {
            return '';
        }

        return rtrim((string) config('services.telegram.sender_bot_site', self::SITE), '/');
    }

    /** The Telegram link the page's button opens. */
    public static function telegram(string $name, ?string $start): string
    {
        return 'https://t.me/' . $name . ($start === null ? '' : '?start' . ($start === '' ? '' : '=' . $start));
    }
}
