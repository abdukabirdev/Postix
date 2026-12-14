<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\Log;

/**
 * What "Security" promises (the owner, 12-14): a message of the other side
 * looked at as it comes, and the owner warned at once of
 *
 *   - a program to install (.apk, .exe ...): in Uzbekistan the usual way to
 *     take over a phone and its bank cards - deleted from the chat too
 *     when the owner asked for it and gave the bot the right;
 *   - a code asked for (from an SMS, Telegram, a bank);
 *   - a link that hides where it goes or pretends to be someone else;
 *   - a new name of the other side.
 *
 * One warning a message; a code or a link again in the same chat within an
 * hour is not warned twice. Also: the photo a view-once message had, when
 * the owner answers it (the way other such bots save them).
 */
final class SecurityBotGuard
{
    /** Programs, not documents: installed or run when opened. */
    public const DANGEROUS_EXTENSIONS = [
        'apk', 'apks', 'xapk', 'apkm', 'aab', 'exe', 'msi', 'msix', 'appx', 'bat', 'cmd', 'scr', 'com', 'pif',
        'jar', 'vbs', 'vbe', 'wsf', 'hta', 'ps1', 'lnk', 'reg', 'dll',
    ];

    private const DANGEROUS_MIME = [
        'application/vnd.android.package-archive',
        'application/x-msdownload',
        'application/x-ms-installer',
        'application/x-msdos-program',
        'application/x-dosexec',
        'application/java-archive',
    ];

    private const SHORTENERS = [
        'bit.ly', 'tinyurl.com', 'cutt.ly', 't.ly', 'is.gd', 'v.gd', 'clck.ru', 'goo.su', 'rb.gy', 'shorturl.at',
        'tiny.cc', 'ow.ly', 's.id', 'u.to', 'qps.ru', 'surl.li', 'shorturl.asia', 'bitly.ws', 'tg.pw',
    ];

    private const CHEAP_ZONES = ['tk', 'ml', 'ga', 'cf', 'gq', 'top', 'xyz', 'click', 'icu', 'cyou', 'buzz', 'rest', 'monster', 'sbs', 'cfd', 'zip', 'mov'];

    /** Names fraud dresses up as, and where they really are. */
    private const BRANDS = [
        'telegram' => ['telegram.org', 't.me', 'telegram.me', 'telegra.ph'],
        'payme' => ['payme.uz'],
        'click' => ['click.uz'],
        'uzum' => ['uzum.uz', 'uzumbank.uz'],
        'humo' => ['humocard.uz', 'humo.uz'],
        'uzcard' => ['uzcard.uz'],
        'paynet' => ['paynet.uz'],
        'olx' => ['olx.uz'],
        'kapitalbank' => ['kapitalbank.uz'],
        'hamkorbank' => ['hamkorbank.uz'],
        'anorbank' => ['anorbank.uz'],
        'agrobank' => ['agrobank.uz'],
        'tbc' => ['tbcbank.uz'],
        'xazna' => ['xazna.uz'],
        'gov' => ['gov.uz'],
    ];

    /** A code asked for: Russian, Uzbek in Latin and in Cyrillic letters. */
    private const CODE_ASKED = [
        '/(*UCP)\b(смс|sms)[\s-]*(код|kod)/u',
        '/(*UCP)код\w*\s+(из|с|от|в)\s+(смс|sms|сообщени|телеграм|telegram|банк)/u',
        '/(*UCP)(скинь|скиньте|отправь|отправьте|пришли|пришлите|продиктуй|продиктуйте|напиши|напишите|скажи|скажите|назови|назовите|дай|дайте)\s+(мне\s+|пожалуйста\s+|плиз\s+)?(тот\s+|этот\s+|ваш\s+|свой\s+)?(код|кодик|пароль|cvv|свв)\b/u',
        '/(*UCP)код\w*\s+подтвержд/u',
        '/(*UCP)(пришел|пришло|пришла)\s+(ли\s+)?(вам\s+)?(смс|sms|код)/u',
        '/(*UCP)\b(kod|kodni|kodini|kodingizni|parol|parolni|parolingizni)\b[^.!?\n]{0,30}\b(yubor|tashla|ayt|yoz|jo.?nat|ber)/u',
        '/(*UCP)tasdiqlash\s+kod/u',
        '/(*UCP)kod\s+keldi/u',
        '/(*UCP)(кодни|кодини|кодингизни|паролни|паролингизни)[^.!?\n]{0,30}(юбор|ташла|айт|ёз|жўнат|бер)/u',
        '/(*UCP)код\s+келди/u',
    ];

