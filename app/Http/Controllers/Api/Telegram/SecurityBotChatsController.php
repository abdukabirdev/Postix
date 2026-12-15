<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotExport;
use App\Application\Telegram\SecurityBot\SecurityBotMedia;
use App\Application\Telegram\SecurityBot\SecurityBotService;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The profile bot's chats as a messenger in the panel: every chat of every
 * profile the bot is in, and one chat's messages as Telegram shows them -
 * the deleted ones kept and marked, each edit with what it was before, the
 * files kept on our disk (30 days) shown in place. Read only: nothing is
 * sent from here.
 */
final class SecurityBotChatsController extends Controller
{
    /** Messages a page of a chat. */
    private const PAGE = 80;

    /** Chats in the list at most. */
    private const CHATS = 300;

    private const MESSAGES = [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED];

    /** Every chat, the latest first: who, whose profile, the last message, how many deleted and edited. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'profile' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'string', 'in:all,deleted'],
        ]);

        $profiles = TelegramSecurityBotConnection::query()->get(['id', 'connection_id', 'user_id', 'name', 'username', 'is_enabled'])->keyBy('connection_id');

        $query = TelegramSecurityBotUpdate::query()
            ->whereIn('type', self::MESSAGES)
            ->whereNotNull('connection_id')
            ->whereNotNull('chat_id');

        if (($data['profile'] ?? null) !== null) {
            $query->where('connection_id', $profiles->firstWhere('id', (int) $data['profile'])?->connection_id ?? '-');
        }

        /* A word: the chats it was written in, or whose name has it; each shown whole. */
        if (trim((string) ($data['search'] ?? '')) !== '') {
            $words = '%' . addcslashes(trim((string) $data['search']), '%_\\') . '%';
            $pairs = (clone $query)
                ->where(fn (Builder $q) => $q->where('text', 'like', $words)->orWhere('chat_name', 'like', $words)->orWhere('from_name', 'like', $words))
                ->distinct()
                ->limit(self::CHATS)
                ->get(['connection_id', 'chat_id']);

            if ($pairs->isEmpty()) {
                return response()->json(['chats' => []]);
            }

            $query->where(function (Builder $q) use ($pairs): void {
                foreach ($pairs as $pair) {
                    $q->orWhere(fn (Builder $one) => $one->where('connection_id', $pair->connection_id)->where('chat_id', $pair->chat_id));
                }
            });
        }

        $groups = $query
            ->groupBy('connection_id', 'chat_id')
            ->selectRaw(
                'connection_id, chat_id, MAX(id) as last_id, MAX(deleted_at) as deleted_last,'
                . ' COUNT(DISTINCT message_id) as messages,'
                . ' COUNT(DISTINCT CASE WHEN deleted_at IS NOT NULL THEN message_id END) as deleted,'
                . ' COUNT(DISTINCT CASE WHEN type = ? THEN message_id END) as edited,'
                . ' COUNT(DISTINCT CASE WHEN warned IS NOT NULL THEN message_id END) as warned',
                [TelegramSecurityBotUpdate::BUSINESS_EDITED],
            )
            ->when(($data['filter'] ?? 'all') === 'deleted', fn (Builder $q) => $q->havingRaw('COUNT(CASE WHEN deleted_at IS NOT NULL THEN 1 END) > 0'))
            ->orderByDesc('last_id')
            ->limit(self::CHATS)
            ->get();

        $lastRows = TelegramSecurityBotUpdate::query()->whereIn('id', $groups->pluck('last_id'))->get()->keyBy('id');

        $chats = $groups->map(function ($group) use ($profiles, $lastRows): ?array {
            $profile = $profiles->get($group->connection_id);
            $last = $lastRows->get($group->last_id);

            if ($profile === null || $last === null) {
                return null;
            }

            $lastAt = $this->sentAt($last);
            $deletedAt = $group->deleted_last !== null ? Carbon::parse($group->deleted_last) : null;
            $at = $deletedAt !== null && $deletedAt->greaterThan($lastAt) ? $deletedAt : $lastAt;

            return [
                'key' => $profile->id . ':' . $group->chat_id,
                'profile' => ['id' => $profile->id, 'name' => $profile->name, 'username' => $profile->username, 'user_id' => $profile->user_id, 'enabled' => (bool) $profile->is_enabled],
                /* A private chat is the other side's: its name as last seen. */
                'chat' => [
                    'id' => (int) $group->chat_id,
                    'name' => $last->chat_name ?? (string) $group->chat_id,
                    'username' => $last->body()['chat']['username'] ?? null,
                ],
                'last' => [
                    'text' => mb_substr($this->words($last), 0, 160),
                    'kind' => $last->kind,
                    'outgoing' => (bool) $last->outgoing,
                    'deleted' => $last->deleted_at !== null,
                    'at' => $lastAt->toIso8601String(),
                ],
                'counts' => [
                    'messages' => (int) $group->messages,
                    'deleted' => (int) $group->deleted,
                    'edited' => (int) $group->edited,
                    'warned' => (int) $group->warned,
                ],
                'at' => $at->toIso8601String(),
            ];
        })->filter()->sortByDesc('at')->values();

