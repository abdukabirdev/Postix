<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\ClickMerchant;
use App\Application\Telegram\Payments\PaymeMerchant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Click's and Payme's calls about the bots' payments, straight to our
 * server (the addresses in BotPaymentSettings):
 *
 *   Click -> https://postixai.uz/api/telegram/payments/click
 *   Payme -> https://postixai.uz/api/telegram/payments/payme
 *
 * Who calls is told by Click's own signature (ClickMerchant) and Payme's
 * cashier key in the Authorization header (PaymeMerchant).
 */
final class BotPaymentWebhookController extends Controller
{
    public function click(Request $request, ClickMerchant $click): JsonResponse
    {
        $answer = $click->handle($request->all());

        Log::info('Click call', [
            'action' => $request->input('action'),
            'order' => $request->input('merchant_trans_id'),
            'click_trans_id' => $request->input('click_trans_id'),
            'their_error' => $request->input('error'),
            'answer' => $answer['error'],
        ]);

        return response()->json($answer);
    }

    public function payme(Request $request, PaymeMerchant $payme): JsonResponse
    {
        $authorization = $request->header('Authorization');
        $answer = $payme->handle(is_string($authorization) ? $authorization : null, $request->getContent());

        Log::info('Payme call', [
            'method' => $request->json('method'),
            'id' => $request->json('params.id'),
            'order' => $request->json('params.account.order_id'),
            'answer' => $answer['error']['code'] ?? 'ok',
        ]);

        /* Payme takes anything but 200 for its own error -32400. */
        return response()->json($answer, 200, [], JSON_UNESCAPED_UNICODE);
    }
}