    /** A code or a link warned again in one chat after this, minutes. */
    private const REPEAT_AFTER = 60;

    public function __construct(
        private readonly SecurityBotOut $out,
        private readonly SecurityBotPrefs $prefs,
    ) {}

    /** A file that installs or runs a program. */
    public static function dangerous(array $message): ?string
    {
        $document = is_array($message['document'] ?? null) ? $message['document'] : null;

        if ($document === null) {
            return null;
        }

        $name = (string) ($document['file_name'] ?? '');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (in_array($extension, self::DANGEROUS_EXTENSIONS, true) || in_array(strtolower((string) ($document['mime_type'] ?? '')), self::DANGEROUS_MIME, true)) {
            return $name !== '' ? $name : 'file.' . ($extension !== '' ? $extension : 'apk');
        }

        return null;
    }

    /** A message of the other side, just kept. */
    public function check(TelegramSecurityBotUpdate $row, TelegramSecurityBotConnection $connection): void
    {
        if ($row->outgoing !== false || $row->chat_id === null || $this->prefs->on($connection, 'paused') || ! $this->prefs->on($connection, 'warnings')) {
            return;
        }

        $body = $row->body();
        $locale = $connection->locale();
        $who = SecurityBotOut::person($row->chat_id, $row->chat_name ?? $row->from_name);
        $open = SecurityBotOut::link(__('security_bot.buttons.open', [], $locale), SecurityBotOut::chatLink($row->chat_id, $body['from']['username'] ?? null));

        $file = self::dangerous($body);

        if ($file !== null) {
            $this->apk($row, $connection, $who, $file, $open);

            return;
        }

        $words = $row->words();

        if ($words !== '' && $this->codeAsked($words) && ! $this->warnedLately($row, 'code')) {
            $this->warn($row, $connection, 'code', __('security_bot.warn_code', ['who' => $who, 'quote' => SecurityBotOut::quote(SecurityBotOut::cut($words, 600))], $locale), [[$open]]);

            return;
        }

        $link = $this->suspiciousLink($body, $words);

        if ($link !== null && ! $this->warnedLately($row, 'link')) {
            $this->warn($row, $connection, 'link', __('security_bot.warn_link', [
                'who' => $who,
                'host' => SecurityBotOut::e($link['host']),
                'reason' => __('security_bot.link_reasons.' . $link['reason'], ['brand' => ucfirst($link['brand'] ?? '')], $locale),
            ], $locale), [[$open]]);

            return;
        }

        $renamed = $this->renamed($row);

        if ($renamed !== null) {
            $this->warn($row, $connection, 'name', __('security_bot.warn_name', [
                'old' => SecurityBotOut::e($renamed[0]),
                'new' => SecurityBotOut::person($row->chat_id, $renamed[1]),
            ], $locale), [[$open]]);
        }
    }

    /**
     * The owner answered a message whose file the bot never got (a
     * view-once photo, or one from before the bot): the file to the owner.
     */
    public function viewOnce(TelegramSecurityBotUpdate $row, TelegramSecurityBotConnection $connection): void
    {
        $replied = $row->body()['reply_to_message'] ?? null;

        if ($row->outgoing !== true || ! is_array($replied) || $this->prefs->on($connection, 'paused')) {
            return;
        }

        if ((int) ($replied['from']['id'] ?? 0) === $connection->user_id) {
            return;
        }

        $file = SecurityBotService::file($replied);
        $kind = null;

        foreach (['photo' => 'sendPhoto', 'video' => 'sendVideo', 'voice' => 'sendVoice', 'video_note' => 'sendVideoNote'] as $field => $method) {
            if (isset($replied[$field])) {
                $kind = [$field, $method];

                break;
            }
        }

        if ($kind === null || $file['id'] === null || $file['uid'] === null) {
            return;
        }

        $known = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('file_uid', $file['uid'])
            ->exists();

        if ($known) {
            return;
        }

        $locale = $connection->locale();
        $caption = __('security_bot.view_once', ['who' => SecurityBotOut::person($row->chat_id, $row->chat_name)], $locale);
        [$field, $method] = $kind;

        try {
            if ($field === 'video_note') {
                $this->out->text($connection->ownerChat(), $caption);
                $this->out->call($method, ['chat_id' => $connection->ownerChat(), $field => $file['id']]);
            } else {
                $this->out->call($method, ['chat_id' => $connection->ownerChat(), $field => $file['id'], 'caption' => $caption, 'parse_mode' => 'HTML']);
            }

            $row->forceFill(['warned' => 'view_once'])->save();
            Log::info('Security bot view-once kept', ['profile' => $connection->id, 'chat' => $row->chat_id, 'kind' => $field]);
        } catch (BotApiError $e) {
            Log::warning('Security bot view-once not sent', ['profile' => $connection->id, 'error' => $e->reason()]);
        }
    }

