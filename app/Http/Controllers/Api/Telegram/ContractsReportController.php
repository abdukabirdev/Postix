<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Contracts\ContractCrm;
use App\Application\Telegram\Contracts\ContractReader;
use App\Application\Telegram\Services\DutyOwners;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramContractMessage;
use App\Models\Telegram\TelegramListener;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The contracts group on prod, for the developer: GET
 * /api/telegram/report/contracts?limit=1..200 with the token of
 * TELEGRAM_REPORT_TOKEN. How far the reading is, how many contracts and
 * answers there are, the latest ones and those to look at, what the CRM took
 * and what it did not. No bank details.
 */
final class ContractsReportController extends Controller
{
    use ChecksReportToken;

    private const COLUMNS = [
        'message_id', 'posted_at', 'company', 'party', 'counterparty', 'contract_number', 'currency', 'manager',
        'answered_at', 'decision', 'prepayment_percent', 'prepayment_minimum', 'vehicle_after_payment',
        'rest_percent', 'rest_due', 'rest_days', 'under_control', 'extra_terms', 'answer_text', 'needs_review',
        'crm_status', 'crm_id', 'crm_error', 'crm_sent_at',
    ];

    public function __invoke(Request $request, ContractReader $reader, ContractCrm $crm, DutyOwners $owners): JsonResponse
    {
        $this->checkReportToken($request);

        $limit = max(1, min(200, (int) $request->query('limit', 20)));

        return response()->json([
            'owner' => $owners->owner(TelegramListener::DUTY_CONTRACTS) ?? 'driver_check',
            'reader' => $reader->state(),
            'crm' => ['configured' => $crm->configured()] + $crm->state() + ['counts' => $crm->counts()],
            'contracts' => TelegramContract::query()->count(),
            'messages' => TelegramContractMessage::query()->count(),
            'by_party' => TelegramContract::query()
                ->selectRaw('party, COUNT(*) as total, COUNT(answered_at) as answered, SUM(needs_review) as to_review')
                ->groupBy('party')
                ->toBase()
                ->get(),
            'latest' => TelegramContract::query()->orderByDesc('message_id')->limit($limit)->get(self::COLUMNS),
            'crm_refused' => TelegramContract::query()->whereIn('crm_status', [ContractCrm::NOT_FOUND, ContractCrm::INVALID, ContractCrm::NO_INN])->orderByDesc('message_id')->limit($limit)->get(['inn', ...self::COLUMNS]),
            'to_review' => TelegramContract::query()->where('needs_review', true)->orderByDesc('message_id')->limit($limit)->get(self::COLUMNS),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
