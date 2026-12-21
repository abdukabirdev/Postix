<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the profile bot tells the profile's owner, in their private chat
 * with the bot:
 *
 *   - a message deleted in one of their chats: who it was from and what it
 *     said - the text, the photo, the voice... sent again by its file_id,
 *     or from our disk (the owner, 12-14); many at once: a mass deletion,
 *     one file (SecurityBotBursts);
 *   - a message edited: what it was and what it is now;
 *   - the bot added to their profile: a greeting, or - not let in yet - the
 *     request to the admin; taken off: what happens to what was kept.
 *
 * The owner's own deletions and edits only when asked for (/settings); a
 * silenced chat and a pause tell nothing. Runs after the webhook has
 * answered; a deletion's notice Telegram could not take is tried again by
 * telegram:security-bot-notices, the gaps growing (RETRY_MINUTES), for a
 * day. The owner, 12-16: the server loses Telegram for a few minutes now
 * and then - three tries a minute apart all fell into one such gap.
 */
final class SecurityBotNotifier
{
    /** The mark of a request that did not reach the admin for the network: tried again (askAdminAgain). */
    private const UNREACHABLE = '[network] ';

    /** The wait before the next try, after try 1, 2, ... minutes; then it is given up (TRIES). */
    public const RETRY_MINUTES = [1, 3, 10, 30, 60, 180];

    public const TRIES = 7;

    /** Telegram's profile settings, where «Автоматизация чатов» is (the owner, 12-14). */
    public const SETTINGS_LINK = 'tg://settings/edit';

    /** A text message's room, a little under Telegram's 4096. */
    private const TEXT_LIMIT = 3800;

    /** A caption's room, a little under Telegram's 1024. */
    private const CAPTION_LIMIT = 1000;

