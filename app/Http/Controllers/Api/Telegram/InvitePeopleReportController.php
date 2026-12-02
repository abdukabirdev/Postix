<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\GroupInviteBase;
use App\Application\Telegram\Services\GroupInviteSettings;
use App\Application\Telegram\Services\PeopleActivity;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who of the base is invited, for the developer: GET
 * /api/telegram/report/invite-people with TELEGRAM_REPORT_TOKEN (a wrong
 * or missing token: 404). The panel's choice, the green by when they were
 * online (inactive / slightly active / active / wrote in our groups), the
 * statuses as Telegram gave them, and examples of people who wrote in a
 * group lately while their status says they were not online for days.
 *
 * ?examples=0..50 (5)
 */
final class InvitePeopleReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request, GroupInviteBase $base, GroupInviteSettings $settings): JsonResponse
    {
        $this->checkReportToken($request);

        $examples = max(0, min(50, $request->integer('examples', 5)));
        $config = $settings->current();
        $now = now();

        $kinds = $base->people()->toBase()
            ->where('invite_ok', true)
            ->selectRaw('COALESCE(seen_status, ?) as kind, COUNT(*) as n', ['none'])
            ->groupBy('kind')
            ->pluck('n', 'kind')
            ->map(fn ($n) => (int) $n);

        /* Wrote in the last 3 days, yet the status says 4+ days ago or a week and more. */
        $odd = $base->people()->toBase()
            ->where('last_posted_at', '>=', $now->copy()->subDays(3)->toDateTimeString())
            ->where(fn ($q) => $q
                ->whereIn('seen_status', ['last_week', 'last_month', 'long_ago'])
                ->orWhere(fn ($q) => $q->whereIn('seen_status', ['online', 'offline'])
                    ->where('last_seen_at', '<', $now->copy()->subHours(PeopleActivity::LOW_HOURS)->toDateTimeString())));

        return response()->json([
            'generated_at' => $now->toIso8601String(),
            'invite_who' => $config['invite_who'],
            'hours' => ['active_below' => PeopleActivity::ACTIVE_HOURS, 'inactive_from' => PeopleActivity::LOW_HOURS],
            'green_by_time' => PeopleActivity::whoCounts($base->people()->toBase(), $now),
            'green_by_status' => $kinds,
            'wrote_lately_but_quiet' => [
                'count' => (clone $odd)->count(),
                'examples' => $examples === 0 ? [] : (clone $odd)
                    ->orderByDesc('last_posted_at')
                    ->limit($examples)
                    ->get(['id', 'telegram_user_id', 'username', 'first_name', 'seen_status', 'last_seen_at', 'last_posted_at', 'our_posted_at', 'activity_checked_at'])
                    ->map(fn ($row) => (array) $row)
                    ->all(),
            ],
            'wrote_in_ours' => [
                'count' => $base->people()->toBase()->whereNotNull('our_posted_at')->count(),
                'last_at' => DB::table('telegram_scraped_users')->max('our_posted_at'),
            ],
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
