<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * The bots' payments as an Excel workbook (the page «Оплата» -> «Скачать
 * Excel»), one bot and one period:
 *
 *   Оплаты     the bills paid in the period (refunded ones too, marked)
 *   Все счета  every bill made in the period, paid or not
 *   Попытки    what Click and Payme did in the period, each try
 *   Подписки   who has paid until when, as it is now
 *
 * Sums in sum, dates as dates, in the panel's language.
 */
final class BotPaymentsExport implements Export, WithMultipleSheets
{
    private const T = 'driver_check.bot_payments.';

    public function __construct(
        private readonly string $bot,
        private readonly Carbon $from,
        private readonly Carbon $to,
    ) {}

    public function sheets(): array
    {
        return [$this->paid(), $this->orders(), $this->tries(), $this->subscriptions()];
    }

    private function paid(): BotPaymentsSheet
    {
        $orders = TelegramBotOrder::query()
            ->where('bot', $this->bot)
            ->whereIn('status', [TelegramBotOrder::PAID, TelegramBotOrder::REFUNDED])
            ->whereBetween('paid_at', [$this->from, $this->to])
            ->orderBy('paid_at')
            ->get();

        return new BotPaymentsSheet(
            __(self::T . 'export.sheets.paid'),
            $this->heads(['order', 'paid_at', 'bot', 'telegram_id', 'name', 'username', 'amount', 'days', 'provider', 'provider_id', 'paid_from', 'paid_until', 'status', 'refunded_at']),
            $orders->map(fn (TelegramBotOrder $order): array => [
                $order->id,
                $this->date($order->paid_at),
                $this->botName(),
                $order->telegram_user_id,
                (string) $order->name,
                $this->handle($order->username),
                $order->amount,
                $order->period('ru'),
                $this->provider($order->provider),
                (string) $order->provider_transaction_id,
                $this->date($order->paid_from),
                $this->date($order->paid_until),
                $this->status($order->status),
                $this->date($order->refunded_at),
            ])->all(),
            [1 => BotPaymentsSheet::DATE, 3 => BotPaymentsSheet::ID, 6 => BotPaymentsSheet::SUM, 10 => BotPaymentsSheet::DATE, 11 => BotPaymentsSheet::DATE, 13 => BotPaymentsSheet::DATE],
        );
    }

    private function orders(): BotPaymentsSheet
    {
        $orders = TelegramBotOrder::query()
            ->where('bot', $this->bot)
            ->whereBetween('created_at', [$this->from, $this->to])
            ->withCount('transactions')
            ->orderBy('id')
            ->get();

        return new BotPaymentsSheet(
            __(self::T . 'export.sheets.orders'),
            $this->heads(['order', 'created_at', 'telegram_id', 'name', 'username', 'amount', 'days', 'status', 'provider', 'paid_at', 'tries']),
            $orders->map(fn (TelegramBotOrder $order): array => [
                $order->id,
                $this->date($order->created_at),
                $order->telegram_user_id,
                (string) $order->name,
                $this->handle($order->username),
                $order->amount,
                $order->period('ru'),
                $this->status($order->status),
                $this->provider($order->provider),
                $this->date($order->paid_at),
                (int) $order->transactions_count,
            ])->all(),
            [1 => BotPaymentsSheet::DATE, 2 => BotPaymentsSheet::ID, 5 => BotPaymentsSheet::SUM, 9 => BotPaymentsSheet::DATE],
        );
    }