    /** Files sent again of one deletion; the rest only counted. */
    private const MEDIA_LIMIT = 20;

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

    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotOut $out,
        private readonly SecurityBotPrefs $prefs,
        private readonly SecurityBotAccess $access,
        private readonly SecurityBotBursts $bursts,
    ) {}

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
            /*
             * Only what is not being sent right now: one Telegram turned
             * down, once its gap is over (RETRY_MINUTES); one never tried
             * after the webhook; one whose run died midway (no error kept).
             */
            ->where(fn ($q) => $q
                ->where(fn ($failed) => self::due($failed->whereNotNull('notify_error'), 'notify'))
                ->orWhere(fn ($left) => $left->where('notify_tries', 0)->where('created_at', '<', now()->subMinutes(2)))
                ->orWhere(fn ($died) => $died->where('notify_tries', '>', 0)->whereNull('notify_error')->where(fn ($at) => $at->whereNull('notify_tried_at')->orWhere('notify_tried_at', '<', now()->subMinutes(10)))))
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
     * The rows whose last try was long enough ago for their count of tries
     * (RETRY_MINUTES): notify_* here, media_* for the files kept (SecurityBotMedia).
     */
    public static function due(Builder $query, string $prefix): Builder
    {
        return $query->where(function (Builder $any) use ($prefix): void {
            foreach (self::RETRY_MINUTES as $i => $minutes) {
                $any->orWhere(fn (Builder $one) => $one
                    ->where($prefix . '_tries', $i + 1)
                    ->where(fn (Builder $at) => $at
                        ->whereNull($prefix . '_tried_at')
                        ->orWhere($prefix . '_tried_at', '<=', now()->subMinutes($minutes)->addSeconds(5))));
            }
        });
    }

    /**
     * A deletion: the messages it took away, as the base has them, to the
     * owner. One message: one notice; several: a head and then each one;
     * many one after another: a mass deletion.
     */
    public function deletion(TelegramSecurityBotUpdate $row): void
    {
        $tries = $row->notify_tries;

        /* Taken by this run only: the one after the webhook and the retry never send it twice. */
        $claimed = TelegramSecurityBotUpdate::query()
            ->whereKey($row->id)
            ->whereNull('notice')
            ->where('notify_tries', $tries)
            ->update(['notify_tries' => $tries + 1, 'notify_tried_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $tries++;
        $connection = $this->connectionOf($row);

        if ($this->settings->api() === null || $connection === null) {
            $this->failed($row, $tries, $connection === null ? 'no profile' : 'no bot', false);

            return;
        }

        $silent = match (true) {
            /* The week after the paid month: kept, told after the payment (SecurityBotGrace). */
            ! SecurityBotAccess::granted($connection->access) => SecurityBotGrace::keeps($connection) ? TelegramSecurityBotUpdate::NOTICE_HELD : TelegramSecurityBotUpdate::NOTICE_OFF,
            $this->prefs->on($connection, 'paused') => TelegramSecurityBotUpdate::NOTICE_PAUSED,
            $this->prefs->isMuted($connection, $row->chat_id) => TelegramSecurityBotUpdate::NOTICE_MUTED,
            default => null,
        };

        if ($silent !== null) {
            $this->settle($row, $silent);

            return;
        }

        $prefs = $this->prefs->all($connection);
        $ids = SecurityBotService::deletedIds($row->body());
        $messages = $this->messages($row, $ids);
        $unknown = $prefs['deleted'] ? max(0, count($ids) - count($messages)) : 0;
        $shown = array_values(array_filter($messages, static fn (array $m) => $m['row']->outgoing === true ? $prefs['own'] : $prefs['deleted']));

        if ($shown === [] && $unknown === 0) {
            $this->settle($row, $prefs['deleted'] ? TelegramSecurityBotUpdate::NOTICE_OWN : TelegramSecurityBotUpdate::NOTICE_OFF);

            return;
        }

        if ($this->bursts->take($connection, $row, count($shown) + $unknown)) {
            $this->settle($row, TelegramSecurityBotUpdate::NOTICE_BURST);

            return;
        }

        $locale = $connection->locale();
        $who = SecurityBotOut::person($row->chat_id, $row->chat_name);
        $buttons = $this->chatButtons($row, $locale, $row->body()['chat']['username'] ?? null);

        try {
            $this->send($connection->ownerChat(), $locale, $who, $shown, $unknown, $row->created_at, $buttons);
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

    /** An edited message: what it said before, what it says now. */
    public function edit(TelegramSecurityBotUpdate $row): void
    {
        $connection = $this->connectionOf($row);

        if ($connection === null
            || $row->chat_id === null
            || ! SecurityBotAccess::granted($connection->access)
            || $this->prefs->on($connection, 'paused')
            || ! $this->prefs->on($connection, 'edits')
            /*
             * The owner's own message: only the owner can edit it, so there
             * is nothing to tell (12-14). A deletion is told by "own": in a
             * private chat either side may delete any message.
             */
            || $row->outgoing === true
            || $this->prefs->isMuted($connection, $row->chat_id)) {
            return;
        }

        $before = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $row->connection_id)
            ->where('chat_id', $row->chat_id)
            ->where('message_id', $row->message_id)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->where('id', '<', $row->id)
            ->orderByDesc('id')
            ->first();

        $old = $before?->words() ?? '';
        $new = $row->words();

        /* A reaction, a button, the same words: nothing to tell. */
        if ($before !== null && $old === $new && $before->file_uid === $row->file_uid) {
            return;
        }

        $locale = $connection->locale();
        $label = fn (TelegramSecurityBotUpdate $version) => '<i>' . __('security_bot.kinds.' . (in_array($version->kind, [null, '', 'text'], true) ? 'other' : $version->kind), [], $locale) . '</i>';
        $body = $row->body();
        $editedAt = isset($body['edit_date']) ? Carbon::createFromTimestamp((int) $body['edit_date']) : $row->created_at;

        $html = SecurityBotOut::join([
            __('security_bot.edit_head', ['who' => SecurityBotOut::person($row->chat_id, $row->chat_name)], $locale),
            '<i>' . __('security_bot.edit_before', [], $locale) . '</i>',
            match (true) {
                $before === null => '<i>' . __('security_bot.edit_unknown', [], $locale) . '</i>',
                $old !== '' => SecurityBotOut::quote(SecurityBotOut::cut($old, 1600)),
                default => $label($before),
            },
            '<i>' . __('security_bot.edit_after', [], $locale) . '</i>',
            $new !== '' ? SecurityBotOut::quote(SecurityBotOut::cut($new, 1600)) : $label($row),
            '<i>' . self::stamp($this->written($row), $locale) . ' · ✏️ ' . self::stamp($editedAt, $locale, bare: true) . '</i>',
        ]);

        try {
            $this->out->text($connection->ownerChat(), $html, $this->chatButtons($row, $locale, $body['chat']['username'] ?? null));
            $row->forceFill(['notice' => TelegramSecurityBotUpdate::NOTICE_SENT, 'notified_at' => now()])->save();
        } catch (BotApiError $e) {
            $row->forceFill(['notice' => TelegramSecurityBotUpdate::NOTICE_FAILED, 'notified_at' => now(), 'notify_error' => mb_substr($e->reason(), 0, 255)])->save();
            Log::warning('Security bot edit notice not sent', ['update_id' => $row->update_id, 'error' => $e->reason()]);
        }
    }

    /**
     * The bot added, changed or taken off: a greeting for one let in, the
     * request to the admin for one not yet, a goodbye when taken off.
     */
    public function connectionChanged(TelegramSecurityBotUpdate $row): void
    {
        $connection = $this->connectionOf($row);

        if ($connection === null) {
            return;
        }

        if (! $connection->is_enabled) {
            $this->goodbye($connection);

            return;
        }

        if (SecurityBotAccess::granted($connection->access)) {
            if ($connection->welcomed_at === null) {
                $this->welcome($connection);
            }

            return;
        }

        if ($connection->access === SecurityBotAccess::PENDING) {
            $this->requestAccess($connection);

            return;
        }

        /* Added again after the paid month: the buttons to pay again. */
        if ($connection->access === SecurityBotAccess::EXPIRED) {
            try {
                app(SecurityBotPayments::class)->offer($connection, 'ended');
            } catch (BotApiError $e) {
                $connection->forceFill(['welcome_error' => mb_substr($e->reason(), 0, 255)])->save();
            }
        }
    }

    /** The greeting: the bot works for this profile now. */
    public function welcome(TelegramSecurityBotConnection $connection, bool $allowedNow = false): void
    {
        $locale = $connection->locale();
        $text = __('security_bot.welcome', [], $locale);

        if ($allowedNow) {
            $text = __('security_bot.allowed', [], $locale) . "\n\n" . $text;
        }

        try {
            $this->out->text($connection->ownerChat(), $text);
            $connection->forceFill(['welcomed_at' => now(), 'welcome_error' => null])->save();
        } catch (BotApiError $e) {
            $connection->forceFill(['welcome_error' => mb_substr($e->reason(), 0, 255)])->save();
        }
    }

    /**
     * Not let in yet: the owner told to wait - or, with the payment on,
     * offered the subscription - and the admin asked (once).
     */
    public function requestAccess(TelegramSecurityBotConnection $connection): void
    {
        if ($connection->request_notified_at !== null) {
            return;
        }

        $locale = $connection->locale();
        $error = null;
        $payments = app(SecurityBotPayments::class);

        try {
            $payments->ready()
                ? $payments->offer($connection, 'offer')
                : $this->out->text($connection->ownerChat(), __('security_bot.pending', [], $locale));
        } catch (BotApiError $e) {
            $error = 'owner: ' . $e->reason();
        }

        $adminError = $this->askAdmin($connection);

        if ($adminError !== null) {
            $error = trim(($error ?? '') . ' admin: ' . $adminError);
        }

        $connection->forceFill(['request_notified_at' => now(), 'request_error' => $error !== null ? mb_substr($error, 0, 255) : null])->save();
    }

    /**
     * The admin's request with the two buttons (not for one put on the
     * payment by hand: the admin has decided already). Not while the bot
     * asks for money either (the owner, 12-21: "не хочу получать нотиф
     * каждый раз, хватит и после оплаты"): the payment is told instead, a
     * free pass is on the panel.
     *
     * @return string|null why it did not reach the admin
     */
    public function askAdmin(TelegramSecurityBotConnection $connection): ?string
    {
        $admin = SecurityBotAccess::status($connection->user_id) === SecurityBotAccess::STATUS_PAY || app(SecurityBotPayments::class)->ready()
            ? null
            : $this->access->adminId();

        if ($admin === null) {
            return null;
        }

        try {
            $this->out->text($admin, __('security_bot.request', [
                'who' => SecurityBotOut::person($connection->user_id, $connection->name),
                'username' => $connection->username !== null ? '@' . SecurityBotOut::e($connection->username) : '',
                'id' => $connection->user_id,
            ], 'ru'), SecurityBotOut::keyboard([[
                SecurityBotOut::button(__('security_bot.buttons.allow', [], 'ru'), 'sb:acc:' . $connection->id . ':1'),
                SecurityBotOut::button(__('security_bot.buttons.deny', [], 'ru'), 'sb:acc:' . $connection->id . ':0'),
            ]]));
        } catch (BotApiError $e) {
            return ($e->transient && $e->getCode() === 0 ? self::UNREACHABLE : '') . $e->reason();
        }

        return null;
    }

    /**
     * The requests that did not reach the admin because Telegram was out of
     * reach (the owner, 12-21: profile 28 waited with nobody told): again,
     * while the profile still waits, for a day.
     *
     * @return int sent
     */
    public function askAdminAgain(): int
    {
        $sent = 0;

        $waiting = TelegramSecurityBotConnection::query()
            ->where('access', SecurityBotAccess::PENDING)
            ->where('is_enabled', true)
            /* Marked since 12-21; before that the reason itself (prod 12-21 10:06-10:11: "cURL error 7 ..."). */
            ->where(static fn ($q) => $q->where('request_error', 'like', '%admin: ' . self::UNREACHABLE . '%')->orWhere('request_error', 'like', '%admin: cURL error%'))
            ->where('request_notified_at', '>=', now()->subDay())
            ->orderBy('id')
            ->limit(10)
            ->get();

        foreach ($waiting as $connection) {
            $error = $this->askAdmin($connection);
            $left = trim((string) preg_replace('/\s*admin: .*$/s', '', (string) $connection->request_error));

            if ($error !== null && str_starts_with($error, self::UNREACHABLE)) {
                break;
            }

            $connection->forceFill(['request_error' => $error !== null ? mb_substr(trim($left . ' admin: ' . $error), 0, 255) : ($left !== '' ? $left : null)])->save();
            $sent += $error === null ? 1 : 0;
        }

        return $sent;
    }

    /** Taken off the profile: what happens to what was kept (once). */
    private function goodbye(TelegramSecurityBotConnection $connection): void
    {
        if ($connection->welcomed_at === null) {
            return;
        }

        try {
            $this->out->text($connection->ownerChat(), __('security_bot.goodbye', [], $connection->locale()));
        } catch (BotApiError) {
            /* The owner may have blocked the bot as well. */
        }

        $connection->forceFill(['welcomed_at' => null])->save();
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
    private function send(int $chat, string $locale, string $who, array $shown, int $unknown, ?Carbon $deletedAt, ?array $buttons): void
    {
        if (count($shown) === 1 && $unknown === 0) {
            $this->item($chat, $locale, __('security_bot.deleted_one', ['who' => $who], $locale), $shown[0], $deletedAt, $buttons);

            return;
        }

        $head = trans_choice('security_bot.deleted_many', count($shown) + $unknown, ['who' => $who], $locale);

        if ($unknown > 0) {
            $head .= "\n<i>" . __('security_bot.unknown', ['count' => $unknown], $locale) . '</i>';
        }

        $this->out->text($chat, $head, $buttons);

        $buffer = '';
        $files = 0;
        $skipped = 0;

        foreach ($shown as $message) {
            if (self::isText($message['row'])) {
                foreach ($this->textParts(null, $message, $locale, self::TEXT_LIMIT - 200, $deletedAt) as $part) {
                    if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($part) > self::TEXT_LIMIT) {
                        $this->out->text($chat, $buffer);
                        $buffer = '';
                    }

                    $buffer .= ($buffer === '' ? '' : "\n\n") . $part;
                }

                continue;
            }

            /* The words so far first, so the order stays the chat's own. */
            if ($buffer !== '') {
                $this->out->text($chat, $buffer);
                $buffer = '';
            }

            if ($files >= self::MEDIA_LIMIT) {
                $skipped++;

                continue;
            }

            $this->item($chat, $locale, null, $message, $deletedAt, null);
            $files++;
        }

        if ($buffer !== '') {
            $this->out->text($chat, $buffer);
        }

        if ($skipped > 0) {
            $this->out->text($chat, '<i>' . trans_choice('security_bot.more_files', $skipped, [], $locale) . '</i>');
        }
    }

    /**
     * One message, under $head when it comes alone: the words in a quote,
     * a file sent again (by its file_id, else from our disk) with the
     * words under it, and a small line of when it was written and deleted.
     *
     * @param array{row: TelegramSecurityBotUpdate, edited: bool} $message
     *
     * @throws BotApiError
     */
    private function item(int $chat, string $locale, ?string $head, array $message, ?Carbon $deletedAt, ?array $buttons): void
    {
        $row = $message['row'];
        $body = $row->body();
        $words = $row->words();
        $kind = (string) $row->kind;
        $meta = '<i>' . $this->meta($message, $locale, $deletedAt) . '</i>';

        if (self::isText($row)) {
            $parts = $this->textParts($head, $message, $locale, self::TEXT_LIMIT, $deletedAt);

            foreach ($parts as $i => $part) {
                $this->out->text($chat, $part, $i === count($parts) - 1 ? $buttons : null);
            }

            return;
        }

        /* Whose it was, above it: the owner's own or the other side's. */
        $head = SecurityBotOut::join([$head, $this->author($row, $locale)]);

        if (isset(self::CAPTIONED[$kind])) {
            [$method, $field] = self::CAPTIONED[$kind];
            $room = self::CAPTION_LIMIT - mb_strlen((string) $head) - mb_strlen($meta) - 60;
            $params = [
                'chat_id' => $chat,
                'caption' => SecurityBotOut::join([$head, $words !== '' ? SecurityBotOut::quote(SecurityBotOut::cut($words, max(0, $room))) : null, $meta]),
                'parse_mode' => 'HTML',
                'reply_markup' => $buttons,
            ];

            try {
                $this->out->call($method, [...$params, $field => SecurityBotService::file($body)['id']]);
            } catch (BotApiError $e) {
                if ($e->transient) {
                    throw $e;
                }

                /* Telegram will not send it again by its id: our copy, if kept. */
                $path = SecurityBotMedia::path($row);

                if ($path === null || ! $this->uploaded($method, $params, $field, $path)) {
                    $this->notForwarded($chat, $locale, $head, $kind, $e, $words, $meta, $buttons);

                    return;
                }
            }

            /* A long caption: the rest of the words after the file. */
            if ($room > 0 && mb_strlen($words) > $room) {
                foreach (SecurityBotOut::pieces(mb_substr($words, $room - 1), self::TEXT_LIMIT) as $piece) {
                    $this->out->text($chat, SecurityBotOut::quote($piece));
                }
            }

            return;
        }

        /* A sticker, a round video, a contact, a place: the words first, then the thing itself. */
        $this->out->text($chat, SecurityBotOut::join([
            $head,
            $words !== '' ? SecurityBotOut::quote(SecurityBotOut::cut($words, self::TEXT_LIMIT - 300)) : self::described($body, $kind, $locale),
            $meta,
        ]), $buttons);

        try {
            match (true) {
                isset(self::BARE[$kind]) => $this->out->call(self::BARE[$kind][0], ['chat_id' => $chat, self::BARE[$kind][1] => SecurityBotService::file($body)['id']]),
                $kind === 'contact' => $this->out->call('sendContact', [
                    'chat_id' => $chat,
                    'phone_number' => (string) ($body['contact']['phone_number'] ?? ''),
                    'first_name' => (string) ($body['contact']['first_name'] ?? '?'),
                    'last_name' => $body['contact']['last_name'] ?? null,
                ]),
                $kind === 'venue' => $this->out->call('sendVenue', [
                    'chat_id' => $chat,
                    'latitude' => $body['venue']['location']['latitude'] ?? 0,
                    'longitude' => $body['venue']['location']['longitude'] ?? 0,
                    'title' => (string) ($body['venue']['title'] ?? '?'),
                    'address' => (string) ($body['venue']['address'] ?? ''),
                ]),
                $kind === 'location' => $this->out->call('sendLocation', [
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

            $this->notForwarded($chat, $locale, null, $kind, $e, '', null, null);
        }
    }

    /** Our copy of the file sent instead. */
    private function uploaded(string $method, array $params, string $field, string $path): bool
    {
        try {
            $this->out->upload($method, $params, $field, $path, basename($path));

            return true;
        } catch (BotApiError $e) {
            if ($e->transient) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * A text message as one or more messages of at most $size: the head
     * (when alone), the words in a quote, the time line under the last.
     *
     * @param array{row: TelegramSecurityBotUpdate, edited: bool} $message
     *
     * @return list<string>
     */
    private function textParts(?string $head, array $message, string $locale, int $size, ?Carbon $deletedAt): array
    {
        $words = $message['row']->words();
        $meta = '<i>' . $this->meta($message, $locale, $deletedAt) . '</i>';
        $head = SecurityBotOut::join([$head, $this->author($message['row'], $locale)]);
        $room = $size - mb_strlen($head) - mb_strlen($meta) - 60;
        $pieces = SecurityBotOut::pieces($words, max(200, $room));

        if ($pieces === []) {
            return [SecurityBotOut::join([$head, self::described($message['row']->body(), (string) $message['row']->kind, $locale), $meta])];
        }

        $last = count($pieces) - 1;

        return array_map(static fn (string $piece, int $i) => SecurityBotOut::join([
            $i === 0 ? $head : null,
            SecurityBotOut::quote($piece),
            $i === $last ? $meta : null,
        ]), $pieces, array_keys($pieces));
    }

    /** A file Telegram would not take (the owner forbids voices, say): said in words. */
    private function notForwarded(int $chat, string $locale, ?string $head, string $kind, BotApiError $e, string $words, ?string $meta, ?array $buttons): void
    {
        Log::info('Security bot notice: a file not sent again', ['kind' => $kind, 'error' => $e->reason()]);

        $this->out->text($chat, SecurityBotOut::join([
            $head,
            __('security_bot.not_forwarded', ['kind' => __('security_bot.kinds.' . $kind, [], $locale)], $locale),
            $words !== '' ? SecurityBotOut::quote(SecurityBotOut::cut($words, self::TEXT_LIMIT - 400)) : null,
            $meta,
        ]), $buttons);
    }

    /** When the message was written and deleted; edited. */
    private function meta(array $message, string $locale, ?Carbon $deletedAt): string
    {
        $row = $message['row'];

        return implode(' · ', array_filter([
            self::stamp($this->written($row), $locale),
            $deletedAt !== null ? '🗑 ' . self::stamp($deletedAt, $locale, bare: true) : null,
            $message['edited'] ? __('security_bot.edited', [], $locale) : null,
        ]));
    }

    /** Whose message it was, plain to see: "🙋 Вы" or "👤 the other side's name". */
    private function author(TelegramSecurityBotUpdate $row, string $locale): string
    {
        return $row->outgoing === true
            ? __('security_bot.author_own', [], $locale)
            : __('security_bot.author_other', ['name' => SecurityBotOut::e($row->from_name ?: ($row->chat_name ?: '—'))], $locale);
    }

    private function written(TelegramSecurityBotUpdate $row): ?Carbon
    {
        $date = (int) ($row->body()['date'] ?? 0);

        return $date > 0 ? Carbon::createFromTimestamp($date) : $row->created_at;
    }

    /** 12:03 today, 14.12, 12:03 this year, 14.12.2025, 12:03 before. */
    private static function stamp(?Carbon $time, string $locale, bool $bare = false): ?string
    {
        if ($time === null) {
            return null;
        }

        $time = $time->copy()->timezone(config('app.timezone'));
        $when = match (true) {
            $time->isToday() => $time->format('H:i'),
            $time->isCurrentYear() => $time->format('d.m, H:i'),
            default => $time->format('d.m.Y, H:i'),
        };

        return $bare ? $when : '🕓 ' . $when;
    }

    /** Under a notice: the chat itself, the whole chat as a file, silence for it. */
    private function chatButtons(TelegramSecurityBotUpdate $row, string $locale, ?string $username): ?array
    {
        if ($row->chat_id === null) {
            return null;
        }

        return SecurityBotOut::keyboard([
            [
                SecurityBotOut::link(__('security_bot.buttons.open', [], $locale), SecurityBotOut::chatLink($row->chat_id, $username)),
                SecurityBotOut::button(__('security_bot.buttons.export', [], $locale), 'sb:exp:' . $row->chat_id),
            ],
            [SecurityBotOut::button(__('security_bot.buttons.mute', [], $locale), 'sb:mute:' . $row->chat_id)],
        ]);
    }

    private function connectionOf(TelegramSecurityBotUpdate $row): ?TelegramSecurityBotConnection
    {
        return $row->connection_id !== null
            ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first()
            : null;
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

    /** Only words to show (a text, or nothing that could be sent again). */
    private static function isText(TelegramSecurityBotUpdate $row): bool
    {
        return in_array($row->kind, ['text', null], true);
    }

    /** What a message without words or a file to send again was. */
    private static function described(array $body, string $kind, string $locale): string
    {
        return match ($kind) {
            'poll' => __('security_bot.poll', ['question' => SecurityBotOut::e((string) ($body['poll']['question'] ?? ''))], $locale),
            'dice' => (string) ($body['dice']['emoji'] ?? '🎲') . ' ' . (int) ($body['dice']['value'] ?? 0),
            'contact', 'location', 'venue', 'sticker', 'video_note' => '',
            default => '<i>' . __('security_bot.kinds.' . (in_array($kind, ['', 'text', 'other'], true) ? 'other' : $kind), [], $locale) . '</i>',
        };
    }
}
