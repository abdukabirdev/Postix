<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\SpamBotCheck;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramAccountSpamCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @SpamBot's answers about our accounts, for the developer: GET
 * /api/telegram/report/spambot with TELEGRAM_REPORT_TOKEN (a wrong or
 * missing token: 404). Every answer of the last days with its words, how
 * it was read, at which stage (panel, before / after an invite session),
 * and the sessions that ended limited after starting free.
 *
 * ?days=1..30 (3), ?limit=1..1000 (300), ?status=free|limited|unknown|failed
 */
final class SpamBotReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request): JsonResponse
    {
        $this->checkReportToken($request);

        $days = max(1, min(30, $request->integer('days', 3)));
        $limit = max(1, min(1000, $request->integer('limit', 300)));
        $status = $request->string('status')->toString();

        $rows = TelegramAccountSpamCheck::query()
            ->where('created_at', '>=', now()->subDays($days))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->limit($limit)
            ->get();

        $latest = SpamBotCheck::latest();

        /* A session free before and limited after, in the same run. */
        $became = $rows->where('stage', TelegramAccountSpamCheck::STAGE_AFTER)
            ->where('status', TelegramAccountSpamCheck::LIMITED)
            ->filter(fn (TelegramAccountSpamCheck $after) => $rows->contains(fn (TelegramAccountSpamCheck $before) => $before->stage === TelegramAccountSpamCheck::STAGE_BEFORE
                && $before->run_id === $after->run_id
                && $before->telegram_account_id === $after->telegram_account_id
                && $before->status !== TelegramAccountSpamCheck::LIMITED))
            ->map(fn (TelegramAccountSpamCheck $row) => ['account_id' => $row->telegram_account_id, 'run_id' => $row->run_id, 'at' => $row->created_at?->toIso8601String(), 'reason' => $row->reason])
            ->values();

        return response()->json([
            'days' => $days,
            'now' => [
                'accounts' => $latest->count(),
                'by_status' => $latest->countBy('status'),
                'by_reason' => $latest->where('status', TelegramAccountSpamCheck::LIMITED)->countBy(fn ($row) => $row->reason ?? 'not_said'),
            ],
            'became_limited' => $became,
            'answers' => $rows->map(fn (TelegramAccountSpamCheck $row) => [
                'id' => $row->id,
                'account_id' => $row->telegram_account_id,
                'at' => $row->created_at?->toIso8601String(),
                'stage' => $row->stage,
                'status' => $row->status,
                'reason' => $row->reason,
                'until' => $row->limited_until?->toDateTimeString(),
                'run_id' => $row->run_id,
                'read_now' => $row->text !== null ? SpamBotCheck::verdict($row->text)['status'] : null,
                'text' => $row->text,
                'error' => $row->error,
            ])->values(),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
