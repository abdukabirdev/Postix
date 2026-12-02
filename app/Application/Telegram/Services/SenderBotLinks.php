<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

/**
 * The buttons under the sender bot's copies lead to our site, not straight
 * to Telegram (the owner, 12-02, after his account was blocked): the page
 * /t/{name} shows the channel or the person and a button that opens Telegram.
 *
 *   https://t.me/egsgrouplogisticsrequest  ->  https://postixai.uz/t/egsgrouplogisticsrequest?k=c
 *   https://t.me/our_bot?start=p12         ->  https://postixai.uz/t/our_bot?k=p&start=p12
 *
 * Anything that is not a plain t.me/<name> link (tg://user?id=...) stays as it is.
 */
final class SenderBotLinks
{
    public const SITE = 'https://postixai.uz';

    /** What the button is about: the page says it in its heading. */
    public const KINDS = ['a', 'c', 'b', 'p'];

    /** A Telegram public name: 4-32 letters, digits, underscores. */
    public const NAME = '[A-Za-z][A-Za-z0-9_]{3,31}';

    /** A start parameter: up to 64 of these. */
    public const START = '[A-Za-z0-9_-]{0,64}';

    /** The link through our site; the given one when it is no t.me/<name> link or no site is set. */
    public static function site(string $url, string $kind): string
    {
        $site = rtrim((string) config('services.telegram.sender_bot_site', self::SITE), '/');

        if ($site === '' || ! preg_match('~^https?://t\.me/(' . self::NAME . ')/?(?:\?start(?:=(' . self::START . '))?)?$~', $url, $m)) {
            return $url;
        }

        $query = ['k' => in_array($kind, self::KINDS, true) ? $kind : 'a'];

        if (str_contains($url, '?start')) {
            $query['start'] = $m[2] ?? '';
        }

        return $site . '/t/' . $m[1] . '?' . http_build_query($query);
    }

    /** The Telegram link the page's button opens. */
    public static function telegram(string $name, ?string $start): string
    {
        return 'https://t.me/' . $name . ($start === null ? '' : '?start' . ($start === '' ? '' : '=' . $start));
    }
}
