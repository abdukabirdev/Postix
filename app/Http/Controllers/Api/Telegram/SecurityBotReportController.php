<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotReport;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The profile bot (Zanjeer Security) on prod, for the developer:
 * GET /api/telegram/report/security-bot with the token of
 * TELEGRAM_REPORT_TOKEN as a bearer token (or X-Report-Token); a missing or
 * wrong token gets a 404.
 *
 * ?lines=0..200 (40): how many log lines about the bot.
 * ?ping=1: a test update sent to the izicrm address, which izicrm hands
 * back here: whether the chain Telegram -> izicrm -> postix works.
 */
final class SecurityBotReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request, SecurityBotReport $report): JsonResponse
    {
        $this->checkReportToken($request);

        $lines = max(0, min(200, (int) $request->query('lines', 40)));

        return response()->json($report->build($lines, $request->boolean('ping')), 200, [], JSON_UNESCAPED_UNICODE);
    }
}
