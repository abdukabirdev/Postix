<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Application\Telegram\Services\SenderBotReport;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;

/**
 * The bots' payment on prod, for the developer (GET
 * /api/telegram/report/payments): the cashiers (keys masked), the prices,
 * the latest orders with what Click and Payme did with each, the
 * subscriptions, the log lines. Telegram ids and usernames, no names.
 */
final class BotPaymentReport
{
    public function __construct(private readonly BotPaymentSettings $settings) {}

    /** @return array<string, mixed> */
    public function build(int $orders, int $lines): array
    {
        $paid = static fn ($since) => TelegramBotOrder::query()
            ->where('status', TelegramBotOrder::PAID)
            ->where('paid_at', '>=', $since)
            ->selectRaw('bot, COUNT(*) as orders, SUM(amount) as amount')
            ->groupBy('bot')
            ->get()
            ->mapWithKeys(static fn ($row) => [$row->bot => ['orders' => (int) $row->orders, 'amount' => (int) $row->amount]]);

        return [
            'now' => now()->toIso8601String(),
            'settings' => $this->settings->shown(),
            'paid' => [
                'today' => $paid(now()->startOfDay()),
                'days_7' => $paid(now()->subDays(7)),
                'days_30' => $paid(now()->subDays(30)),
            ],
            'orders_by_status' => TelegramBotOrder::query()
                ->selectRaw('bot, status, COUNT(*) as n')
                ->groupBy('bot', 'status')
                ->get()
                ->groupBy('bot')
                ->map(static fn ($rows) => $rows->mapWithKeys(static fn ($row) => [$row->status => (int) $row->n])),
            'subscriptions' => TelegramBotSubscription::query()
                ->orderByDesc('paid_until')
                ->limit(200)
                ->get()
                ->map(static fn (TelegramBotSubscription $row): array => [
                    'bot' => $row->bot,
                    'user_id' => $row->telegram_user_id,
                    'username' => $row->username,
                    'paid_until' => $row->paid_until->toIso8601String(),
                    'active' => $row->active(),
                    'reminded_for' => $row->reminded_for?->toIso8601String(),
                    'ended_for' => $row->ended_for?->toIso8601String(),
                ])->values(),
            'orders' => TelegramBotOrder::query()
                ->with('transactions')
                ->latest('id')
                ->limit($orders)
                ->get()
                ->map(static fn (TelegramBotOrder $order): array => [
                    'id' => $order->id,
                    'bot' => $order->bot,
                    'user_id' => $order->telegram_user_id,
                    'amount' => $order->amount,
                    'days' => $order->days,
                    'months' => $order->months,
                    'status' => $order->status,
                    'provider' => $order->provider,
                    'provider_transaction_id' => $order->provider_transaction_id,
                    'created_at' => $order->created_at?->toIso8601String(),
                    'paid_at' => $order->paid_at?->toIso8601String(),
                    'paid_from' => $order->paid_from?->toIso8601String(),
                    'paid_until' => $order->paid_until?->toIso8601String(),
                    'refunded_at' => $order->refunded_at?->toIso8601String(),
                    'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                    'transactions' => $order->transactions->map(static fn (TelegramBotTransaction $t): array => [
                        'id' => $t->id,
                        'provider' => $t->provider,
                        'provider_transaction_id' => $t->provider_transaction_id,
                        'status' => $t->status,
                        'amount' => $t->amount,
                        'create_time' => $t->create_time->format('Y-m-d H:i:s.v'),
                        'perform_time' => $t->perform_time?->format('Y-m-d H:i:s.v'),
                        'cancel_time' => $t->cancel_time?->format('Y-m-d H:i:s.v'),
                        'provider_time' => $t->provider_time?->format('Y-m-d H:i:s.v'),
                        'cancel_reason' => $t->cancel_reason,
                        'error_code' => $t->error_code,
                        'error_note' => $t->error_note,
                        'click_paydoc_id' => $t->click_paydoc_id,
                    ])->values(),
                ])->values(),
            'log' => [
                'laravel' => SenderBotReport::grep(storage_path('logs/laravel.log'), '/Click|Payme|Bot payment|payments: /', $lines),
                'schedule' => SenderBotReport::grep(storage_path('logs/schedule.log'), '/bot-payments/i', $lines),
            ],
        ];
    }
}
