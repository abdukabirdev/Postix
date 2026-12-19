<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Payme's Subscribe API (JSON-RPC 2.0 to checkout.paycom.uz/api), the
 * methods BotCards uses:
 *
 *   cards.create           the card -> its token (X-Auth: the cashier's id only)
 *   cards.get_verify_code  Payme sends the code by SMS (id only)
 *   cards.verify           the code -> the token works (id only)
 *   cards.check            the token works, is recurrent (id:key)
 *   cards.remove           the token forgotten (id:key)
 *   receipts.create        a bill of the month (id:key)
 *   receipts.pay           paid from the token (id:key)
 *   receipts.cancel        a bill not paid, closed (id:key)
 *
 * The card's number passes through here only on its way to Payme: never
 * kept, never written to the log.
 */
final class PaymeSubscribe
{
    /** Payme's receipt state: paid. */
    public const PAID = 4;

    public function __construct(private readonly BotPaymentSettings $settings) {}

    /**
     * @return array<string, mixed> the card (number masked, expire, token, recurrent, verify)
     */
    public function createCard(string $number, string $expire): array
    {
        return (array) ($this->call('cards.create', ['card' => ['number' => $number, 'expire' => $expire], 'save' => true], false)['card'] ?? []);
    }

    /** @return array<string, mixed> sent, phone, wait */
    public function sendCode(string $token): array
    {
        return $this->call('cards.get_verify_code', ['token' => $token], false);
    }

    /** @return array<string, mixed> the card */
    public function verify(string $token, string $code): array
    {
        return (array) ($this->call('cards.verify', ['token' => $token, 'code' => $code], false)['card'] ?? []);
    }

    /** @return array<string, mixed> the card */
    public function check(string $token): array
    {
        return (array) ($this->call('cards.check', ['token' => $token], true)['card'] ?? []);
    }

    public function remove(string $token): void
    {
        $this->call('cards.remove', ['token' => $token], true);
    }

    /**
     * @param array<string, mixed>|null $detail the receipt's lines (fiscal)
     *
     * @return array<string, mixed> the receipt
     */
    public function createReceipt(int $tiyin, int $orderId, ?array $detail): array
    {
        return (array) ($this->call('receipts.create', array_filter([
            'amount' => $tiyin,
            'account' => [BotPaymentSettings::PAYME_FIELD => (string) $orderId],
            'detail' => $detail,
        ], static fn ($value) => $value !== null), true)['receipt'] ?? []);
    }

    /** @return array<string, mixed> the receipt */
    public function pay(string $receiptId, string $token): array
    {
        return (array) ($this->call('receipts.pay', ['id' => $receiptId, 'token' => $token], true)['receipt'] ?? []);
    }

    public function cancel(string $receiptId): void
    {
        $this->call('receipts.cancel', ['id' => $receiptId], true);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the result
     *
     * @throws PaymeSubscribeError Payme's error, or Payme not reached
     */
    private function call(string $method, array $params, bool $withKey): array
    {
        $cash = $this->settings->subscribe();

        if ($cash['id'] === '' || ($withKey && $cash['key'] === '')) {
            throw new PaymeSubscribeError(0, 'not set up');
        }

        try {
            $response = Http::timeout(30)
                ->withHeaders(['X-Auth' => $withKey ? $cash['id'] . ':' . $cash['key'] : $cash['id'], 'Cache-Control' => 'no-cache'])
                ->asJson()
                ->post($cash['url'], ['id' => random_int(1, PHP_INT_MAX), 'method' => $method, 'params' => $params]);
        } catch (Throwable $e) {
            throw new PaymeSubscribeError(0, 'Payme not reached: ' . $e->getMessage());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new PaymeSubscribeError(0, 'Payme answered HTTP ' . $response->status());
        }

        if (is_array($body['error'] ?? null)) {
            $error = $body['error'];
            $message = $error['message'] ?? '';

            if (is_array($message)) {
                $message = $message['ru'] ?? $message['uz'] ?? $message['en'] ?? reset($message);
            }

            throw new PaymeSubscribeError((int) ($error['code'] ?? 0), is_string($message) ? $message : 'error');
        }

        return is_array($body['result'] ?? null) ? $body['result'] : [];
    }
}