    /** The chat's message deleted on the owner's behalf (the right "delete messages" needed). */
    public function remove(TelegramSecurityBotUpdate $row, TelegramSecurityBotConnection $connection): ?string
    {
        if (! (bool) ($connection->rights['can_delete_all_messages'] ?? false)) {
            return __('security_bot.need_right', [], $connection->locale());
        }

        try {
            $this->out->call('deleteBusinessMessages', [
                'business_connection_id' => $connection->connection_id,
                'message_ids' => [(int) $row->message_id],
            ]);
        } catch (BotApiError $e) {
            return $e->reason();
        }

        Log::info('Security bot removed a message', ['profile' => $connection->id, 'chat' => $row->chat_id, 'message' => $row->message_id]);

        return null;
    }

    private function apk(TelegramSecurityBotUpdate $row, TelegramSecurityBotConnection $connection, string $who, string $file, array $open): void
    {
        $locale = $connection->locale();
        $canDelete = (bool) ($connection->rights['can_delete_all_messages'] ?? false);
        $lines = [__('security_bot.warn_apk', ['who' => $who, 'file' => SecurityBotOut::e($file)], $locale)];
        $buttons = [[$open]];

        if ($canDelete && $this->prefs->on($connection, 'apk_delete') && $this->remove($row, $connection) === null) {
            $lines[] = __('security_bot.warn_apk_removed', [], $locale);
        } elseif ($canDelete) {
            array_unshift($buttons, [SecurityBotOut::button(__('security_bot.buttons.remove', [], $locale), 'sb:rm:' . $row->id)]);
        } else {
            $lines[] = __('security_bot.warn_apk_no_right', [], $locale);
        }

        $this->warn($row, $connection, 'apk', implode("\n", $lines), $buttons);
    }

    private function warn(TelegramSecurityBotUpdate $row, TelegramSecurityBotConnection $connection, string $what, string $html, array $buttons): void
    {
        $row->forceFill(['warned' => $what])->save();

        try {
            $this->out->text($connection->ownerChat(), $html, SecurityBotOut::keyboard($buttons));
            Log::info('Security bot warning', ['profile' => $connection->id, 'chat' => $row->chat_id, 'what' => $what]);
        } catch (BotApiError $e) {
            Log::warning('Security bot warning not sent', ['profile' => $connection->id, 'what' => $what, 'error' => $e->reason()]);
        }
    }

