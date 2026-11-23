<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\OwnerMessageBackfill;
use App\Application\Telegram\Services\OwnerMessageLog;
use App\Http\Controllers\Controller;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramOwnerMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Behind Driver Check > ИИ > Голосовые: what he sent by hand
 * (OwnerMessageLog), his voices and videos and the people's to him, to
 * listen to and write down, and the ones added on the panel by hand (a
 * link and the words).
 *
 * Access: the `role:driverCheck,superadmin` route group.
 */
final class AiOwnerMessageController extends Controller
{
    private const LIMIT = 50;

    /** How far back the AI's last words to the person are shown next to his message. */
    private const CONTEXT_MINUTES = 120;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'show' => ['nullable', Rule::in(['todo', 'voices', 'all'])],
            'side' => ['nullable', Rule::in([TelegramOwnerMessage::DIRECTION_OUT, TelegramOwnerMessage::DIRECTION_IN])],
            'person' => ['nullable', 'integer', 'min:1'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);

        $side = $validated['side'] ?? null;

        $query = $this->filtered($validated['show'] ?? 'todo', isset($validated['person']) ? (int) $validated['person'] : null, $side)
            ->with('person')
            ->orderByDesc('id')
            ->limit(self::LIMIT);

        if (isset($validated['before'])) {
            $query->where('id', '<', (int) $validated['before']);
        }

        $rows = $query->get();

