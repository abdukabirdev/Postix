<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Ai\AiAddress;
use App\Application\Telegram\Ai\AiChat;
use App\Application\Telegram\Ai\AiOverview;
use App\Application\Telegram\Ai\AiPrompts;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Enums\Drivers\TelegramDriverCheckStatus;
use App\Http\Controllers\Controller;
use App\Application\Telegram\Services\OwnerTakeover;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramClientCheck;
use App\Models\Driver\TelegramDriverCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The AI on prod, for the developer: GET /api/telegram/report/ai with the
 * token of TELEGRAM_REPORT_TOKEN as a bearer token (or X-Report-Token); a
 * missing or wrong token gets a 404.
 *
 * ?calls=0..200 (30): the latest calls with what was asked and answered;
 * ?area=driver_check|penalties|replies|profile|test; ?days=1..30 (1) for the counts.
 * ?person=<id or part of the CRM name>: that person's card from the base and
 * the card the AI reads now (owner, 2026-12-09: "покажи всё о персонаже").
 */
final class AiReportController extends Controller
{
    use ChecksReportToken;

    public function __invoke(Request $request, AiOverview $overview): JsonResponse
    {
        $this->checkReportToken($request);

        $calls = max(0, min(200, (int) $request->query('calls', 30)));
        $days = max(1, min(30, (int) $request->query('days', 1)));
        $area = $request->query('area');
        /* Older calls: ?before=<the smallest id of the last page>. */
        $before = $request->integer('before') ?: null;

        if (is_string($request->query('person')) && trim((string) $request->query('person')) !== '') {
            return response()->json(['people' => $this->person(trim((string) $request->query('person')))], 200, [], JSON_UNESCAPED_UNICODE);
        }

        return response()->json([
            'state' => $overview->state(),
            /* Which prompts were changed on the panel: those do not take a new default from a deploy. */
            'prompts_edited' => array_keys(array_filter(app(AiPrompts::class)->all(), fn (array $prompt): bool => $prompt['edited'])),
            'counts' => $overview->counts(now()->subDays($days - 1)->startOfDay()),
            'spend_period' => $overview->spendSince(now()->subDays($days - 1)->startOfDay()),
            'calls' => $list = ($calls > 0 ? $overview->calls(is_string($area) ? $area : null, null, $calls, $before) : []),
            'next_before' => count($list) === $calls && $list !== [] ? end($list)['id'] : null,
            'driver_checks' => $this->driverChecks(),
            'people' => $this->people(),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * The people of the penalties and the answers as the AI sees them:
     * whether they have a profile, and those the owner is talking with
     * himself now (OwnerTakeover) - nothing automatic writes to them. No
     * phones, no profile texts.
     *
     * @return array<string, mixed>
     */
    private function people(): array
    {
        try {
            $minutes = app(OwnerTakeover::class)->minutes();

            return [
                'owner_quiet_minutes' => $minutes,
                'owner_talking' => OperationUser::query()
                    ->where('owner_wrote_at', '>=', now()->subMinutes(max(1, $minutes)))
                    ->orderByDesc('owner_wrote_at')
                    ->limit(50)
                    ->get(['id', 'name', 'role', 'owner_wrote_at'])
                    ->map(fn (OperationUser $person) => [
                        'id' => $person->id,
                        'name' => $person->name,
                        'role' => $person->roleOrDefault(),
                        'owner_wrote_at' => $person->owner_wrote_at?->toIso8601String(),
                    ])
                    ->all(),
                'with_profile' => OperationUser::query()->whereNotNull('ai_profile')->where('ai_profile', '!=', '')->count(),
                'active' => OperationUser::query()->where('is_active', true)->count(),
            ];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Everyone whose id is $find or whose CRM name holds it (at most 5): what
     * the base keeps on them, how the AI calls them, the card it reads, and
     * their penalties of the last 7 days. No phone, no Telegram id.
     *
     * @return list<array<string, mixed>>|array{error: string}
     */
    private function person(string $find): array
    {
        try {
            $people = OperationUser::query()
                ->when(
                    ctype_digit($find),
                    fn ($query) => $query->whereKey((int) $find),
                    fn ($query) => $query->where('name', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], $find) . '%'),
                )
                ->limit(5)
                ->get();

            return $people->map(fn (OperationUser $person): array => [
                'base' => collect($person->only([
                    'id', 'name', 'role', 'language', 'respectful', 'older', 'younger', 'address', 'personal_answers',
                    'ai_profile', 'telegram_username', 'is_active', 'dm_enabled', ...OperationUser::MESSAGE_SWITCHES,
                    'dm_last_sent_at', 'dm_last_error', 'last_private_message_at', 'owner_wrote_at', 'quiet_until',
                    'created_at', 'updated_at',
                ]))->all(),
                'message_language' => $person->messageLanguage(),
                'ai_sees' => [
                    'woman' => AiAddress::isWoman($person),
                    'older' => AiAddress::older($person),
                    'respectful' => AiAddress::respectful($person),
                    'younger' => AiAddress::younger($person),
                    'call' => AiAddress::callName($person),
                    'card' => app(AiChat::class)->person($person),
                ],
                'penalties_7d' => TelegramClientCheck::query()
                    ->where('operation_user_id', $person->id)
                    ->where('created_at', '>=', now()->subDays(7))
                    ->latest('id')
                    ->limit(100)
                    ->get(['id', 'request_number', 'repeat_number', 'crm_status', 'status', 'reason', 'comment', 'ping_text', 'sent_at', 'created_at'])
                    ->map(fn (TelegramClientCheck $check): array => [
                        'id' => $check->id,
                        'request' => $check->request_number,
                        'repeat' => $check->repeat_number,
                        'crm_status' => $check->crm_status,
                        'status' => $check->status instanceof \BackedEnum ? $check->status->value : $check->status,
                        'reason' => $check->reason,
                        'comment' => $check->comment,
                        'ping' => $check->ping_text,
                        'sent_at' => $check->sent_at?->toIso8601String(),
                        'created_at' => $check->created_at?->toIso8601String(),
                    ])
                    ->all(),
            ])->all();
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * The driver checks around the AI: how many wait (pending / processing,
     * and since when), the jobs of the telegram queue, the latest checks
     * with the AI's part. No phones.
     *
     * @return array<string, mixed>
     */
    private function driverChecks(): array
    {
        try {
            $waiting = TelegramDriverCheck::query()
                ->whereIn('status', [TelegramDriverCheckStatus::Pending->value, TelegramDriverCheckStatus::Processing->value])
                ->where('created_at', '>=', now()->subDays(2))
                ->selectRaw('status, COUNT(*) as total, MIN(updated_at) as oldest')
                ->groupBy('status')
                ->get()
                ->map(fn ($row) => ['status' => $row->status instanceof TelegramDriverCheckStatus ? $row->status->value : $row->status, 'total' => (int) $row->total, 'oldest' => $row->oldest])
                ->all();

            $latest = TelegramDriverCheck::query()
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(fn (TelegramDriverCheck $check) => [
                    'id' => $check->id,
                    'status' => $check->status?->value,
                    'created_at' => $check->created_at?->toIso8601String(),
                    'checked_at' => $check->checked_at?->toIso8601String(),
                    'reported_at' => $check->reported_at?->toIso8601String(),
                    'resolver_result' => data_get($check->telegram_raw, 'resolver_result'),
                    'from_cache' => data_get($check->telegram_raw, 'resolved_from_cache'),
                    'code_score' => data_get($check->telegram_raw, 'name_match.score'),
                    'ai' => data_get($check->telegram_raw, 'name_match.ai'),
                    'error' => $check->error_message ? mb_substr($check->error_message, 0, 200) : null,
                ])
                ->all();

            $jobs = DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as total, MIN(created_at) as oldest')
                ->groupBy('queue')
                ->get()
                ->map(fn ($row) => ['queue' => $row->queue, 'total' => (int) $row->total, 'oldest' => $row->oldest ? date(DATE_ATOM, (int) $row->oldest) : null])
                ->all();

            return ['waiting' => $waiting, 'jobs' => $jobs, 'latest' => $latest];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