    public function codeAsked(string $words): bool
    {
        $text = str_replace('ё', 'е', mb_strtolower($words));

        foreach (self::CODE_ASKED as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first link of the message that looks wrong, and why.
     *
     * @return array{host: string, reason: string, brand: string|null}|null
     */
    public function suspiciousLink(array $body, string $words): ?array
    {
        $links = [];

        foreach (['entities' => 'text', 'caption_entities' => 'caption'] as $field => $of) {
            foreach ((array) ($body[$field] ?? []) as $entity) {
                if (($entity['type'] ?? null) === 'text_link' && isset($entity['url'])) {
                    $shown = self::utf16Part((string) ($body[$of] ?? ''), (int) ($entity['offset'] ?? 0), (int) ($entity['length'] ?? 0));
                    $links[] = ['url' => (string) $entity['url'], 'shown' => $shown];
                }
            }
        }

        $shorteners = implode('|', array_map(static fn ($host) => preg_quote($host, '~'), self::SHORTENERS));
        preg_match_all('~\b(?:https?://|www\.)[^\s<>"\']+|\b(?:' . $shorteners . ')/[^\s<>"\']+~iu', $words, $found);

        foreach ($found[0] as $url) {
            $links[] = ['url' => $url, 'shown' => null];
        }

        foreach ($links as $link) {
            $verdict = self::judge($link['url'], $link['shown']);

            if ($verdict !== null) {
                return $verdict;
            }
        }

        return null;
    }

    /** @return array{host: string, reason: string, brand: string|null}|null */
    private static function judge(string $url, ?string $shown): ?array
    {
        $full = preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) === 1 ? $url : 'http://' . $url;
        $host = strtolower((string) parse_url($full, PHP_URL_HOST));
        $path = strtolower((string) parse_url($full, PHP_URL_PATH));

        if ($host === '' || str_starts_with($full, 'tg://')) {
            return null;
        }

        $verdict = static fn (string $reason, ?string $brand = null) => ['host' => $host, 'reason' => $reason, 'brand' => $brand];

        if (preg_match('~\.(' . implode('|', self::DANGEROUS_EXTENSIONS) . ')$~', $path) === 1) {
            return $verdict('file');
        }

        if (in_array($host, self::SHORTENERS, true)) {
            return $verdict('short');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $verdict('ip');
        }

        if (str_contains($host, 'xn--') || preg_match('/[^\x00-\x7F]/', $host) === 1) {
            return $verdict('idn');
        }

        foreach (self::BRANDS as $brand => $homes) {
            $tokens = preg_split('/[.\-]/', $host) ?: [];
            $home = (bool) array_filter($homes, static fn ($real) => $host === $real || str_ends_with($host, '.' . $real));

            if (! $home && (in_array($brand, $tokens, true) || str_contains($host, $brand . '-') || str_contains($host, '-' . $brand))) {
                return $verdict('brand', $brand);
            }
        }

        $zone = (string) substr($host, (int) strrpos($host, '.') + 1);

        if (in_array($zone, self::CHEAP_ZONES, true)) {
            return $verdict('tld');
        }

        /* "click.uz" written, another site behind it. */
        if ($shown !== null && preg_match('~^(?:https?://)?(?:www\.)?([a-z0-9-]+(?:\.[a-z0-9-]+)+)~i', trim($shown), $m) === 1) {
            $written = strtolower($m[1]);

            if ($written !== $host && ! str_ends_with($host, '.' . $written) && ! str_ends_with($written, '.' . $host)) {
                return $verdict('mismatch');
            }
        }

        return null;
    }

    /** The other side's name now and before, when it changed. @return array{0: string, 1: string}|null */
    private function renamed(TelegramSecurityBotUpdate $row): ?array
    {
        $before = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $row->connection_id)
            ->where('chat_id', $row->chat_id)
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
            ->where('outgoing', false)
            ->where('id', '<', $row->id)
            ->orderByDesc('id')
            ->first();

        if ($before === null) {
            return null;
        }

        $was = self::shownName($before);
        $now = self::shownName($row);

        return $was !== null && $now !== null && $was !== $now ? [$was, $now] : null;
    }

    private static function shownName(TelegramSecurityBotUpdate $row): ?string
    {
        $from = (array) ($row->body()['from'] ?? []);
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
        $username = isset($from['username']) ? '@' . $from['username'] : null;
        $shown = trim($name . ($username !== null ? ' ' . $username : ''));

        return $shown === '' ? null : $shown;
    }

    private function warnedLately(TelegramSecurityBotUpdate $row, string $what): bool
    {
        return TelegramSecurityBotUpdate::query()
            ->where('connection_id', $row->connection_id)
            ->where('chat_id', $row->chat_id)
            ->where('warned', $what)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_AFTER))
            ->exists();
    }

    /** Telegram counts entity offsets in UTF-16 units. */
    private static function utf16Part(string $text, int $offset, int $length): string
    {
        $wide = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        return (string) mb_convert_encoding(substr($wide, $offset * 2, $length * 2), 'UTF-8', 'UTF-16LE');
    }
}
