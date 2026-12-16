<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Click's Shop API for the bots' payment link (click-button): Click asks
 * Prepare (action 0) before taking the money and Complete (action 1) after,
 * both to one address (/api/telegram/payments/click). The order is
 * merchant_trans_id - the link's transaction_param.
 *
 * The signature, as Click's own library checks it:
 *   md5(click_trans_id . service_id . secret_key . merchant_trans_id
 *       . (action 1 ? merchant_prepare_id : '') . amount . action . sign_time)
 *
 * A negative `error` in Complete is Click saying the payment failed: the
 * transaction is cancelled and -9 goes back.
 *
 * Each bot has its own Click cashier (BotPaymentSettings): the call's
 * service_id tells which, its secret checks the signature, and only that
 * bot's orders are found - a bill of the other bot is "no such order".
 */
final class ClickMerchant
{
    public const SUCCESS = 0;

    public const SIGN_FAILED = -1;

    public const BAD_AMOUNT = -2;

    public const NO_ACTION = -3;

    public const ALREADY_PAID = -4;

    public const NO_ORDER = -5;

    public const NO_TRANSACTION = -6;

    public const BAD_REQUEST = -8;

    public const CANCELLED = -9;

    private const NOTES = [
        self::SUCCESS => 'Success',
        self::SIGN_FAILED => 'SIGN CHECK FAILED!',
        self::BAD_AMOUNT => 'Incorrect parameter amount',
        self::NO_ACTION => 'Action not found',
        self::ALREADY_PAID => 'Already paid',
        self::NO_ORDER => 'User does not exist',
        self::NO_TRANSACTION => 'Transaction does not exist',
        self::BAD_REQUEST => 'Error in request from click',
        self::CANCELLED => 'Transaction cancelled',
    ];

    /** @var list<string> the bots of the cashier that called (one call at a time) */
    private array $bots = [];

    private const REQUIRED = ['click_trans_id', 'service_id', 'click_paydoc_id', 'merchant_trans_id', 'amount', 'action', 'sign_time', 'sign_string'];

    public function __construct(
        private readonly BotPaymentSettings $settings,
        private readonly BotPayments $payments,
    ) {}

    /**
     * @param array<string, mixed> $request Click's fields as they came
     *
     * @return array<string, int|string>
     */
    public function handle(array $request): array
    {
        $field = static fn (string $name): string => is_scalar($request[$name] ?? null) ? trim((string) $request[$name]) : '';

        foreach (self::REQUIRED as $name) {
            if ($field($name) === '') {
                return $this->answer($request, self::BAD_REQUEST);
            }
        }

        $action = $field('action');

        if ($action === '1' && $field('merchant_prepare_id') === '') {
            return $this->answer($request, self::BAD_REQUEST);
        }

        /* The bots on this service id's cashier: none - not our cashier. */
        $this->bots = $this->settings->clickBots($field('service_id'));

        if ($this->bots === []) {
            Log::warning('Click: unknown service_id', ['service_id' => $field('service_id'), 'order' => $field('merchant_trans_id')]);

            return $this->answer($request, self::BAD_REQUEST);
        }

        if (! $this->signed($request, $action)) {
            Log::warning('Click: wrong signature', ['click_trans_id' => $field('click_trans_id'), 'order' => $field('merchant_trans_id')]);

            return $this->answer($request, self::SIGN_FAILED);
        }

        return match ($action) {
            '0' => $this->prepare($request),
            '1' => $this->complete($request),
            default => $this->answer($request, self::NO_ACTION),
        };
    }

