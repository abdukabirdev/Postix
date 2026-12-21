<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPeople;
use App\Application\Telegram\Services\SenderBotPosts;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Services\SenderBotStats;
use App\Application\Telegram\Support\BotApiError;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotUser;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * The panel's page «Подписчики» of both bots (the owner, 12-21): everyone
 * of the bot with their status and subscription; the status set for one
 * or for many at once (told to each), time given by hand, the payment
 * asked for (the price sent again). Nothing here needs the password: the
 * everyday work with people.
 *
 * 12-21 later (the owner: "Пользователи и Подписчики объединить в 1
 * страницу"): in the sender bot each person also carries their work - the
 * posts, copies, leads, note, own limits, whether the admin heard of the
 * request (`work`), so the old «Пользователи» list lives here now.
 */
final class BotPeopleController extends Controller
{
    /** At most this many people changed by one press. */
    private const BULK = 500;

    public function __construct(
        private readonly BotPeople $people,
        private readonly BotPayments $payments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $rows = $this->people->list($bot);
        $counts = $this->people->counts($rows);
        $sender = null;

        if ($bot === BotPaymentSettings::SENDER) {
            /* Waiting for the admin's decision: only while the bot does not ask for money (else they pay by themselves). */
            $asking = ! $this->payments->ready($bot);
            $rows = $this->withSenderWork($rows)->map(static fn (array $row): array => [
                ...$row,
                'asks' => $asking && ($row['bot_status'] ?? null) === TelegramSenderBotUser::STATUS_PENDING,
            ]);
            $counts['pending'] = $rows->where('asks', true)->count();
            $sender = $this->senderBot();
        }

        return response()->json([
            'bot' => $bot,
            'pay_ready' => $this->payments->ready($bot),
            'counts' => $counts,
            'people' => $rows->values(),
            'sender' => $sender,
        ]);
    }

    /**
     * The sender bot's people with their work, as the old «Пользователи»
     * page showed it: the ones waiting for the admin first, then the latest.
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $rows
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function withSenderWork(\Illuminate\Support\Collection $rows): \Illuminate\Support\Collection
    {
        $settings = app(SenderBotSettings::class);
        $stats = app(SenderBotStats::class);
        $posts = app(SenderBotPosts::class);
        $today = SenderBotStats::today();

        $users = TelegramSenderBotUser::query()
            ->with('operationUser:id,name')
            ->withCount([
                'posts',
                'posts as active_posts_count' => fn ($q) => $q->where('status', TelegramSenderBotPost::STATUS_ACTIVE),
                'posts as paused_posts_count' => fn ($q) => $q->where('status', TelegramSenderBotPost::STATUS_PAUSED),
                'posts as today_posts_count' => fn ($q) => $q->where('created_at', '>=', $today),
            ])
            ->withMax('posts as last_post_at', 'created_at')
            ->whereIn('id', $rows->pluck('ref')->filter()->all())
            ->get()
            ->keyBy('id');

        $ids = $users->keys()->all();
        $copies = $stats->copiesByUser($ids);
        $copiesToday = $stats->copiesByUser($ids, $today);
        $leads = $stats->leadsByUser($ids);

        return $rows
            ->map(function (array $row) use ($users, $copies, $copiesToday, $leads, $settings, $posts): array {
                $u = $users->get($row['ref'] ?? 0);

                if ($u === null) {
                    return $row;
                }

                return [
                    ...$row,
                    'work' => [
                        'is_admin' => $settings->isAdmin($u->telegram_user_id),
                        'operator' => $u->operationUser?->name,
                        'note' => $u->note,
                        'limit_active' => $u->limit_active,
                        'limit_per_day' => $u->limit_per_day,
                        'limits' => $posts->limitsOf($u),
                        'requested_at' => $u->requested_at?->toIso8601String(),
                        'decided_at' => $u->decided_at?->toIso8601String(),
                        'notified_at' => $u->notified_at?->toIso8601String(),
                        'notify_error' => $u->notify_error,
                        'posts' => $u->posts_count,
                        'active_posts' => $u->active_posts_count,
                        'paused_posts' => $u->paused_posts_count,
                        'today_posts' => $u->today_posts_count,
                        'last_post_at' => $u->last_post_at !== null ? \Illuminate\Support\Carbon::parse($u->last_post_at)->toIso8601String() : null,
                        'copies' => $copies[$u->id] ?? 0,
                        'copies_today' => $copiesToday[$u->id] ?? 0,
                        'leads' => $leads[$u->id] ?? 0,
                    ],
                ];
            })
            ->sortBy(fn (array $row): array => [
                ($row['bot_status'] ?? null) === TelegramSenderBotUser::STATUS_PENDING && ! $this->payments->ready(BotPaymentSettings::SENDER) ? 0 : 1,
                -strtotime((string) ($row['work']['requested_at'] ?? $row['since'] ?? '1970-01-01')),
            ])
            ->values();
    }

    /** The sender bot itself: its name, whether it works, the common limits. @return array<string, mixed> */
    private function senderBot(): array
    {
        $settings = app(SenderBotSettings::class);
        $current = $settings->current();

        return [
            'username' => $current['bot']['username'] ?? null,
            'connected' => $current['token'] !== null,
            'limits' => $settings->limits(),
            'max' => ['active' => SenderBotSettings::MAX_ACTIVE, 'per_day' => SenderBotSettings::MAX_PER_DAY],
        ];
    }

    /** One person: the time given, the payments. */
    public function show(Request $request, int $person): JsonResponse
    {
        $bot = $this->bot($request);
        $row = $this->people->one($bot, $person) ?? abort(404);

        return response()->json([
            'person' => $row,
            'grants' => TelegramBotGrant::query()
                ->with('coupon:id,code')
                ->where('bot', $bot)
                ->where('telegram_user_id', $person)
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(static fn (TelegramBotGrant $grant): array => [
                    'kind' => $grant->kind,
                    'code' => $grant->coupon?->code,
                    'minutes' => $grant->minutes,
                    'until' => $grant->until?->toIso8601String(),
                    'note' => $grant->note,
                    'at' => $grant->created_at?->toIso8601String(),
                ]),
            'orders' => TelegramBotOrder::query()
                ->where('bot', $bot)
                ->where('telegram_user_id', $person)
                ->where('status', '!=', TelegramBotOrder::OPEN)
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(static fn (TelegramBotOrder $order): array => [
                    'id' => $order->id,
                    'amount' => $order->amount,
                    'status' => $order->status,
                    'provider' => $order->provider,
                    'paid_at' => $order->paid_at?->toIso8601String(),
                    'paid_until' => $order->paid_until?->toIso8601String(),
                ]),
        ]);
    }

    /** The status for one or many: each told when it changed. */
    public function status(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:' . self::BULK],
            'ids.*' => ['integer'],
            'status' => ['required', Rule::in(BotPeople::STATUSES)],
        ]);

        if ($data['status'] === BotPeople::PAY && ! $this->payments->ready($bot)) {
            return response()->json(['message' => __('driver_check.bot_people.errors.pay_off')], 422);
        }

        return $this->each($bot, $data['ids'], fn (int $id): ?string => $this->people->setStatus($bot, $id, $data['status'], $request->user()?->getAuthIdentifier()), 'status_set', [
            'status' => __('driver_check.bot_people.statuses.' . $data['status']),
        ]);
    }

    /** Time given by hand: minutes, to one or many on the payment. */
    public function time(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:' . self::BULK],
            'ids.*' => ['integer'],
            'minutes' => ['required', 'integer', 'min:1', 'max:' . (366 * 24 * 60)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->each($bot, $data['ids'], function (int $id) use ($bot, $data, $request): ?string {
            $this->people->give($bot, $id, (int) $data['minutes'], $request->user()?->getAuthIdentifier(), $data['note'] ?? null);

            return null;
        }, 'time_given', ['time' => BotPayments::duration((int) $data['minutes'], 'ru')]);
    }

    /** The price sent again (the panel's «Отправить счёт»). */
    public function offer(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:' . self::BULK],
            'ids.*' => ['integer'],
        ]);

        if (! $this->payments->ready($bot)) {
            return response()->json(['message' => __('driver_check.bot_people.errors.pay_off')], 422);
        }

        return $this->each($bot, $data['ids'], function (int $id) use ($bot): ?string {
            try {
                $this->people->offer($bot, $id);
            } catch (BotApiError $e) {
                return $e->reason();
            }

            return null;
        }, 'offer_sent');
    }

    /**
     * The same for each: how many done, how many not told, why the others
     * were skipped (free, closed ...).
     *
     * @param list<int>                    $ids
     * @param \Closure(int): (string|null) $one  why the person was not told
     */
    private function each(string $bot, array $ids, \Closure $one, string $key, array $replace = []): JsonResponse
    {
        $done = 0;
        $notTold = [];
        $skipped = [];

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            try {
                $reason = $one($id);
                $done++;

                if ($reason !== null) {
                    $notTold[] = $reason;
                }
            } catch (DomainException $e) {
                $skipped[$e->getMessage()] = ($skipped[$e->getMessage()] ?? 0) + 1;
            } catch (\Throwable $e) {
                Log::error('Bot people: not done', ['bot' => $bot, 'user_id' => $id, 'action' => $key, 'error' => $e->getMessage()]);
                $skipped['error'] = ($skipped['error'] ?? 0) + 1;
            }
        }

        $parts = [__('driver_check.bot_people.messages.' . $key, ['count' => $done, ...$replace])];

        if ($notTold !== []) {
            $parts[] = __('driver_check.bot_people.messages.not_told', ['count' => count($notTold), 'reason' => $notTold[0]]);
        }

        foreach ($skipped as $why => $count) {
            $parts[] = __('driver_check.bot_people.skipped.' . $why, ['count' => $count]);
        }

        return response()->json(['message' => implode(' ', $parts), 'done' => $done], $done === 0 && $skipped !== [] ? 422 : 200);
    }

    private function bot(Request $request): string
    {
        $bot = (string) $request->input('bot', $request->query('bot', BotPaymentSettings::SENDER));

        abort_unless(in_array($bot, BotPaymentSettings::BOTS, true), 404);

        return $bot;
    }
}
