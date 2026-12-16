<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Payme's Merchant API (JSON-RPC 2.0) for the bots' checkout link: Payme
 * calls /api/telegram/payments/payme with its Authorization header
 * (Basic, "Paycom:<cashier key>").
 *
 *   CheckPerformTransaction  may this order be paid, this amount
 *   CreateTransaction        Payme's transaction made (state 1)
 *   PerformTransaction       the money taken: the order paid (state 2)
 *   CancelTransaction        state 1 -> -1; a done one -> -2, the days taken back
 *   CheckTransaction         where a transaction stands
 *   GetStatement             the transactions of a period
 *   ChangePassword           refused: the key is in .env (PAYME_KEY), Payme keeps the old one
 *   SetFiscalData            the receipt's data, kept
 *
 * The answer is always HTTP 200; amounts are tiyin, times milliseconds. A
 * transaction not done in 12 hours is cancelled with reason 4.
 */
final class PaymeMerchant
{
    /** Payme's timeout for a created transaction, ms (12 hours). */
    public const TIMEOUT = 43_200_000;

    /** Cancel reason: the timeout. */
    private const REASON_TIMEOUT = 4;

    public function __construct(
        private readonly BotPaymentSettings $settings,
        private readonly BotPayments $payments,
    ) {}

    /**
     * @return array<string, mixed> the JSON-RPC answer
     */
    public function handle(?string $authorization, string $body): array
    {
        $request = json_decode($body, true);
        $id = is_array($request) ? ($request['id'] ?? null) : null;

        try {
            if (! is_array($request)) {
                throw new PaymeError(-32700);
            }

            if (! $this->authorized($authorization)) {
                throw new PaymeError(-32504);
            }

            $method = $request['method'] ?? null;
            $params = $request['params'] ?? null;

            if (! is_string($method) || ! is_array($params)) {
                throw new PaymeError(-32600);
            }

            $result = match ($method) {
                'CheckPerformTransaction' => $this->checkPerform($params),
                'CreateTransaction' => $this->create($params),
                'PerformTransaction' => $this->perform($params),
                'CancelTransaction' => $this->cancel($params),
                'CheckTransaction' => $this->check($params),
                'GetStatement' => $this->statement($params),
                'ChangePassword' => $this->changePassword($params),
                'SetFiscalData' => $this->fiscalData($params),
                default => throw new PaymeError(-32601, $method),
            };

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (PaymeError $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $e->toArray()];
        } catch (Throwable $e) {
            Log::error('Payme: call failed', ['method' => $request['method'] ?? null, 'error' => $e->getMessage()]);

            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => (new PaymeError(-32400))->toArray()];
        }
    }

    private function authorized(?string $authorization): bool
    {
        $key = $this->settings->paymeKey();

        if ($key === '' || ! is_string($authorization) || ! str_starts_with($authorization, 'Basic ')) {
            return false;
        }

        $pair = base64_decode(substr($authorization, 6), true);

        if (! is_string($pair) || ! str_contains($pair, ':')) {
            return false;
        }

        [, $password] = explode(':', $pair, 2);

        return hash_equals($key, $password);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function checkPerform(array $params): array
    {
        $order = $this->payableOrder($params);

        $result = ['allow' => true];
        $fiscal = $this->settings->current()['fiscal'];

        /* The receipt's line, when the panel has the product's code (ИКПУ). */
        if ($fiscal['code'] !== '') {
            $result['detail'] = [
                'receipt_type' => 0,
                'items' => [array_filter([
                    'title' => __('bot_payments.receipt.' . $order->bot, ['days' => $order->days], 'ru'),
                    'price' => $order->tiyin(),
                    'count' => 1,
                    'code' => $fiscal['code'],
                    'package_code' => $fiscal['package_code'] !== '' ? $fiscal['package_code'] : null,
                    'vat_percent' => $fiscal['vat'],
                ], static fn ($value) => $value !== null)],
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function create(array $params): array
    {
        $externalId = $this->externalId($params);

        return $this->atomic(function () use ($params, $externalId): array|PaymeError {
            $transaction = $this->transaction($externalId, lock: true);

            if ($transaction !== null) {
                if ($transaction->status !== TelegramBotTransaction::CREATED) {
                    throw new PaymeError(-31008);
                }

                if ($this->timedOut($transaction)) {
                    $this->cancelCreated($transaction, self::REASON_TIMEOUT);

                    /* Returned, not thrown: the cancel has to be kept. */
                    return new PaymeError(-31008);
                }

                return $this->created($transaction);
            }

            $order = $this->payableOrder($params, lock: true);

            /* One Payme try at a time per order; a forgotten one past its 12 hours is let go. */
            $waiting = TelegramBotTransaction::query()
                ->where('order_id', $order->id)
                ->where('provider', TelegramBotTransaction::PAYME)
                ->where('status', TelegramBotTransaction::CREATED)
                ->get();

            foreach ($waiting as $other) {
                if ($this->timedOut($other)) {
                    $this->cancelCreated($other, self::REASON_TIMEOUT);

                    continue;
                }

                throw new PaymeError(-31053, BotPaymentSettings::PAYME_FIELD);
            }

            $now = TelegramBotTransaction::moment();

            /* The amount is the order's own (payableOrder checked Payme's tiyin against it): kept in sum. */
            $transaction = TelegramBotTransaction::query()->create([
                'order_id' => $order->id,
                'provider' => TelegramBotTransaction::PAYME,
                'provider_transaction_id' => $externalId,
                'status' => TelegramBotTransaction::CREATED,
                'amount' => $order->amount,
                'provider_time' => isset($params['time']) && is_numeric($params['time']) ? TelegramBotTransaction::fromMs((int) $params['time']) : $now,
                'create_time' => $now,
            ]);

            return $this->created($transaction);
        });
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function perform(array $params): array
    {
        $externalId = $this->externalId($params);

        return $this->atomic(function () use ($externalId): array|PaymeError {
            $transaction = $this->transaction($externalId, lock: true) ?? throw new PaymeError(-31003);

            if ($transaction->status === TelegramBotTransaction::DONE) {
                return $this->performed($transaction);
            }

            if ($transaction->status !== TelegramBotTransaction::CREATED) {
                throw new PaymeError(-31008);
            }

            if ($this->timedOut($transaction)) {
                $this->cancelCreated($transaction, self::REASON_TIMEOUT);

                return new PaymeError(-31008);
            }

            $order = TelegramBotOrder::query()->whereKey($transaction->order_id)->lockForUpdate()->first() ?? throw new PaymeError(-31008);

            /* Paid by Click meanwhile: Payme has taken the money too, so its days count as well. */
            $transaction->forceFill(['status' => TelegramBotTransaction::DONE, 'perform_time' => TelegramBotTransaction::moment()])->save();
            $this->payments->pay($order, $transaction);

            return $this->performed($transaction);
        });
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function cancel(array $params): array
    {
        $externalId = $this->externalId($params);
        $reason = isset($params['reason']) && is_numeric($params['reason']) ? (int) $params['reason'] : null;

        return DB::transaction(function () use ($externalId, $reason): array {
            $transaction = $this->transaction($externalId, lock: true) ?? throw new PaymeError(-31003);

            if ($transaction->status === TelegramBotTransaction::CREATED) {
                $this->cancelCreated($transaction, $reason);
            } elseif ($transaction->status === TelegramBotTransaction::DONE) {
                $order = TelegramBotOrder::query()->whereKey($transaction->order_id)->lockForUpdate()->first();

                $transaction->forceFill([
                    'status' => TelegramBotTransaction::REFUNDED,
                    'cancel_time' => TelegramBotTransaction::moment(),
                    'cancel_reason' => $reason,
                ])->save();

                if ($order !== null) {
                    $this->payments->refund($order, $transaction);
                }
            }

            return [
                'transaction' => (string) $transaction->id,
                'cancel_time' => TelegramBotTransaction::ms($transaction->cancel_time),
                'state' => $transaction->paymeState(),
            ];
        });
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function check(array $params): array
    {
        $transaction = $this->transaction($this->externalId($params)) ?? throw new PaymeError(-31003);

        return [
            'create_time' => TelegramBotTransaction::ms($transaction->create_time),
            'perform_time' => TelegramBotTransaction::ms($transaction->perform_time),
            'cancel_time' => TelegramBotTransaction::ms($transaction->cancel_time),
            'transaction' => (string) $transaction->id,
            'state' => $transaction->paymeState(),
            'reason' => $transaction->cancel_reason,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{transactions: list<array<string, mixed>>}
     */
    private function statement(array $params): array
    {
        if (! is_numeric($params['from'] ?? null) || ! is_numeric($params['to'] ?? null)) {
            throw new PaymeError(-32600);
        }

        /* The bounds as text to the millisecond: a date bound as itself would lose the milliseconds. */
        $bound = static fn (mixed $ms): string => TelegramBotTransaction::fromMs((int) $ms)->format('Y-m-d H:i:s.v');

        $rows = TelegramBotTransaction::query()
            ->where('provider', TelegramBotTransaction::PAYME)
            ->whereBetween('provider_time', [$bound($params['from']), $bound($params['to'])])
            ->orderBy('provider_time')
            ->get();

        return [
            'transactions' => $rows->map(static fn (TelegramBotTransaction $row): array => [
                'id' => $row->provider_transaction_id,
                'time' => TelegramBotTransaction::ms($row->provider_time),
                'amount' => $row->amount * 100,
                'account' => [BotPaymentSettings::PAYME_FIELD => (string) $row->order_id],
                'create_time' => TelegramBotTransaction::ms($row->create_time),
                'perform_time' => TelegramBotTransaction::ms($row->perform_time),
                'cancel_time' => TelegramBotTransaction::ms($row->cancel_time),
                'transaction' => (string) $row->id,
                'state' => $row->paymeState(),
                'reason' => $row->cancel_reason,
            ])->values()->all(),
        ];
    }

    /**
     * Payme gives the cashier a new key.
     *
     * @param array<string, mixed> $params
     */
    private function changePassword(array $params): never
    {
        /*
         * The key lives in .env (the owner, 12-15) and the site cannot write
         * it: refused, so Payme keeps the old key and the payments go on.
         * A new key is put into PAYME_KEY by hand.
         */
        Log::warning('Payme: a key change refused - the key is set in .env (PAYME_KEY / PAYME_TEST_KEY)');

        throw new PaymeError(-32400);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{success: true}
     */
    private function fiscalData(array $params): array
    {
        $transaction = $this->transaction($this->externalId($params)) ?? throw new PaymeError(-31003);
        $type = is_string($params['type'] ?? null) ? mb_substr($params['type'], 0, 32) : 'receipt';

        $transaction->forceFill(['fiscal' => [...(array) $transaction->fiscal, $type => $params['fiscal_data'] ?? null]])->save();

        return ['success' => true];
    }

    /**
     * The order of the call's account: there, open, its person may pay, the
     * amount its own.
     *
     * @param array<string, mixed> $params
     */
    private function payableOrder(array $params, bool $lock = false): TelegramBotOrder
    {
        $account = is_array($params['account'] ?? null) ? $params['account'] : [];
        $id = is_scalar($account[BotPaymentSettings::PAYME_FIELD] ?? null) ? trim((string) $account[BotPaymentSettings::PAYME_FIELD]) : '';

        $order = ctype_digit($id)
            ? TelegramBotOrder::query()->whereKey((int) $id)->when($lock, static fn ($query) => $query->lockForUpdate())->first()
            : null;

        if ($order === null) {
            throw new PaymeError(-31050, BotPaymentSettings::PAYME_FIELD);
        }

        if ($order->status !== TelegramBotOrder::OPEN) {
            throw new PaymeError(-31051, BotPaymentSettings::PAYME_FIELD);
        }

        if (! is_numeric($params['amount'] ?? null) || (int) $params['amount'] !== $order->tiyin()) {
            throw new PaymeError(-31001);
        }

        if (! $this->payments->target($order->bot)->canPay($order->telegram_user_id)) {
            throw new PaymeError(-31052, BotPaymentSettings::PAYME_FIELD);
        }

        return $order;
    }

    /** @param array<string, mixed> $params */
    private function externalId(array $params): string
    {
        $id = is_scalar($params['id'] ?? null) ? trim((string) $params['id']) : '';

        if ($id === '' || mb_strlen($id) > 64) {
            throw new PaymeError(-32600);
        }

        return $id;
    }

    private function transaction(string $externalId, bool $lock = false): ?TelegramBotTransaction
    {
        return TelegramBotTransaction::query()
            ->where('provider', TelegramBotTransaction::PAYME)
            ->where('provider_transaction_id', $externalId)
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * One call in one DB transaction. An error the work returns (instead
     * of throwing) is thrown after the commit, so what it changed stays -
     * a transaction cancelled by its timeout.
     *
     * @param \Closure(): (array<string, mixed>|PaymeError) $work
     *
     * @return array<string, mixed>
     */
    private function atomic(\Closure $work): array
    {
        $result = DB::transaction($work);

        if ($result instanceof PaymeError) {
            throw $result;
        }

        return $result;
    }

    private function timedOut(TelegramBotTransaction $transaction): bool
    {
        return TelegramBotTransaction::ms(TelegramBotTransaction::moment()) - TelegramBotTransaction::ms($transaction->create_time) > self::TIMEOUT;
    }

    private function cancelCreated(TelegramBotTransaction $transaction, ?int $reason): void
    {
        $transaction->forceFill([
            'status' => TelegramBotTransaction::CANCELLED,
            'cancel_time' => TelegramBotTransaction::moment(),
            'cancel_reason' => $reason,
        ])->save();
    }

    /** @return array{create_time: int, transaction: string, state: int} */
    private function created(TelegramBotTransaction $transaction): array
    {
        return [
            'create_time' => TelegramBotTransaction::ms($transaction->create_time),
            'transaction' => (string) $transaction->id,
            'state' => $transaction->paymeState(),
        ];
    }

    /** @return array{transaction: string, perform_time: int, state: int} */
    private function performed(TelegramBotTransaction $transaction): array
    {
        return [
            'transaction' => (string) $transaction->id,
            'perform_time' => TelegramBotTransaction::ms($transaction->perform_time),
            'state' => $transaction->paymeState(),
        ];
    }
}
