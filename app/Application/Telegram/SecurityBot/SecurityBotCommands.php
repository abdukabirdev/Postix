<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotCoupons;
use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotCoupon;
use App\Models\Telegram\TelegramSecurityBotBurst;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The bot's own chat with a person: the commands and the buttons.
 *
 *   /start     connected or not, and how (a link and a button to the settings)
 *   /settings  the owner's switches, the language, the silenced chats
 *   /deleted   the bin: the week's deleted messages, /deleted <word> searches
 *   /export    a chat with one person as a file
 *   /stop      a pause (no /delete: what is kept stays, the owner of the panel's, 12-14)
 *
 * Buttons (callback data sb:...): under the notices (open, the chat as a
 * file, silence), the warnings (delete the file from the chat), a mass
 * deletion (the file now), the admin's request (let in / not).
 */
final class SecurityBotCommands
{
    /** Raised when the command menu changes: the scheduler sets it again. */
    private const MENU_VERSION = 3;

    private const MENU_KEY = 'security_bot.menu';

    private const COMMANDS = ['start', 'settings', 'deleted', 'export', 'stop', 'language', 'help'];

    /** The bin: deleted within this many days, shown in the chat at most BIN_SHOWN. */
    private const BIN_DAYS = 7;

    private const BIN_SHOWN = 8;

    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotOut $out,
        private readonly SecurityBotPrefs $prefs,
        private readonly SecurityBotAccess $access,
        private readonly SecurityBotNotifier $notifier,
        private readonly SecurityBotBursts $bursts,
        private readonly SecurityBotExport $export,
        private readonly SecurityBotGuard $guard,
        private readonly SecurityBotOnboarding $onboarding,
    ) {}

    /** The command menu in Russian and Uzbek, set once a version. */
    public function ensureMenu(): void
    {
        if ($this->settings->api() === null || TelegramSetting::get(self::MENU_KEY) === self::MENU_VERSION) {
            return;
        }

        try {
            foreach (['ru' => null, 'uz' => 'uz'] as $locale => $language) {
                $this->out->call('setMyCommands', [
                    'commands' => array_map(static fn ($command) => ['command' => $command, 'description' => __('security_bot.commands.' . $command, [], $locale)], self::COMMANDS),
                    'language_code' => $language,
                ]);
            }

            TelegramSetting::set(self::MENU_KEY, self::MENU_VERSION);
        } catch (BotApiError $e) {
            Log::warning('Security bot menu not set', ['error' => $e->reason()]);
        }
    }

    /** A message in the bot's own chat. */
    public function message(TelegramSecurityBotUpdate $row): void
    {
        $body = $row->body();

        if (($body['chat']['type'] ?? null) !== 'private' || $row->chat_id === null || $row->from_id === null) {
            return;
        }

        [$command, $rest] = self::command((string) ($body['text'] ?? ''));
        $from = (array) ($body['from'] ?? []);

        /* The coupon's link (t.me/<bot>?start=cp_CODE): its code, now or after the terms. */
        $code = $command === 'start' ? BotCoupons::fromStart($rest) : null;

        /* The first steps before anything else: the language, what the bot does, the terms. */
        try {
            if ($command === 'language') {
                $this->onboarding->person($row->from_id, $from);
                $this->onboarding->askLanguage($row->chat_id);

                return;
            }

            if (! SecurityBotOnboarding::agreed($row->from_id)) {
                if ($code !== null && $code !== '') {
                    Cache::put(SecurityBotOnboarding::couponKey($row->from_id), $code, now()->addDay());
                }

                $this->onboarding->continue($row->chat_id, $row->from_id, $from);

                return;
            }
        } catch (BotApiError $e) {
            Log::warning('Security bot first steps failed', ['chat' => $row->chat_id, 'error' => $e->reason()]);

            return;
        }

        $connection = $this->ownerOf($row->from_id);
        $locale = $connection?->locale() ?? ($this->onboarding->person($row->from_id, $from)->language ?? self::localeOf($from));
        $chat = $row->chat_id;

        /* A paid month over and not told yet: shut and told now (the sweep would be a few minutes later). */
        if ($connection?->access === SecurityBotAccess::PAID && app(BotPayments::class)->lapse(BotPaymentSettings::SECURITY, $row->from_id)) {
            return;
        }

        try {
            /* A coupon: by its link, after «🎟 Ввести купон», or a code typed as it is. */
            $asked = Cache::pull(self::couponAskKey($row->from_id)) === true;
            $typed = $command === null ? $rest : '';

            if ($code === null && $typed !== '' && ($asked || (BotCoupons::looksLike($typed) && $this->isCoupon($typed)))) {
                $code = $typed;
            }

            if ($code !== null && $code !== '') {
                if (! $this->coupon($chat, $row->from_id, $code, $locale)) {
                    $this->start($chat, $row->from_id, $connection, $locale);
                }

                return;
            }

            if ($command === null || $command === 'start' || $connection === null || ! SecurityBotAccess::granted($connection->access)) {
                $command === 'help' && $connection !== null && SecurityBotAccess::granted($connection->access)
                    ? $this->out->text($chat, __('security_bot.help', [], $locale))
                    : $this->start($chat, $row->from_id, $connection, $locale);

                return;
            }

            match ($command) {
                'settings' => $this->settingsView($chat, $connection),
                'deleted' => $this->bin($chat, $connection, $rest),
                'export' => $this->exportPick($chat, $connection),
                'stop' => $this->pause($chat, $connection),
                default => $this->out->text($chat, __('security_bot.help', [], $locale)),
            };
        } catch (BotApiError $e) {
            Log::warning('Security bot command failed', ['command' => $command, 'chat' => $chat, 'error' => $e->reason()]);
        }
    }

    /** A button pressed. */
    public function callback(TelegramSecurityBotUpdate $row): void
    {
        $query = $row->body();
        $data = (string) ($query['data'] ?? '');
        $queryId = (string) ($query['id'] ?? '');
        $from = (int) ($query['from']['id'] ?? 0);
        $chat = (int) ($query['message']['chat']['id'] ?? $from);
        $messageId = (int) ($query['message']['message_id'] ?? 0);
        $parts = explode(':', $data);

        if (($parts[0] ?? '') !== 'sb' || $from === 0) {
            $this->out->answer($queryId);

            return;
        }

        $action = $parts[1] ?? '';
        $arg = $parts[2] ?? null;
        $who = (array) ($query['from'] ?? []);

        try {
            /* «🎟 Ввести купон» under the price: the next message is the code. */
            if ($action === 'coupon') {
                $this->out->answer($queryId);
                Cache::put(self::couponAskKey($from), true, now()->addMinutes(30));
                $person = $this->onboarding->person($from, $who);
                $this->out->text($chat, __('bot_payments.coupon.ask', [], $person->language ?? 'ru'), ['force_reply' => true, 'input_field_placeholder' => 'CODE']);

                return;
            }

            /* The first steps: anyone, with a profile or not. */
            if (in_array($action, ['lng', 'agree', 'disagree'], true)) {
                match ($action) {
                    'lng' => $this->onboarding->pickLanguage($queryId, $chat, $messageId, $from, $who, (string) $arg),
                    'agree' => $this->onboarding->agree($queryId, $chat, $messageId, $from, $who),
                    default => $this->onboarding->decline($queryId, $chat, $messageId, $from, $who),
                };

                return;
            }

            if ($action === 'acc') {
                $this->decide($queryId, $from, $chat, $messageId, (int) $arg, ($parts[3] ?? '0') === '1');

                return;
            }

            $connection = $this->ownerOf($from);

            if ($connection === null || ! SecurityBotAccess::granted($connection->access)) {
                $this->out->answer($queryId);

                return;
            }

            $locale = $connection->locale();

            match ($action) {
                'set' => $this->toggle($queryId, $chat, $messageId, $connection, (string) $arg),
                'lang' => $this->language($queryId, $chat, $messageId, $connection),
                'settings' => $this->answered($queryId, fn () => $this->settingsView($chat, $connection, $messageId)),
                'muted' => $this->answered($queryId, fn () => $this->mutedView($chat, $messageId, $connection)),
                'unmute' => $this->answered($queryId, function () use ($connection, $arg, $chat, $messageId): void {
                    $this->prefs->mute($connection, (int) $arg, false);
                    $this->mutedView($chat, $messageId, $connection);
                }),
                'mute' => $this->mute($queryId, $connection, (int) $arg),
                'exp' => $this->answered($queryId, fn () => $this->exportChat($chat, $connection, (int) $arg)),
                'bin' => $this->answered($queryId, fn () => $this->binFile($chat, $connection)),
                'burst' => $this->answered($queryId, function () use ($connection, $arg): void {
                    $burst = TelegramSecurityBotBurst::query()->whereKey((int) $arg)->where('connection_id', $connection->connection_id)->first();

                    if ($burst !== null) {
                        $this->bursts->snapshot($burst, $connection);
                    }
                }),
                'rm' => $this->remove($queryId, $chat, $messageId, $connection, (int) $arg, (string) ($query['message']['text'] ?? '')),
                'resume' => $this->answered($queryId, function () use ($connection, $chat, $messageId, $locale): void {
                    $this->prefs->put($connection, 'paused', false);
                    $this->out->edit($chat, $messageId, __('security_bot.resumed', [], $locale));
                }),
                default => $this->out->answer($queryId),
            };
        } catch (BotApiError $e) {
            $this->out->answer($queryId, $e->reason());
            Log::warning('Security bot button failed', ['data' => $data, 'error' => $e->reason()]);
        } catch (\Throwable $e) {
            /*
             * Our own failure (the disk, the database): said to the person,
             * not left with a press that did nothing - on prod a file button
             * stayed silent behind "mkdir(): Permission denied".
             */
            Log::error('Security bot button failed', ['data' => $data, 'error' => $e->getMessage()]);

            try {
                $this->out->text($chat, __('security_bot.button_failed', [], $this->ownerOf($from)?->locale() ?? 'ru'));
            } catch (\Throwable) {
                /* Nothing more to do: the log has it. */
            }
        }
    }

    /**
     * A coupon's code: the time it gives (BotCoupons) - the person told by
     * SecurityBotPayments::granted; refused - said why.
     *
     * @return bool taken (the person is told all); false - refused, the caller goes on
     *
     * @throws BotApiError
     */
    public function coupon(int $chat, int $userId, string $code, string $locale): bool
    {
        $answer = app(BotCoupons::class)->redeem(BotPaymentSettings::SECURITY, $userId, $code);

        if ($answer['result'] === BotCoupons::OK) {
            return true;
        }

        $this->out->text($chat, SecurityBotOut::e(match ($answer['result']) {
            BotCoupons::AGAIN => $answer['until'] !== null && $answer['until']->isFuture()
                ? __('bot_payments.coupon.again', ['until' => BotPayments::when($answer['until'])], $locale)
                : __('bot_payments.coupon.again_over', [], $locale),
            default => __('bot_payments.coupon.' . $answer['result'], [], $locale),
        }));

        return false;
    }

    /**
     * What /start says now - an answer owed since Telegram was out of reach
     * (BotOwedReplies): the first steps, the price, the status.
     */
    public function state(int $chat, int $userId): void
    {
        try {
            if (! SecurityBotOnboarding::agreed($userId)) {
                $this->onboarding->continue($chat, $userId, []);

                return;
            }

            $connection = $this->ownerOf($userId);
            $this->start($chat, $userId, $connection, $connection?->locale() ?? ($this->onboarding->person($userId)->language ?? 'ru'));
        } catch (BotApiError $e) {
            Log::warning('Security bot owed answer failed', ['chat' => $chat, 'error' => $e->reason()]);
        }
    }

    /** «🎟 Ввести купон» was pressed: the next message is the code (half an hour). */
    public static function couponAskKey(int $userId): string
    {
        return 'security_bot:coupon_ask:' . $userId;
    }

    /** A code typed without the button: only taken when such a coupon is there. */
    private function isCoupon(string $text): bool
    {
        return TelegramBotCoupon::query()->where('bot', BotPaymentSettings::SECURITY)->where('code', BotCoupons::normalize($text))->exists();
    }

    /**
     * /start: connected or not, and how. Not connected: the price first for
     * whoever pays (12-21), then how to add the bot.
     *
     * @throws BotApiError
     */
    private function start(int $chat, int $userId, ?TelegramSecurityBotConnection $connection, string $locale): void
    {
        if ($connection === null) {
            $this->onboarding->pitch($chat, $userId, $locale);

            return;
        }

        /* Not let in or the paid month over, with the payment on: the price and the buttons. */
        $payments = app(SecurityBotPayments::class);

        if (in_array($connection->access, [SecurityBotAccess::PENDING, SecurityBotAccess::EXPIRED], true) && $payments->ready()) {
            $payments->offer($connection, $connection->access === SecurityBotAccess::EXPIRED ? 'ended' : 'needed');

            return;
        }

        if ($connection->access === SecurityBotAccess::PENDING) {
            $this->out->text($chat, __('security_bot.pending', [], $locale));

            return;
        }

        if (! SecurityBotAccess::granted($connection->access)) {
            $this->out->text($chat, __('security_bot.denied', [], $locale));

            return;
        }

        $paused = $this->prefs->on($connection, 'paused');
        $this->out->text(
            $chat,
            __('security_bot.start_on', [], $locale) . ($paused ? "\n\n" . __('security_bot.paused_note', [], $locale) : ''),
            $paused ? SecurityBotOut::keyboard([[SecurityBotOut::button(__('security_bot.buttons.resume', [], $locale), 'sb:resume')]]) : null,
        );

        $connection->forceFill(['welcomed_at' => $connection->welcomed_at ?? now(), 'welcome_error' => null])->save();
    }

    /** /settings, or the same message again after a press. @throws BotApiError */
    private function settingsView(int $chat, TelegramSecurityBotConnection $connection, ?int $messageId = null): void
    {
        $locale = $connection->locale();
        $prefs = $this->prefs->all($connection);
        $rows = [];

        foreach (['deleted', 'own', 'edits', 'warnings', 'apk_delete', 'no_reply'] as $key) {
            $rows[] = [SecurityBotOut::button(($prefs[$key] ? '✅ ' : '▫️ ') . __('security_bot.settings.' . $key, [], $locale), 'sb:set:' . $key)];
        }

        $rows[] = [SecurityBotOut::button(($prefs['paused'] ? '⏸ ✅ ' : '⏸ ▫️ ') . __('security_bot.settings.paused', [], $locale), 'sb:set:paused')];
        $rows[] = [SecurityBotOut::button(__('security_bot.settings.muted', ['count' => count($this->prefs->muted($connection))], $locale), 'sb:muted')];
        $rows[] = [SecurityBotOut::button(__('security_bot.settings.language', [], $locale), 'sb:lang')];

        $text = __('security_bot.settings_title', [], $locale);
        $keyboard = SecurityBotOut::keyboard($rows);

        $messageId !== null && $messageId > 0
            ? $this->out->edit($chat, $messageId, $text, $keyboard)
            : $this->out->text($chat, $text, $keyboard);
    }

    /** @throws BotApiError */
    private function toggle(string $queryId, int $chat, int $messageId, TelegramSecurityBotConnection $connection, string $key): void
    {
        if (! in_array($key, SecurityBotPrefs::SWITCHES, true)) {
            $this->out->answer($queryId);

            return;
        }

        $now = $this->prefs->toggle($connection, $key);
        $noRight = $key === 'apk_delete' && $now && ! (bool) ($connection->rights['can_delete_all_messages'] ?? false);

        $this->out->answer($queryId, $noRight ? __('security_bot.need_right', [], $connection->locale()) : null, $noRight);
        $this->settingsView($chat, $connection, $messageId);
    }

    /** @throws BotApiError */
    private function language(string $queryId, int $chat, int $messageId, TelegramSecurityBotConnection $connection): void
    {
        $person = $this->onboarding->person($connection->user_id);
        $person->forceFill(['language' => $connection->locale() === 'ru' ? 'uz' : 'ru'])->save();

        if (array_key_exists('language', (array) ($connection->settings ?? []))) {
            $settings = (array) $connection->settings;
            unset($settings['language']);
            $connection->forceFill(['settings' => $settings])->save();
        }

        $connection->setRelation('owner', $person);
        $this->out->answer($queryId);
        $this->settingsView($chat, $connection, $messageId);
    }

    /** The silenced chats, a press brings one back. @throws BotApiError */
    private function mutedView(int $chat, int $messageId, TelegramSecurityBotConnection $connection): void
    {
        $locale = $connection->locale();
        $muted = $this->prefs->muted($connection);
        $names = $this->names($connection, $muted);
        $rows = array_map(static fn (int $id) => [SecurityBotOut::button('🔔 ' . ($names[$id] ?? 'ID ' . $id), 'sb:unmute:' . $id)], $muted);
        $rows[] = [SecurityBotOut::button(__('security_bot.buttons.back', [], $locale), 'sb:settings')];

        $this->out->edit($chat, $messageId, __($muted === [] ? 'security_bot.muted_empty' : 'security_bot.muted_title', [], $locale), SecurityBotOut::keyboard($rows));
    }

    private function mute(string $queryId, TelegramSecurityBotConnection $connection, int $chatId): void
    {
        $muted = ! $this->prefs->isMuted($connection, $chatId);
        $this->prefs->mute($connection, $chatId, $muted);
        $this->out->answer($queryId, __($muted ? 'security_bot.muted' : 'security_bot.unmuted', [], $connection->locale()), true);
    }

    /** The bin: the week's deleted messages, a word searched. @throws BotApiError */
    private function bin(int $chat, TelegramSecurityBotConnection $connection, string $search): void
    {
        $locale = $connection->locale();
        $search = mb_substr(trim($search), 0, 100);
        $this->prefs->put($connection, 'bin_search', $search);

        $found = $this->binMessages($connection, $search, 500);

        if ($found->isEmpty()) {
            $this->out->text($chat, __($search === '' ? 'security_bot.bin_empty' : 'security_bot.bin_nothing', [], $locale));

            return;
        }

        $lines = [$search === '' ? __('security_bot.bin_title', [], $locale) : __('security_bot.bin_search', ['query' => SecurityBotOut::e($search)], $locale)];

        foreach ($found->take(self::BIN_SHOWN) as $row) {
            $words = $row->words();
            $lines[] = '';
            $lines[] = SecurityBotOut::person($row->chat_id, $row->chat_name) . ' · 🗑 ' . $row->deleted_at?->copy()->timezone(config('app.timezone'))->format('d.m H:i');
            $lines[] = $words !== ''
                ? SecurityBotOut::quote(SecurityBotOut::cut($words, 300))
                : '<i>' . __('security_bot.kinds.' . ($row->kind ?: 'other'), [], $locale) . '</i>';
        }

        if ($found->count() > self::BIN_SHOWN) {
            $lines[] = '';
            $lines[] = '<i>' . __('security_bot.bin_more', ['count' => $found->count() - self::BIN_SHOWN], $locale) . '</i>';
        }

        $this->out->text($chat, implode("\n", $lines), SecurityBotOut::keyboard([[SecurityBotOut::button(__('security_bot.buttons.week', [], $locale), 'sb:bin')]]));
    }

    /** @throws BotApiError */
    private function binFile(int $chat, TelegramSecurityBotConnection $connection): void
    {
        $locale = $connection->locale();
        $search = (string) (($connection->settings ?? [])['bin_search'] ?? '');
        $file = $this->export->messages($connection, $this->binMessages($connection, $search, 3000), __('security_bot.bin_file', [], $locale), $locale, 'deleted_' . now()->format('Y-m-d') . '.html');

        if ($file === null) {
            $this->out->text($chat, __('security_bot.bin_empty', [], $locale));

            return;
        }

        $this->document($chat, $file, strip_tags(__('security_bot.bin_file', [], $locale)) . ' · ' . $file['count']);
    }

    /**
     * The week's deleted messages, newest first, each once (its last version).
     *
     * @return Collection<int, TelegramSecurityBotUpdate>
     */
    private function binMessages(TelegramSecurityBotConnection $connection, string $search, int $limit): Collection
    {
        $own = $this->prefs->on($connection, 'own');

        return TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', now()->subDays(self::BIN_DAYS))
            ->when(! $own, fn ($query) => $query->where(fn ($q) => $q->where('outgoing', false)->orWhereNull('outgoing')))
            ->when($search !== '', fn ($query) => $query->where('text', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderByDesc('id')
            ->limit($limit * 2)
            ->get()
            ->unique(static fn (TelegramSecurityBotUpdate $row) => $row->chat_id . ':' . $row->message_id)
            ->take($limit)
            ->values();
    }

    /** /export: whom. @throws BotApiError */
    private function exportPick(int $chat, TelegramSecurityBotConnection $connection): void
    {
        $locale = $connection->locale();

        $chats = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->whereNotNull('chat_id')
            ->select('chat_id', DB::raw('MAX(id) as last_id'))
            ->groupBy('chat_id')
            ->orderByDesc('last_id')
            ->limit(12)
            ->pluck('chat_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($chats === []) {
            $this->out->text($chat, __('security_bot.export_empty', [], $locale));

            return;
        }

        $names = $this->names($connection, $chats);

        $this->out->text($chat, __('security_bot.export_pick', [], $locale), SecurityBotOut::keyboard(array_map(
            static fn (int $id) => [SecurityBotOut::button('📄 ' . ($names[$id] ?? 'ID ' . $id), 'sb:exp:' . $id)],
            $chats,
        )));
    }

    /** @throws BotApiError */
    private function exportChat(int $chat, TelegramSecurityBotConnection $connection, int $chatId): void
    {
        $locale = $connection->locale();
        $file = $this->export->chat($connection, $chatId, $locale);

        if ($file === null) {
            $this->out->text($chat, __('security_bot.export_none', [], $locale));

            return;
        }

        $name = $this->names($connection, [$chatId])[$chatId] ?? 'ID ' . $chatId;
        $this->document($chat, $file, __('security_bot.export_caption', ['who' => SecurityBotOut::person($chatId, $name), 'count' => $file['count']], $locale));
    }

    /** @throws BotApiError */
    private function pause(int $chat, TelegramSecurityBotConnection $connection): void
    {
        $locale = $connection->locale();
        $this->prefs->put($connection, 'paused', true);

        $this->out->text($chat, __('security_bot.paused', [], $locale), SecurityBotOut::keyboard([[
            SecurityBotOut::button(__('security_bot.buttons.resume', [], $locale), 'sb:resume'),
        ]]));
    }

    /** The dangerous file deleted from the chat, from the warning's button. @throws BotApiError */
    private function remove(string $queryId, int $chat, int $messageId, TelegramSecurityBotConnection $connection, int $rowId, string $shown): void
    {
        $row = TelegramSecurityBotUpdate::query()->whereKey($rowId)->where('connection_id', $connection->connection_id)->first();

        if ($row === null) {
            $this->out->answer($queryId);

            return;
        }

        $error = $this->guard->remove($row, $connection);
        $locale = $connection->locale();

        if ($error !== null) {
            $this->out->answer($queryId, __('security_bot.remove_failed', ['reason' => $error], $locale), true);

            return;
        }

        $this->out->answer($queryId, __('security_bot.removed', [], $locale));
        $this->out->edit($chat, $messageId, SecurityBotOut::e($shown) . "\n\n" . __('security_bot.removed', [], $locale));
    }

    /** The admin let someone in, or not, from the request's buttons. @throws BotApiError */
    private function decide(string $queryId, int $from, int $chat, int $messageId, int $profileId, bool $allow): void
    {
        $connection = TelegramSecurityBotConnection::query()->find($profileId);

        if ($from !== $this->access->adminId() || $connection === null) {
            $this->out->answer($queryId);

            return;
        }

        $this->access->decide($connection, $allow);
        $this->out->answer($queryId, __($allow ? 'security_bot.request_yes' : 'security_bot.request_no', [], 'ru'));

        $this->out->edit($chat, $messageId, __('security_bot.request', [
            'who' => SecurityBotOut::person($connection->user_id, $connection->name),
            'username' => $connection->username !== null ? '@' . SecurityBotOut::e($connection->username) : '',
            'id' => $connection->user_id,
        ], 'ru') . "\n\n" . __($allow ? 'security_bot.request_yes' : 'security_bot.request_no', [], 'ru'));

        $this->tellDecision($connection, $allow);
    }

    /** The owner hears the admin's answer (from the bot or the panel). */
    public function tellDecision(TelegramSecurityBotConnection $connection, bool $allow): void
    {
        if ($allow) {
            $this->notifier->welcome($connection, allowedNow: true);

            return;
        }

        try {
            $this->out->text($connection->ownerChat(), __('security_bot.denied', [], $connection->locale()));
        } catch (BotApiError) {
            /* Nothing more to do: the panel shows the answer. */
        }
    }

    /**
     * The panel sets a person's status (12-19): every profile of theirs
     * takes it, and the person hears it when it changed - with a profile
     * or without one yet (the owner, 12-21: "если человека переводят, он
     * должен узнать"). $by: the panel user.
     *
     * @return string|null why the person was not told (null - told, or nothing to tell)
     */
    public function changeStatus(int $userId, string $status, ?int $by): ?string
    {
        $was = $this->shownOf($userId);
        $wasAccess = ($this->ownerOf($userId) ?? $this->ownerOf($userId, enabledOnly: false))?->access;

        $this->access->setStatus($userId, $status, $by);

        if ($was === $status) {
            return null;
        }

        return $this->tellStatus($userId, $status, $wasAccess);
    }

    /**
     * What the panel shows as the person's status now: set by hand, what
     * the bot decided that means the same, free (ours, the admin), or on
     * the payment.
     */
    public function shownOf(int $userId): string
    {
        $latest = $this->ownerOf($userId) ?? $this->ownerOf($userId, enabledOnly: false);

        return SecurityBotAccess::status($userId)
            ?? SecurityBotAccess::shownStatus(null, $latest?->access)
            ?? (app(SecurityBotPayments::class)->free($userId) ? SecurityBotAccess::STATUS_ALLOWED : SecurityBotAccess::STATUS_PAY);
    }

    /**
     * Let in - the greeting (or how to add the bot); denied - told; on the
     * payment - the price and the buttons, or till when it is paid; banned
     * - nothing, the bot is silent.
     *
     * @return string|null why not told
     */
    private function tellStatus(int $userId, string $status, ?string $wasAccess): ?string
    {
        $connection = $this->ownerOf($userId);
        $chat = $connection?->ownerChat() ?? $userId;
        $locale = $connection?->locale() ?? ($this->onboarding->person($userId)->language ?? 'ru');

        try {
            match ($status) {
                SecurityBotAccess::STATUS_BANNED => null,
                SecurityBotAccess::STATUS_ALLOWED => match (true) {
                    $connection !== null => SecurityBotAccess::granted($wasAccess) ? null : $this->notifier->welcome($connection, allowedNow: true),
                    SecurityBotOnboarding::agreed($userId) => $this->allowedWithout($chat, $locale),
                    default => $this->out->text($chat, __('security_bot.allowed', [], $locale)),
                },
                SecurityBotAccess::STATUS_DENIED => $this->out->text($chat, __('security_bot.denied', [], $locale)),
                default => app(SecurityBotPayments::class)->offerPerson($userId),
            };
        } catch (BotApiError $e) {
            return $e->reason();
        }

        return null;
    }

    /** Let in with no profile yet: said so, then how to add the bot. @throws BotApiError */
    private function allowedWithout(int $chat, string $locale): void
    {
        $this->out->text($chat, __('security_bot.allowed', [], $locale));
        $this->onboarding->howTo($chat, $locale);
    }

    /** @param array{path: string, name: string, count: int} $file @throws BotApiError */
    private function document(int $chat, array $file, string $caption): void
    {
        try {
            $this->out->upload('sendDocument', ['chat_id' => $chat, 'caption' => $caption, 'parse_mode' => 'HTML'], 'document', $file['path'], $file['name']);
        } finally {
            @unlink($file['path']);
        }
    }

    /** The press answered, then the work (a file may take a while). @throws BotApiError */
    private function answered(string $queryId, \Closure $work): void
    {
        $this->out->answer($queryId);
        $work();
    }

    /**
     * The chats' names as last seen.
     *
     * @param list<int> $chatIds
     *
     * @return array<int, string>
     */
    private function names(TelegramSecurityBotConnection $connection, array $chatIds): array
    {
        if ($chatIds === []) {
            return [];
        }

        $names = [];

        TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->whereIn('chat_id', $chatIds)
            ->whereNotNull('chat_name')
            ->orderBy('id')
            ->get(['chat_id', 'chat_name'])
            ->each(function (TelegramSecurityBotUpdate $row) use (&$names): void {
                $names[(int) $row->chat_id] = (string) $row->chat_name;
            });

        return $names;
    }

    /** The profile of the person writing to the bot. */
    private function ownerOf(int $userId, bool $enabledOnly = true): ?TelegramSecurityBotConnection
    {
        return TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->when($enabledOnly, fn ($query) => $query->where('is_enabled', true))
            ->latest('id')
            ->first();
    }

    /** "/deleted@bot word" -> ['deleted', 'word']; not a command -> [null, text]. @return array{0: string|null, 1: string} */
    private static function command(string $text): array
    {
        $text = trim($text);

        if (preg_match('~^/([a-z_]+)(?:@\w+)?(?:\s+(.*))?$~isu', $text, $m) !== 1) {
            return [null, $text];
        }

        return [strtolower($m[1]), trim($m[2] ?? '')];
    }

    private static function localeOf(array $from): string
    {
        return str_starts_with(strtolower((string) ($from['language_code'] ?? '')), 'uz') ? 'uz' : 'ru';
    }
}
