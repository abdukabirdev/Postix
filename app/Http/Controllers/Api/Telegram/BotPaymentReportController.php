<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotPaymentReport;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bots' payment on prod, for the developer:
 * GET /api/telegram/report/payments with the token of TELEGRAM_REPORT_TOKEN
 * as a bearer token (or X-Report-Token); a missing or wrong token gets a 404.
 *
 * ?orders=0..300 (50): the latest orders with their transactions.
 * ?lines=0..200 (40): how many log lines.
 */
final class BotPaymentReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request, BotPaymentReport $report): JsonResponse
    {
        $this->checkReportToken($request);

        $orders = max(0, min(300, (int) $request->query('orders', 50)));
        $lines = max(0, min(200, (int) $request->query('lines', 40)));

        return response()->json($report->build($orders, $lines), 200, [], JSON_UNESCAPED_UNICODE);
    }
}
