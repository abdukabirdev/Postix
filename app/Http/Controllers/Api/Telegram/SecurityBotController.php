<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotCommands;
use App\Application\Telegram\SecurityBot\SecurityBotNotifier;
use App\Application\Telegram\SecurityBot\SecurityBotPayments;
use App\Application\Telegram\SecurityBot\SecurityBotPrefs;
use App\Application\Telegram\SecurityBot\SecurityBotService;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\JoinBotSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Http\Controllers\Controller;
use App\Http\Support\ActionPassword;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The panel of the profile bot (Zanjeer Security): the token and switch,
 * the webhook, the profiles the bot is added to, and what came in.
 */
final class SecurityBotController extends Controller
{
    /** The update types behind each filter of the "Incoming" page. */
    public const FILTERS = [
        'messages' => [TelegramSecurityBotUpdate::BUSINESS_MESSAGE],
        'edited' => [TelegramSecurityBotUpdate::BUSINESS_EDITED],
        'deleted' => [TelegramSecurityBotUpdate::BUSINESS_DELETED],
        'connections' => [TelegramSecurityBotUpdate::BUSINESS_CONNECTION],
        'bot' => ['message', 'edited_message', 'callback_query', 'my_chat_member'],
    ];

    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotService $bot,
    ) {}

    /** The bot, what the webhook last saw, and the numbers every page shows. */
    public function show(): JsonResponse
    {
        $current = $this->settings->current();
        $bot = $current['bot'] ?? [];

        $today = TelegramSecurityBotUpdate::query()
            ->where('created_at', '>=', today())
            ->select('type', DB::raw('COUNT(*) as cnt'))
            ->groupBy('type')
            ->pluck('cnt', 'type');

        $profiles = TelegramSecurityBotConnection::query()
            ->select('is_enabled', DB::raw('COUNT(*) as cnt'))
            ->groupBy('is_enabled')
            ->pluck('cnt', 'is_enabled');

        return response()->json([
            'bot' => [
                'connected' => $current['token'] !== null,
                'enabled' => $current['enabled'],
                'token' => JoinBotSettings::mask($current['token']),
                'id' => $bot['id'] ?? null,
                'username' => $bot['username'] ?? null,
                'name' => $bot['name'] ?? null,
                'business' => (bool) ($bot['business'] ?? false),
            ],
            'state' => $this->settings->state(),
            'options' => $this->settings->options(),
            'counts' => [
                'profiles' => (int) $profiles->sum(),
                'profiles_on' => (int) ($profiles[1] ?? 0),
                'messages_today' => (int) ($today[TelegramSecurityBotUpdate::BUSINESS_MESSAGE] ?? 0),
                'updates_today' => (int) $today->sum(),
            ],
            'webhook_url' => SecurityBotService::webhookUrl(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        if ($this->settings->token() === null) {
            return response()->json(['message' => __('driver_check.security_bot.errors.no_bot')], 422);
        }

        /* Off - the profiles' chats are not kept: only with the password (the owner, 12-19). */
        if (! $data['enabled']) {
            ActionPassword::confirm($request, 'security_bot.off');
        }

        $this->settings->setEnabled((bool) $data['enabled']);

        return response()->json(['message' => __('driver_check.security_bot.messages.' . ($data['enabled'] ? 'enabled' : 'disabled'))]);
    }

    /** What the owner is told: deleted messages of the other side, and of their own. */
    public function options(Request $request): JsonResponse
    {
        $data = $request->validate([
            'deleted' => ['required', 'boolean'],
            'own' => ['required', 'boolean'],
        ]);

        /* The deleted-message notices turned off: only with the password. */
        if (! $data['deleted'] && $this->settings->options()['deleted']) {
            ActionPassword::confirm($request, 'security_bot.notices_off');
        }

        $this->settings->saveOptions((bool) $data['deleted'], (bool) $data['own']);

        return response()->json(['message' => __('driver_check.security_bot.messages.saved')]);
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:120', 'regex:/^\s*\d{5,}:[A-Za-z0-9_-]{30,}\s*$/'],
        ], [
            'token.regex' => __('driver_check.security_bot.errors.format'),
        ]);

        /* Another bot in place of the one working: only with the password. */
        if ($this->settings->token() !== null) {
            ActionPassword::confirm($request, 'security_bot.token');
        }

        try {
            $bot = $this->bot->connect(trim($data['token']));
        } catch (DomainException $e) {
            return response()->json(['message' => __('driver_check.security_bot.errors.' . $e->getMessage())], 422);
        } catch (BotApiError $e) {
            return response()->json([
                'message' => $e->getCode() === 401 || $e->getCode() === 404
                    ? __('driver_check.security_bot.errors.invalid')
                    : __('driver_check.security_bot.errors.telegram', ['reason' => $e->reason()]),
            ], 422);
        }

        $message = __('driver_check.security_bot.messages.connected', ['bot' => '@' . $bot['username']]);

        if (! $bot['business']) {
            $message .= ' ' . __('driver_check.security_bot.messages.business_off');
        }

        if ($bot['webhook_error'] !== null) {
            $message .= ' ' . __('driver_check.security_bot.messages.webhook_failed', ['reason' => $bot['webhook_error']]);
        }

        return response()->json(['message' => $message]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        ActionPassword::confirm($request, 'security_bot.disconnect');

        $this->settings->forget();

        return response()->json(['message' => __('driver_check.security_bot.messages.disconnected')]);
    }

    /** The webhook as Telegram has it, and the bot asked again (the business mode). */
    public function webhook(): JsonResponse
    {
        try {
            $info = $this->bot->webhookInfo();
        } catch (BotApiError $e) {
            return response()->json(['webhook' => null, 'error' => $e->reason()]);
        }

        return response()->json([
            'webhook' => $info === null ? null : [...$info, 'expected' => SecurityBotService::webhookUrl()],
            'business' => (bool) ($this->settings->current()['bot']['business'] ?? false),
        ]);
    }

    /** The webhook pointed at our server again. */
    public function setWebhook(): JsonResponse
    {
        if ($this->settings->token() === null) {
            return response()->json(['message' => __('driver_check.security_bot.errors.no_bot')], 422);
        }

        $error = $this->bot->setWebhook();

        return $error === null
            ? response()->json(['message' => __('driver_check.security_bot.messages.webhook_set')])
            : response()->json(['message' => __('driver_check.security_bot.messages.webhook_failed', ['reason' => $error])], 422);
    }

    /** The profiles the bot is added to, with how much came from each. */
    public function profiles(SecurityBotPrefs $prefs): JsonResponse
    {
        $rows = TelegramSecurityBotConnection::query()
            ->with('owner')
            ->orderByDesc('is_enabled')
            ->orderByDesc('last_update_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $numbers = TelegramSecurityBotUpdate::query()
            ->whereIn('connection_id', $rows->pluck('connection_id'))
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
            ->groupBy('connection_id')
            ->select(
                'connection_id',
                DB::raw('COUNT(*) as messages'),
                DB::raw('SUM(CASE WHEN outgoing = 1 THEN 1 ELSE 0 END) as sent'),
                DB::raw('COUNT(DISTINCT chat_id) as chats'),
            )
            ->get()
            ->keyBy('connection_id');

        /* Who pays (BotPayments): until when; the free ones have no row. */
        $paidUntil = TelegramBotSubscription::query()
            ->where('bot', BotPaymentSettings::SECURITY)
            ->whereIn('telegram_user_id', $rows->pluck('user_id'))
            ->pluck('paid_until', 'telegram_user_id');

        return response()->json([
            'profiles' => $rows->map(static function (TelegramSecurityBotConnection $row) use ($numbers, $prefs, $paidUntil): array {
                $count = $numbers->get($row->connection_id);
                $messages = (int) ($count->messages ?? 0);
                $sent = (int) ($count->sent ?? 0);

                return [
                    'id' => $row->id,
                    'connection_id' => $row->connection_id,
                    'user_id' => $row->user_id,
                    'name' => $row->name,
                    'username' => $row->username,
                    'rights' => array_keys(array_filter((array) $row->rights)),
                    'enabled' => $row->is_enabled,
                    'connected_at' => $row->connected_at?->toIso8601String(),
                    'last_update_at' => $row->last_update_at?->toIso8601String(),
                    'welcomed_at' => $row->welcomed_at?->toIso8601String(),
                    'welcome_error' => $row->welcome_error,
                    'messages' => $messages,
                    'sent' => $sent,
                    'received' => $messages - $sent,
                    'chats' => (int) ($count->chats ?? 0),
                    'access' => $row->access ?? SecurityBotAccess::PENDING,
                    /* The panel's status (set by hand, or what the bot's decision means); null - the bot's own. */
                    'status' => SecurityBotAccess::shownStatus($row->owner?->status, $row->access),
                    'status_manual' => $row->owner?->status !== null,
                    'access_at' => $row->access_at?->toIso8601String(),
                    'paid_until' => isset($paidUntil[$row->user_id]) ? Carbon::parse($paidUntil[$row->user_id])->toIso8601String() : null,
                    'agreed_at' => $row->owner?->agreed_at?->toIso8601String(),
                    'requested_at' => $row->requested_at?->toIso8601String(),
                    'request_error' => $row->request_error,
                    'prefs' => $prefs->all($row),
                    'muted' => count($prefs->muted($row)),
                    'language' => $row->locale(),
                    'disconnected_at' => $row->disconnected_at?->toIso8601String(),
                ];
            })->values(),
        ]);
    }

    /**
     * What came in, the newest first: by filter, profile and words;
     * `after` asks only for what came since the row with that id.
     */
    public function inbox(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter' => ['nullable', 'string', 'in:all,' . implode(',', array_keys(self::FILTERS))],
            'connection' => ['nullable', 'string', 'max:128'],
            'search' => ['nullable', 'string', 'max:100'],
            'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:20', 'max:500'],
        ]);

        $query = TelegramSecurityBotUpdate::query()
            ->select(['id', 'update_id', 'type', 'connection_id', 'chat_id', 'chat_name', 'from_id', 'from_name', 'outgoing', 'message_id', 'kind', 'text', 'created_at', 'deleted_at', 'deleted_by', 'notice', 'notified_at', 'notify_error', 'notify_tries', 'warned', 'burst_id', 'media_path', 'media_error'])
            ->orderByDesc('id')
            ->limit((int) ($data['limit'] ?? 100));

        if (isset(self::FILTERS[$data['filter'] ?? ''])) {
            $query->whereIn('type', self::FILTERS[$data['filter']]);
        }

        if (($data['connection'] ?? '') !== '') {
            $query->where('connection_id', $data['connection']);
        }

        if (($data['search'] ?? '') !== '') {
            $words = '%' . addcslashes(trim($data['search']), '%_\\') . '%';
            $query->where(fn ($q) => $q->where('text', 'like', $words)->orWhere('chat_name', 'like', $words)->orWhere('from_name', 'like', $words));
        }

        if ((int) ($data['after'] ?? 0) > 0) {
            $query->where('id', '>', (int) $data['after']);
        }

        $rows = $query->get();

        $profiles = TelegramSecurityBotConnection::query()
            ->whereIn('connection_id', $rows->pluck('connection_id')->filter()->unique())
            ->get(['connection_id', 'name', 'username'])
            ->keyBy('connection_id');

        return response()->json([
            'rows' => $rows->map(static fn (TelegramSecurityBotUpdate $row): array => [
                'id' => $row->id,
                'update_id' => $row->update_id,
                'type' => $row->type,
                'connection_id' => $row->connection_id,
                'profile' => $row->connection_id !== null ? ($profiles->get($row->connection_id)?->name ?? null) : null,
                'chat_id' => $row->chat_id,
                'chat_name' => $row->chat_name,
                'from_id' => $row->from_id,
                'from_name' => $row->from_name,
                'outgoing' => $row->outgoing,
                'message_id' => $row->message_id,
                'kind' => $row->kind,
                'text' => $row->text,
                'created_at' => $row->created_at?->toIso8601String(),
                'deleted_at' => $row->deleted_at?->toIso8601String(),
                'notice' => $row->notice,
                'notified_at' => $row->notified_at?->toIso8601String(),
                'notify_error' => $row->notify_error,
                'notify_tries' => $row->notify_tries,
                'deleted_by' => $row->deleted_by,
                'warned' => $row->warned,
                'burst_id' => $row->burst_id,
                'media' => $row->media_path !== null ? 'saved' : $row->media_error,
            ])->values(),
        ]);
    }

    /** A deletion's notice to the owner, sent again from the panel. */
    public function renotify(TelegramSecurityBotUpdate $securityBotUpdate, SecurityBotNotifier $notifier): JsonResponse
    {
        abort_unless($securityBotUpdate->type === TelegramSecurityBotUpdate::BUSINESS_DELETED, 404);

        $securityBotUpdate->forceFill(['notice' => null, 'notified_at' => null, 'notify_error' => null, 'notify_tries' => 0])->save();
        $notifier->deletion($securityBotUpdate->fresh());

        $row = $securityBotUpdate->fresh();

        return $row->notice === TelegramSecurityBotUpdate::NOTICE_SENT
            ? response()->json(['message' => __('driver_check.security_bot.messages.notice_sent')])
            : response()->json(['message' => __('driver_check.security_bot.messages.notice_failed', [
                'reason' => $row->notify_error ?? __('driver_check.security_bot.inbox.notices.' . ($row->notice ?? 'waiting')),
            ])], 422);
    }

    /**
     * The admin lets a profile in, or shuts it out; its owner hears it
     * from the bot.
     */
    public function access(Request $request, TelegramSecurityBotConnection $securityBotConnection, SecurityBotCommands $commands): JsonResponse
    {
        $data = $request->validate(['allow' => ['required', 'boolean']]);
        $allow = (bool) $data['allow'];

        $commands->changeStatus($securityBotConnection->user_id, $allow ? SecurityBotAccess::STATUS_ALLOWED : SecurityBotAccess::STATUS_DENIED, $request->user()?->getAuthIdentifier());

        return response()->json(['message' => __('driver_check.security_bot.messages.' . ($allow ? 'access_allowed' : 'access_denied'))]);
    }

    /**
     * The person's status set by hand (the owner, 12-19): ban, allowed,
     * denied, waits for the payment - for every profile of theirs.
     */
    public function status(Request $request, TelegramSecurityBotConnection $securityBotConnection, SecurityBotCommands $commands, SecurityBotPayments $payments): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'string', Rule::in(SecurityBotAccess::STATUSES)]]);
        $status = $data['status'];

        /* Waits for the payment with the payment off: nothing to pay with. */
        if ($status === SecurityBotAccess::STATUS_PAY && ! $payments->ready()) {
            return response()->json(['message' => __('driver_check.security_bot.messages.pay_off')], 422);
        }

        $commands->changeStatus($securityBotConnection->user_id, $status, $request->user()?->getAuthIdentifier());

        return response()->json(['message' => __('driver_check.security_bot.messages.status_set', [
            'who' => $securityBotConnection->name ?: 'ID ' . $securityBotConnection->user_id,
            'status' => __('driver_check.security_bot.profiles.statuses.' . $status),
        ])]);
    }

    /** One update as Telegram sent it. */
    public function payload(TelegramSecurityBotUpdate $securityBotUpdate): JsonResponse
    {
        return response()->json(['payload' => $securityBotUpdate->payload]);
    }
}
