<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Exports\BotPaymentsExport;
use App\Http\Controllers\Controller;
use App\Http\Support\ActionPassword;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The panel's page «Оплата» (the sender bot's and the profile bot's): the
 * bot's price and switch, its Click cashier (its own, else the shared one)
 * and the one Payme (keys masked), the numbers, the subscriptions, the orders, the
 * Excel workbook.
 */
final class BotPaymentController extends Controller
{
    private const LIST_SIZE = 300;

    public function __construct(
        private readonly BotPaymentSettings $settings,
        private readonly BotPayments $payments,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $paid = static fn ($since) => TelegramBotOrder::query()
            ->where('bot', $bot)
            ->where('status', TelegramBotOrder::PAID)
            ->where('paid_at', '>=', $since);

        $subscriptions = TelegramBotSubscription::query()->where('bot', $bot)->orderByDesc('paid_until')->limit(self::LIST_SIZE)->get();
        $people = $this->payments->target($bot)->people($subscriptions->pluck('telegram_user_id')->all());

        $totals = TelegramBotOrder::query()
            ->where('bot', $bot)
            ->where('status', TelegramBotOrder::PAID)
            ->whereIn('telegram_user_id', $subscriptions->pluck('telegram_user_id'))
            ->selectRaw('telegram_user_id, COUNT(*) as orders, SUM(amount) as amount')
            ->groupBy('telegram_user_id')
            ->get()
            ->keyBy('telegram_user_id');

        return response()->json([
            'bot' => $bot,
            'settings' => $this->settings->shown(),
            'numbers' => [
                'paid_today' => (int) $paid(now()->startOfDay())->sum('amount'),
                'paid_30' => (int) $paid(now()->subDays(30))->sum('amount'),
                'orders_30' => $paid(now()->subDays(30))->count(),
                'active' => TelegramBotSubscription::query()->where('bot', $bot)->where('paid_until', '>', now())->count(),
                'ended' => TelegramBotSubscription::query()->where('bot', $bot)->where('paid_until', '<=', now())->count(),
            ],
            'subscriptions' => $subscriptions->map(static fn (TelegramBotSubscription $row): array => [
                'user_id' => $row->telegram_user_id,
                'name' => $people[$row->telegram_user_id]['name'] ?? $row->name,
                'username' => $people[$row->telegram_user_id]['username'] ?? $row->username,
                'paid_until' => $row->paid_until->toIso8601String(),
                'active' => $row->active(),
                'orders' => (int) ($totals->get($row->telegram_user_id)->orders ?? 0),
                'amount' => (int) ($totals->get($row->telegram_user_id)->amount ?? 0),
            ])->values(),
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate(['status' => ['nullable', Rule::in(TelegramBotOrder::STATUSES)]]);

        $orders = TelegramBotOrder::query()
            ->with('transactions')
            ->where('bot', $bot)
            ->when(($data['status'] ?? null) !== null, static fn ($query) => $query->where('status', $data['status']))
            /* Offers nobody tried to pay are many and say little: only with the filter. */
            ->when(($data['status'] ?? null) === null, static fn ($query) => $query->where(static fn ($w) => $w
                ->where('status', '!=', TelegramBotOrder::OPEN)
                ->orWhereHas('transactions')))
            ->latest('id')
            ->limit(self::LIST_SIZE)
            ->get();

        /* The name as the bot knows it now; the bill's own when the person is gone. */
        $people = $this->payments->target($bot)->people($orders->pluck('telegram_user_id')->unique()->values()->all());

        return response()->json([
            'orders' => $orders->map(static fn (TelegramBotOrder $order): array => [
                'id' => $order->id,
                'user_id' => $order->telegram_user_id,
                'name' => $people[$order->telegram_user_id]['name'] ?? $order->name,
                'username' => $people[$order->telegram_user_id]['username'] ?? $order->username,
                'amount' => $order->amount,
                'days' => $order->days,
                'months' => $order->months,
                'period' => $order->period(in_array(app()->getLocale(), ['ru', 'uz'], true) ? app()->getLocale() : 'ru'),
                'status' => $order->status,
                'provider' => $order->provider,
                'provider_transaction_id' => $order->provider_transaction_id,
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'paid_from' => $order->paid_from?->toIso8601String(),
                'paid_until' => $order->paid_until?->toIso8601String(),
                'refunded_at' => $order->refunded_at?->toIso8601String(),
                'tries' => $order->transactions->map(static fn (TelegramBotTransaction $t): array => [
                    'provider' => $t->provider,
                    'status' => $t->status,
                    'reason' => $t->cancel_reason,
                    'error' => $t->error_code === null ? null : trim($t->error_code . ' ' . (string) $t->error_note),
                    'at' => $t->create_time->toIso8601String(),
                ])->values(),
            ])->values(),
        ]);
    }

    /**
     * The workbook of one bot for a period (BotPaymentsExport): from/to
     * as dates, this month by default.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $from = isset($data['from']) ? Carbon::createFromFormat('Y-m-d', $data['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($data['to']) ? Carbon::createFromFormat('Y-m-d', $data['to'])->endOfDay() : now()->endOfDay();

        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return Excel::download(
            new BotPaymentsExport($bot, $from, $to),
            sprintf('payments-%s-%s-%s.xlsx', $bot, $from->format('Y-m-d'), $to->format('Y-m-d')),
        );
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bots' => ['sometimes', 'array'],
            'bots.*.enabled' => ['sometimes', 'boolean'],
            'bots.*.price' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'bots.*.unit' => ['sometimes', Rule::in(BotPaymentSettings::UNITS)],
            'bots.*.months' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'bots.*.days' => ['sometimes', 'integer', 'min:1', 'max:366'],
            'bots.*.use_click' => ['sometimes', 'boolean'],
            'bots.*.use_payme' => ['sometimes', 'boolean'],
            'remind_days' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'fiscal' => ['sometimes', 'array'],
            'fiscal.code' => ['nullable', 'string', 'max:32'],
            'fiscal.package_code' => ['nullable', 'string', 'max:32'],
            'fiscal.vat' => ['sometimes', 'integer', 'min:0', 'max:100'],
        ]);

        $values = $data;
        $values['bots'] = array_intersect_key((array) ($data['bots'] ?? []), array_flip(BotPaymentSettings::BOTS));

        /* A receipt field sent empty is cleared. The cashiers are in .env, not here. */
        foreach (['code', 'package_code'] as $field) {
            if (isset($values['fiscal']) && array_key_exists($field, $values['fiscal']) && $values['fiscal'][$field] === null) {
                $values['fiscal'][$field] = '';
            }
        }

        /*
         * Click or Payme switched off for a bot (the owner, 12-21): never the
         * last way that works while the bot asks for money - the bot would
         * then let everyone in for free. That is the payment's own switch.
         */
        $switchedOff = static fn (array $now, array $one, string $key): bool => $now[$key] && array_key_exists($key, $one) && ! filter_var($one[$key], FILTER_VALIDATE_BOOLEAN);

        foreach ($values['bots'] as $bot => $one) {
            $now = $this->settings->bot($bot);
            $one = (array) $one;

            if (! $switchedOff($now, $one, 'use_click') && ! $switchedOff($now, $one, 'use_payme')) {
                continue;
            }

            $useClick = filter_var($one['use_click'] ?? $now['use_click'], FILTER_VALIDATE_BOOLEAN);
            $usePayme = filter_var($one['use_payme'] ?? $now['use_payme'], FILTER_VALIDATE_BOOLEAN);
            $enabled = filter_var($one['enabled'] ?? $now['enabled'], FILTER_VALIDATE_BOOLEAN);

            if ($enabled && $this->settings->ready($bot) && ! $this->settings->works($bot, $useClick, $usePayme)) {
                return response()->json(['message' => __('driver_check.bot_payments.messages.methods_last')], 422);
            }
        }

        /* A bot's payment switched off (everyone in for free), Click or Payme switched off, its price or term changed: only with the password (the owner, 12-19, 12-21). */
        $touched = collect($values['bots'])->filter(function (mixed $one, string $bot) use ($switchedOff): bool {
            $now = $this->settings->bot($bot);
            $one = (array) $one;

            return $switchedOff($now, $one, 'enabled')
                || $switchedOff($now, $one, 'use_click')
                || $switchedOff($now, $one, 'use_payme')
                || (array_key_exists('price', $one) && (int) $one['price'] !== $now['price'])
                || (array_key_exists('unit', $one) && $one['unit'] !== $now['unit'])
                || (array_key_exists('months', $one) && (int) $one['months'] !== $now['months'])
                || (array_key_exists('days', $one) && (int) $one['days'] !== $now['days']);
        });

        if ($touched->isNotEmpty()) {
            ActionPassword::confirm($request, 'bot_payments.price', ['bots' => $touched->keys()->all(), 'changes' => $values['bots']]);
        }

        $this->settings->save($values);

        $warning = collect(BotPaymentSettings::BOTS)->first(fn (string $bot) => $this->settings->bot($bot)['enabled'] && ! $this->settings->ready($bot));

        return response()->json([
            'message' => __('driver_check.bot_payments.messages.' . ($warning !== null ? 'saved_not_ready' : 'saved')),
            'settings' => $this->settings->shown(),
        ]);
    }

    private function bot(Request $request): string
    {
        $bot = (string) $request->query('bot', BotPaymentSettings::SENDER);

        abort_unless(in_array($bot, BotPaymentSettings::BOTS, true), 404);

        return $bot;
    }
}