        return response()->json([
            'data' => $this->rows($rows),
            'more' => $rows->count() === self::LIMIT,
            'counts' => [
                'todo' => $this->filtered('todo', null, $side)->count(),
                'voices' => $this->filtered('voices', null, $side)->count(),
                'all' => $this->filtered('all', null, $side)->count(),
            ],
            'backfill' => $this->backfill(),
            'people' => OperationUser::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (OperationUser $person) => ['id' => $person->id, 'name' => $person->name])
                ->values(),
        ]);
    }

    /**
     * The words of a voice, and/or its link.
     */
    public function update(Request $request, TelegramOwnerMessage $message): JsonResponse
    {
        $validated = $request->validate([
            'transcript' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'link' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (array_key_exists('transcript', $validated)) {
            $transcript = trim((string) $validated['transcript']);
            $message->transcript = $transcript === '' ? null : $transcript;
            $message->transcribed_at = $transcript === '' ? null : now();
        }

        if (array_key_exists('link', $validated)) {
            $link = trim((string) $validated['link']);
            $message->link = $link === '' ? null : $link;
        }

        $message->save();

        return response()->json(['data' => $this->rows(collect([$message->load('person')]))[0]]);
    }

    /**
     * A voice the system did not catch (sent before it listened, from
     * another phone...): who it went to, the link, what he said.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operation_user_id' => ['nullable', 'integer', Rule::exists('operation_users', 'id')],
            'transcript' => ['required', 'string', 'max:5000'],
            'link' => ['nullable', 'string', 'max:500'],
            'sent_at' => ['nullable', 'date'],
        ]);

        $message = TelegramOwnerMessage::query()->create([
            'operation_user_id' => $validated['operation_user_id'] ?? null,
            'kind' => TelegramOwnerMessage::KIND_VOICE,
            'source' => TelegramOwnerMessage::SOURCE_MANUAL,
            'link' => trim((string) ($validated['link'] ?? '')) ?: null,
            'transcript' => trim($validated['transcript']),
            'transcribed_at' => now(),
            'sent_at' => isset($validated['sent_at']) ? Carbon::parse($validated['sent_at']) : now(),
        ]);

        return response()->json(['data' => $this->rows(collect([$message->load('person')]))[0]], 201);
    }

    /**
     * "Найти за N дней": the chats are read back by the processes holding
     * the accounts (OwnerMessageBackfill); the page shows how far they got.
     */
    public function backfillStart(Request $request, OwnerMessageBackfill $backfill): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:' . OwnerMessageBackfill::MAX_DAYS],
        ]);

        $backfill->request((int) ($validated['days'] ?? 7));

        return response()->json(['data' => $this->backfill()]);
    }

    public function destroy(TelegramOwnerMessage $message): JsonResponse
    {
        if ($message->file !== null) {
            @unlink(OwnerMessageLog::path($message->file));
        }

        $message->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * The voice or round video itself, for the panel's player.
     */
    public function file(TelegramOwnerMessage $message): BinaryFileResponse
    {
        abort_if($message->file === null, 404);

        $path = OwnerMessageLog::path($message->file);

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => str_ends_with($message->file, '.mp4') ? 'video/mp4' : 'audio/ogg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * The last search through the chats, summed over the processes.
     *
     * @return array<string, mixed>|null
     */
    private function backfill(): ?array
    {
        $status = app(OwnerMessageBackfill::class)->status();

        if ($status['request'] === null) {
            return null;
        }

        $sum = static fn (string $field): int => array_sum(array_map(
            static fn (array $p): int => is_array($p[$field] ?? null) ? count($p[$field]) : (int) ($p[$field] ?? 0),
            $status['progress'],
        ));

        $progress = $status['progress'];

        return [
            'days' => $status['request']['days'],
            'requested_at' => $status['request']['requested_at'],
            'started' => $progress !== [],
            'done' => $progress !== [] && collect($progress)->every(fn (array $p): bool => ($p['status'] ?? null) === 'done'),
            'people_total' => $sum('people_total'),
            'people_done' => $sum('people_done'),
            'found' => $sum('found'),
            'kept' => $sum('kept'),
            'already' => $sum('already'),
            'files' => $sum('files'),
            'errors' => $sum('errors'),
        ];
    }

    /**
     * @return Builder<TelegramOwnerMessage>
     */
    private function filtered(string $show, ?int $person, ?string $side = null): Builder
    {
        $query = TelegramOwnerMessage::query();

        if ($side !== null) {
            $query->where('direction', $side);
        }

        if ($show !== 'all') {
            $query->whereIn('kind', TelegramOwnerMessage::SPOKEN);
        }

        if ($show === 'todo') {
            $query->whereNull('transcript');
        }

        if ($person !== null) {
            $query->where('operation_user_id', $person);
        }

        return $query;
    }

    /**
     * @param Collection<int, TelegramOwnerMessage> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $rows): array
    {
        return $rows->map(fn (TelegramOwnerMessage $row) => [
            'id' => $row->id,
            'person' => $row->person ? ['id' => $row->person->id, 'name' => $row->person->name] : null,
            'kind' => $row->kind,
            'direction' => $row->direction ?? TelegramOwnerMessage::DIRECTION_OUT,
            'source' => $row->source,
            'text' => $row->text,
            'seconds' => $row->seconds,
            'file_url' => $row->file !== null ? route('api.telegram.ai.owner-messages.file', $row->id) : null,
            'video' => $row->file !== null && str_ends_with($row->file, '.mp4'),
            'link' => $row->link,
            /* The person's chat in Telegram: where to hear a voice whose file did not come. */
            'chat_url' => ($username = $row->person?->telegramUsername()) ? 'https://t.me/' . ltrim($username, '@') : null,
            /* The message itself: Telegram opens the chat on this voice. */
            'message_url' => $row->chat_id > 0 && $row->message_id > 0
                ? 'tg://openmessage?user_id=' . $row->chat_id . '&message_id=' . $row->message_id
                : null,
            'transcript' => $row->transcript,
            'transcribed_at' => $row->transcribed_at?->toIso8601String(),
            'sent_at' => $row->sent_at?->toIso8601String(),
            'before' => $this->before($row),
        ])->values()->all();
    }

    /**
     * What the AI last wrote to the person shortly before his message - he
     * often answers right after it, and it helps to hear the voice right.
     */
    private function before(TelegramOwnerMessage $row): ?array
    {
        if ($row->operation_user_id === null || $row->sent_at === null) {
            return null;
        }

        $call = TelegramAiCall::query()
            ->where('operation_user_id', $row->operation_user_id)
            ->whereIn('area', ['penalties', 'replies'])
            ->where('used', true)
            ->whereBetween('created_at', [$row->sent_at->copy()->subMinutes(self::CONTEXT_MINUTES), $row->sent_at])
            ->orderByDesc('id')
            ->first();

        $text = is_array($call?->answer) ? trim((string) ($call->answer['text'] ?? '')) : '';

        if ($call === null || $text === '') {
            return null;
        }

        return [
            'area' => $call->area,
            'text' => $text,
            'at' => $call->created_at?->toIso8601String(),
        ];
    }
}
