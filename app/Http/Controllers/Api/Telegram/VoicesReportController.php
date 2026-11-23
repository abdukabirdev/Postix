<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\OwnerMessageBackfill;
use App\Application\Telegram\Services\SenderBotReport;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReportToken;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramOwnerMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The voices and videos for the developer (OwnerMessageLog): what Shohruh
 * sent by hand and what people sent him, with the words written on the
 * panel - read together with the AI journal and the chats. GET
 * /api/telegram/report/voices with the token of TELEGRAM_REPORT_TOKEN as a
 * bearer token (or X-Report-Token); a missing or wrong token gets a 404.
 * No phones, no files.
 *
 * ?days=1..90 (7), ?side=out|in, ?written=1 (only those with words),
 * ?limit=0..500 (100), ?lines=0..200 (30) laravel.log lines about them.
 */
final class VoicesReportController extends Controller
{
    use ChecksReportToken;

    /** How far back the AI's last words to the person are looked for. */
    private const CONTEXT_MINUTES = 120;

    public function __invoke(Request $request): JsonResponse
    {
        $this->checkReportToken($request);

        $days = max(1, min(90, $request->integer('days', 7)));
        $limit = max(0, min(500, $request->integer('limit', 100)));
        $lines = max(0, min(200, $request->integer('lines', 30)));
        $side = in_array($request->query('side'), [TelegramOwnerMessage::DIRECTION_OUT, TelegramOwnerMessage::DIRECTION_IN], true)
            ? $request->query('side')
            : null;

        $since = now()->subDays($days);

        $base = static fn () => TelegramOwnerMessage::query()
            ->where('sent_at', '>=', $since)
            ->when($side !== null, fn ($q) => $q->where('direction', $side));

        $rows = $base()
            ->when($request->boolean('written'), fn ($q) => $q->whereNotNull('transcript'))
            ->with('person')
            ->orderByDesc('sent_at')
            ->limit($limit)
            ->get();

        $spoken = static fn () => $base()->whereIn('kind', TelegramOwnerMessage::SPOKEN);

        return response()->json([
            'days' => $days,
            'summary' => [
                'all' => $base()->count(),
                'spoken' => $spoken()->count(),
                'spoken_out' => $spoken()->where('direction', TelegramOwnerMessage::DIRECTION_OUT)->count(),
                'spoken_in' => $spoken()->where('direction', TelegramOwnerMessage::DIRECTION_IN)->count(),
                'written' => $spoken()->whereNotNull('transcript')->count(),
                'waiting' => $spoken()->whereNull('transcript')->count(),
                'auto_without_file' => $spoken()->where('source', TelegramOwnerMessage::SOURCE_AUTO)->whereNull('file')->count(),
                'last_caught_at' => TelegramOwnerMessage::query()
                    ->where('source', TelegramOwnerMessage::SOURCE_AUTO)
                    ->max('created_at'),
            ],
            /* The search through the chats asked from the panel, per process. */
            'backfill' => app(OwnerMessageBackfill::class)->status(),
            'messages' => $rows->map(fn (TelegramOwnerMessage $row): array => [
                'id' => $row->id,
                'at' => $row->sent_at?->toIso8601String(),
                'direction' => $row->direction,
                'kind' => $row->kind,
                'seconds' => $row->seconds,
                'source' => $row->source,
                'person' => $row->person ? [
                    'id' => $row->person->id,
                    'name' => $row->person->name,
                    'role' => $row->person->roleOrDefault(),
                ] : null,
                'chat_id' => $row->chat_id,
                'message_id' => $row->message_id,
                'reply_to_message_id' => $row->reply_to_message_id,
                'text' => $row->text,
                'transcript' => $row->transcript,
                'has_file' => $row->file !== null,
                'link' => $row->link,
                'ai_before' => $this->aiBefore($row),
            ])->values(),
            'log' => SenderBotReport::grep(
                storage_path('logs/laravel.log'),
                '/(Owner (voice|message)|Incoming voice|Voice log|Voice backfill|voice backfill|Owner wrote by hand)/',
                $lines,
            ),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * What the AI last wrote to the person shortly before.
     */
    private function aiBefore(TelegramOwnerMessage $row): ?string
    {
        if ($row->operation_user_id === null || $row->sent_at === null) {
            return null;
        }

        try {
            $call = TelegramAiCall::query()
                ->where('operation_user_id', $row->operation_user_id)
                ->whereIn('area', ['penalties', 'replies'])
                ->where('used', true)
                ->whereBetween('created_at', [$row->sent_at->copy()->subMinutes(self::CONTEXT_MINUTES), $row->sent_at])
                ->orderByDesc('id')
                ->first();
        } catch (Throwable) {
            return null;
        }

        $text = is_array($call?->answer) ? trim((string) ($call->answer['text'] ?? '')) : '';

        return $text === '' ? null : $text;
    }
}
