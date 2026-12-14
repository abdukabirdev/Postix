<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\CrmApiClient;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The CRM login on prod, for the developer (the owner, 12-14, after the
 * CRM refused our login for three days unseen): GET
 * /api/telegram/report/crm-login with the token of TELEGRAM_REPORT_TOKEN
 * as a bearer token (or X-Report-Token); a missing or wrong token gets a
 * 404.
 *
 * Each call logs in to the CRM afresh with the .env login and says what
 * the CRM answered (CrmApiClient::checkLogin) - never the password or the
 * token.
 */
final class CrmLoginReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request, CrmApiClient $crm): JsonResponse
    {
        $this->checkReportToken($request);

        return response()->json($crm->checkLogin(), 200, [], JSON_UNESCAPED_UNICODE);
    }
}