    private function tries(): BotPaymentsSheet
    {
        $tries = TelegramBotTransaction::query()
            ->with('order')
            ->whereHas('order', fn ($query) => $query->where('bot', $this->bot))
            ->whereBetween('create_time', [$this->from->format('Y-m-d H:i:s.v'), $this->to->format('Y-m-d H:i:s.v')])
            ->orderBy('id')
            ->get();

        return new BotPaymentsSheet(
            __(self::T . 'export.sheets.tries'),
            $this->heads(['try', 'order', 'provider', 'provider_id', 'try_status', 'amount', 'create_time', 'perform_time', 'cancel_time', 'why', 'click_paydoc_id', 'telegram_id', 'name']),
            $tries->map(fn (TelegramBotTransaction $try): array => [
                $try->id,
                $try->order_id,
                $this->provider($try->provider),
                $try->provider_transaction_id,
                (string) __(self::T . 'orders.states.' . $try->status),
                $try->amount,
                $this->date($try->create_time),
                $this->date($try->perform_time),
                $this->date($try->cancel_time),
                $this->why($try),
                (string) $try->click_paydoc_id,
                $try->order?->telegram_user_id,
                (string) $try->order?->name,
            ])->all(),
            [5 => BotPaymentsSheet::SUM, 6 => BotPaymentsSheet::DATE, 7 => BotPaymentsSheet::DATE, 8 => BotPaymentsSheet::DATE, 11 => BotPaymentsSheet::ID],
        );
    }

    private function subscriptions(): BotPaymentsSheet
    {
        $rows = TelegramBotSubscription::query()->where('bot', $this->bot)->orderByDesc('paid_until')->get();

        $totals = TelegramBotOrder::query()
            ->where('bot', $this->bot)
            ->where('status', TelegramBotOrder::PAID)
            ->selectRaw('telegram_user_id, COUNT(*) as orders, SUM(amount) as amount')
            ->groupBy('telegram_user_id')
            ->get()
            ->keyBy('telegram_user_id');

        return new BotPaymentsSheet(
            __(self::T . 'export.sheets.subscriptions'),
            $this->heads(['telegram_id', 'name', 'username', 'paid_until', 'active', 'payments', 'total', 'first_paid']),
            $rows->map(fn (TelegramBotSubscription $row): array => [
                $row->telegram_user_id,
                (string) $row->name,
                $this->handle($row->username),
                $this->date($row->paid_until),
                (string) __(self::T . 'export.' . ($row->active() ? 'yes' : 'no')),
                (int) ($totals->get($row->telegram_user_id)->orders ?? 0),
                (int) ($totals->get($row->telegram_user_id)->amount ?? 0),
                $this->date($row->created_at),
            ])->all(),
            [0 => BotPaymentsSheet::ID, 3 => BotPaymentsSheet::DATE, 6 => BotPaymentsSheet::SUM, 7 => BotPaymentsSheet::DATE],
        );
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function heads(array $keys): array
    {
        return array_map(static fn (string $key): string => (string) __(self::T . 'export.cols.' . $key), $keys);
    }

    /** A real date for Excel; nothing for none. */
    private function date(?CarbonInterface $time): ?float
    {
        return $time === null ? null : ExcelDate::dateTimeToExcel($time);
    }

    private function botName(): string
    {
        return (string) __(self::T . 'export.bots.' . $this->bot);
    }

    private function status(string $status): string
    {
        return (string) __(self::T . 'orders.statuses.' . $status);
    }

    private function provider(?string $provider): string
    {
        return match ($provider) {
            TelegramBotTransaction::CLICK => 'Click',
            TelegramBotTransaction::PAYME => 'Payme',
            TelegramBotTransaction::PAYME_CARD => 'Payme (карта)',
            default => '',
        };
    }

    private function handle(?string $username): string
    {
        return $username === null || $username === '' ? '' : '@' . $username;
    }

    /** Why a try did not go through: Payme's reason, Click's error. */
    private function why(TelegramBotTransaction $try): string
    {
        if ($try->cancel_reason !== null) {
            $reason = __(self::T . 'orders.reasons.' . $try->cancel_reason);

            return is_string($reason) && ! str_starts_with($reason, self::T) ? $reason : (string) $try->cancel_reason;
        }

        if ($try->error_code !== null) {
            return trim($try->error_code . ' ' . (string) $try->error_note);
        }

        return '';
    }
}