    /** @param array<string, mixed> $request */
    private function signed(array $request, string $action): bool
    {
        $value = static fn (string $name): string => is_scalar($request[$name] ?? null) ? trim((string) $request[$name]) : '';

        /* The secret of the cashier with this service id (the bots on it share it). */
        foreach (array_unique(array_map(fn (string $bot): string => $this->settings->click($bot)['secret_key'], $this->bots)) as $secret) {
            $sign = md5(
                $value('click_trans_id')
                . $value('service_id')
                . $secret
                . $value('merchant_trans_id')
                . ($action === '1' ? $value('merchant_prepare_id') : '')
                . $value('amount')
                . $action
                . $value('sign_time')
            );

            if ($secret !== '' && hash_equals($sign, strtolower($value('sign_string')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Before the money: the order is there, open, of this amount, and its
     * person may pay. A transaction is kept; its id is merchant_prepare_id.
     *
     * @param array<string, mixed> $request
     */
    private function prepare(array $request): array
    {
        $order = $this->order($request);

        if ($order === null) {
            return $this->answer($request, self::NO_ORDER);
        }

        if ($order->status === TelegramBotOrder::PAID) {
            return $this->answer($request, self::ALREADY_PAID);
        }

        if ($order->status !== TelegramBotOrder::OPEN) {
            return $this->answer($request, self::CANCELLED);
        }

        if (! $this->sameAmount($request, $order)) {
            return $this->answer($request, self::BAD_AMOUNT);
        }

        if (! $this->payments->target($order->bot)->canPay($order->telegram_user_id)) {
            return $this->answer($request, self::NO_ORDER);
        }

        $transaction = TelegramBotTransaction::query()->firstOrCreate(
            ['provider' => TelegramBotTransaction::CLICK, 'provider_transaction_id' => trim((string) $request['click_trans_id'])],
            [
                'order_id' => $order->id,
                'status' => TelegramBotTransaction::CREATED,
                'amount' => $order->amount,
                'create_time' => TelegramBotTransaction::moment(),
                'click_paydoc_id' => mb_substr(trim((string) $request['click_paydoc_id']), 0, 64),
            ],
        );

        if ($transaction->order_id !== $order->id) {
            return $this->answer($request, self::BAD_REQUEST);
        }

        return match ($transaction->status) {
            TelegramBotTransaction::DONE => $this->answer($request, self::ALREADY_PAID),
            TelegramBotTransaction::CANCELLED, TelegramBotTransaction::REFUNDED => $this->answer($request, self::CANCELLED),
            default => $this->answer($request, self::SUCCESS, ['merchant_prepare_id' => $transaction->id, 'merchant_confirm_id' => $transaction->id]),
        };
    }

    /**
     * After the money: Click's error < 0 cancels; otherwise the order is
     * paid and the person let in.
     *
     * @param array<string, mixed> $request
     */
    private function complete(array $request): array
    {
        return DB::transaction(function () use ($request): array {
            $transaction = TelegramBotTransaction::query()
                ->where('provider', TelegramBotTransaction::CLICK)
                ->whereKey((int) $request['merchant_prepare_id'])
                ->lockForUpdate()
                ->first();

            if ($transaction === null || $transaction->provider_transaction_id !== trim((string) $request['click_trans_id'])) {
                return $this->answer($request, self::NO_TRANSACTION);
            }

            $order = TelegramBotOrder::query()->whereKey($transaction->order_id)->lockForUpdate()->first();

            if ($order === null || (string) $order->id !== trim((string) $request['merchant_trans_id']) || ! in_array($order->bot, $this->bots, true)) {
                return $this->answer($request, self::NO_ORDER);
            }

            $ids = ['merchant_prepare_id' => $transaction->id, 'merchant_confirm_id' => $transaction->id];

            if ($transaction->status === TelegramBotTransaction::DONE) {
                return $this->answer($request, self::ALREADY_PAID, $ids);
            }

            if ($transaction->status !== TelegramBotTransaction::CREATED) {
                return $this->answer($request, self::CANCELLED, $ids);
            }

            $error = (int) ($request['error'] ?? 0);
            $failed = $error < 0;

            /* Paid already by the other cashier, or the offer closed: Click gives the money back. */
            $refusal = match (true) {
                $order->status === TelegramBotOrder::PAID => self::ALREADY_PAID,
                $order->status !== TelegramBotOrder::OPEN => self::CANCELLED,
                ! $this->sameAmount($request, $order) => self::BAD_AMOUNT,
                default => null,
            };

            if ($failed || $refusal !== null) {
                $note = trim((string) ($request['error_note'] ?? ''));

                $transaction->forceFill([
                    'status' => TelegramBotTransaction::CANCELLED,
                    'cancel_time' => TelegramBotTransaction::moment(),
                    /* Click's own error; else why we refused it, in Click's words. */
                    'error_code' => $failed ? $error : $refusal,
                    'error_note' => $failed ? ($note === '' ? null : mb_substr($note, 0, 255)) : self::NOTES[$refusal],
                ])->save();

                if ($failed) {
                    Log::info('Click: payment failed on their side', ['order' => $order->id, 'error' => $error, 'note' => $note]);
                }

                return $this->answer($request, $refusal ?? self::CANCELLED, $ids);
            }

            $transaction->forceFill(['status' => TelegramBotTransaction::DONE, 'perform_time' => TelegramBotTransaction::moment()])->save();
            $this->payments->pay($order, $transaction);

            return $this->answer($request, self::SUCCESS, $ids);
        });
    }

    /** @param array<string, mixed> $request */
    private function order(array $request): ?TelegramBotOrder
    {
        $id = trim((string) $request['merchant_trans_id']);

        /* Only the bills of this cashier's bots. */
        return ctype_digit($id) ? TelegramBotOrder::query()->whereIn('bot', $this->bots)->find((int) $id) : null;
    }

    /** @param array<string, mixed> $request */
    private function sameAmount(array $request, TelegramBotOrder $order): bool
    {
        $amount = trim((string) ($request['amount'] ?? ''));

        return is_numeric($amount) && abs((float) $amount - $order->amount) < 0.01;
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, int> $ids
     *
     * @return array<string, int|string>
     */
    private function answer(array $request, int $error, array $ids = []): array
    {
        $echo = static fn (string $name): int|string => is_scalar($request[$name] ?? null)
            ? (ctype_digit((string) $request[$name]) ? (int) $request[$name] : (string) $request[$name])
            : 0;

        return [
            'click_trans_id' => $echo('click_trans_id'),
            'merchant_trans_id' => (string) ($request['merchant_trans_id'] ?? ''),
            'merchant_prepare_id' => $ids['merchant_prepare_id'] ?? 0,
            'merchant_confirm_id' => $ids['merchant_confirm_id'] ?? 0,
            'error' => $error,
            'error_note' => self::NOTES[$error] ?? 'Error',
        ];
    }
}