        return response()->json(['chats' => $chats]);
    }

    /** One chat's messages, a page of them (the latest, or the ones before `before`), oldest first. */
    public function show(Request $request, TelegramSecurityBotConnection $securityBotConnection, int $chat): JsonResponse
    {
        $data = $request->validate([
            'before' => ['nullable', 'integer', 'min:1'],
            'filter' => ['nullable', 'string', 'in:all,deleted,edited'],
        ]);

        $base = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $securityBotConnection->connection_id)
            ->where('chat_id', $chat)
            ->whereIn('type', self::MESSAGES)
            ->whereNotNull('message_id');

        /* A message is its first row: paged by it, so an edit never splits a message across pages. */
        $heads = (clone $base)
            ->groupBy('message_id')
            ->selectRaw('message_id, MIN(id) as first_id')
            ->when((int) ($data['before'] ?? 0) > 0, fn (Builder $q) => $q->havingRaw('MIN(id) < ?', [(int) $data['before']]))
            ->when(($data['filter'] ?? 'all') === 'deleted', fn (Builder $q) => $q->havingRaw('COUNT(CASE WHEN deleted_at IS NOT NULL THEN 1 END) > 0'))
            ->when(($data['filter'] ?? 'all') === 'edited', fn (Builder $q) => $q->havingRaw('COUNT(CASE WHEN type = ? THEN 1 END) > 0', [TelegramSecurityBotUpdate::BUSINESS_EDITED]))
            ->orderByDesc('first_id')
            ->limit(self::PAGE + 1)
            ->get();

        $more = $heads->count() > self::PAGE;
        $heads = $heads->take(self::PAGE);

        $rows = $heads->isEmpty() ? collect() : (clone $base)->whereIn('message_id', $heads->pluck('message_id'))->orderBy('id')->get();

        $messages = $rows->groupBy('message_id')
            ->map(fn (Collection $versions) => $this->message($versions, $securityBotConnection))
            ->sortBy(fn (array $m) => [$m['at'], $m['message_id']])
            ->values();

        $other = $rows->last();

        return response()->json([
            'profile' => ['id' => $securityBotConnection->id, 'name' => $securityBotConnection->name, 'username' => $securityBotConnection->username],
            'chat' => [
                'id' => $chat,
                'name' => $other?->chat_name ?? (string) $chat,
                'username' => $other?->body()['chat']['username'] ?? null,
            ],
            'messages' => $messages,
            'more' => $more,
            'oldest' => $heads->min('first_id'),
        ]);
    }

    /** A file kept of a message: shown in place, or downloaded (?download=1). */
    public function media(Request $request, TelegramSecurityBotUpdate $securityBotUpdate): BinaryFileResponse
    {
        $path = SecurityBotMedia::path($securityBotUpdate);
        abort_if($path === null, 404);

        $file = SecurityBotService::file($securityBotUpdate->body());
        $name = $file['name'] ?? ((string) $securityBotUpdate->kind . '_' . $securityBotUpdate->id . '.' . pathinfo($path, PATHINFO_EXTENSION));

        if ($request->boolean('download')) {
            return response()->download($path, $name);
        }

        return response()->file($path, [
            'Content-Type' => $file['mime'] ?? (File::mimeType($path) ?: 'application/octet-stream'),
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** The whole chat as the HTML file the bot gives the owner. */
    public function export(TelegramSecurityBotConnection $securityBotConnection, int $chat, SecurityBotExport $export): BinaryFileResponse
    {
        $locale = in_array(app()->getLocale(), ['ru', 'uz'], true) ? app()->getLocale() : 'ru';
        $file = $export->chat($securityBotConnection, $chat, $locale);
        abort_if($file === null, 404);

        return response()->download($file['path'], $file['name'])->deleteFileAfterSend();
    }

    /**
     * A message with all its versions (oldest first) as the panel shows it.
     *
     * @param Collection<int, TelegramSecurityBotUpdate> $versions
     *
     * @return array<string, mixed>
     */
    private function message(Collection $versions, TelegramSecurityBotConnection $profile): array
    {
        $versions = $versions->sortBy('id')->values();
        $first = $versions->first();
        $last = $versions->last();
        $body = $last->body();
        $deleted = $versions->filter(fn (TelegramSecurityBotUpdate $row) => $row->deleted_at !== null)->sortBy('deleted_at')->first();
        $withFile = $versions->reverse()->first(fn (TelegramSecurityBotUpdate $row) => $row->media_path !== null);
        $warned = $versions->first(fn (TelegramSecurityBotUpdate $row) => $row->warned !== null)?->warned;

        /* What it said before each edit; the same words twice in a row (the file changed, not the words) once. */
        $said = [];

        foreach ($versions as $version) {
            $words = $this->words($version);

            if ($said === [] || end($said)['text'] !== $words) {
                $said[] = ['text' => $words, 'at' => $this->sentAt($version, edit: $version !== $first)->toIso8601String()];
            }
        }

        $history = array_slice($said, 0, -1);

        return [
            'id' => $first->id,
            'message_id' => $first->message_id,
            'outgoing' => (bool) $first->outgoing,
            'from' => $first->from_name,
            'at' => $this->sentAt($first)->toIso8601String(),
            'edited_at' => $versions->count() > 1 ? $this->sentAt($last, edit: true)->toIso8601String() : null,
            'kind' => $last->kind,
            'text' => $this->words($last),
            'history' => $history,
            'deleted_at' => $deleted?->deleted_at?->toIso8601String(),
            'deleted_by' => $deleted?->deleted_by,
            'warned' => $warned,
            'media' => $this->attachment($last, $withFile),
            'reply' => $this->reply($body, $profile),
            'forward' => $this->forward($body),
        ];
    }

    /** @return array<string, mixed>|null */
    private function attachment(TelegramSecurityBotUpdate $last, ?TelegramSecurityBotUpdate $withFile): ?array
    {
        $row = $withFile ?? $last;
        $body = $row->body();
        $file = SecurityBotService::file($body);

        if ($file['id'] === null) {
            return null;
        }

        $photo = is_array($body['photo'] ?? null) && $body['photo'] !== [] ? end($body['photo']) : null;
        $item = $photo ?? ($body['video'] ?? $body['video_note'] ?? $body['animation'] ?? $body['sticker'] ?? $body['voice'] ?? $body['audio'] ?? $body['document'] ?? []);
        $item = is_array($item) ? $item : [];

        return [
            'url' => $withFile !== null ? route('api.telegram.security-bot.media', $withFile->id) : null,
            'name' => $file['name'],
            'size' => $file['size'],
            'mime' => $file['mime'],
            'width' => $item['width'] ?? $item['length'] ?? null,
            'height' => $item['height'] ?? $item['length'] ?? null,
            'duration' => $item['duration'] ?? null,
            'emoji' => $body['sticker']['emoji'] ?? null,
            'video' => (bool) ($body['sticker']['is_video'] ?? false),
            'animated' => (bool) ($body['sticker']['is_animated'] ?? false),
            'performer' => $item['performer'] ?? null,
            'title' => $item['title'] ?? null,
            'error' => $withFile === null ? ($last->media_error ?? ($row->created_at?->lt(now()->subDays(SecurityBotMedia::KEEP_DAYS)) ? 'old' : 'waiting')) : null,
        ];
    }

    /**
     * The message it answers, as far as Telegram put it in.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|null
     */
    private function reply(array $body, TelegramSecurityBotConnection $profile): ?array
    {
        $reply = $body['reply_to_message'] ?? null;

        if (! is_array($reply)) {
            return null;
        }

        $words = trim((string) ($reply['text'] ?? $reply['caption'] ?? ''));

        return [
            'message_id' => $reply['message_id'] ?? null,
            'outgoing' => (int) ($reply['from']['id'] ?? 0) === (int) $profile->user_id,
            'name' => trim(($reply['from']['first_name'] ?? '') . ' ' . ($reply['from']['last_name'] ?? '')) ?: null,
            'text' => mb_substr($words, 0, 140),
            'kind' => SecurityBotService::file($reply)['id'] !== null ? (array_values(array_intersect(['photo', 'video', 'video_note', 'voice', 'audio', 'document', 'animation', 'sticker'], array_keys($reply)))[0] ?? null) : null,
        ];
    }

    /** @param array<string, mixed> $body */
    private function forward(array $body): ?string
    {
        $origin = $body['forward_origin'] ?? null;

        if (! is_array($origin)) {
            return null;
        }

        $user = $origin['sender_user'] ?? null;

        return match (true) {
            is_array($user) => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: null,
            isset($origin['sender_user_name']) => (string) $origin['sender_user_name'],
            isset($origin['chat']['title']) => (string) $origin['chat']['title'],
            isset($origin['sender_chat']['title']) => (string) $origin['sender_chat']['title'],
            default => '',
        };
    }

    /** The words of a message: its text or caption, a contact, a place. */
    private function words(TelegramSecurityBotUpdate $row): string
    {
        $words = $row->words();
        $body = $row->body();

        if ($words === '' && isset($body['contact'])) {
            $words = trim(($body['contact']['first_name'] ?? '') . ' ' . ($body['contact']['last_name'] ?? '') . ' ' . ($body['contact']['phone_number'] ?? ''));
        }

        if ($words === '' && isset($body['location'])) {
            $words = '📍 ' . ($body['location']['latitude'] ?? '') . ', ' . ($body['location']['longitude'] ?? '');
        }

        if ($words === '' && isset($body['poll']['question'])) {
            $words = '📊 ' . $body['poll']['question'];
        }

        return $words;
    }

    /** When it was written (or, for an edit, edited), as Telegram says; else when it came. */
    private function sentAt(TelegramSecurityBotUpdate $row, bool $edit = false): Carbon
    {
        $body = $row->body();
        $stamp = (int) ($edit ? ($body['edit_date'] ?? $body['date'] ?? 0) : ($body['date'] ?? 0));

        return ($stamp > 0 ? Carbon::createFromTimestamp($stamp) : ($row->created_at ?? now()))->copy()->timezone(config('app.timezone'));
    }
}
