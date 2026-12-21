<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotBroadcasts;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPeople;
use App\Application\Telegram\Support\BotApiError;
use App\Http\Controllers\Controller;
use App\Http\Support\ActionPassword;
use App\Models\Telegram\TelegramBotBroadcast;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * The panel's page «Рассылка» of both bots (the owner, 12-21): a message
 * to all of the bot's people, or to a part of them - the text, a photo, a
 * video or a file, link buttons (12-21 later: any number in rows, each with
 * its colour; the page draws it as Telegram will). Written as a draft, a test to the bot's
 * admin, then started (with the password: it goes to everyone at once and
 * cannot be called back but within 48 hours). Paused, stopped, taken back
 * from everyone (the password too). BotBroadcasts sends.
 */
final class BotBroadcastController extends Controller
{
    /** Telegram's own limits: a message, a caption under a file. */
    private const TEXT_MAX = 4096;

    private const CAPTION_MAX = 1024;

    /** A file a bot may send: 50 MB. */
    private const FILE_MAX_KB = 50 * 1024;

    public function __construct(
        private readonly BotBroadcasts $broadcasts,
        private readonly BotPeople $people,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $rows = $this->people->list($bot);

        $audiences = [];

        foreach (BotPeople::AUDIENCES as $audience) {
            if ($audience !== 'chosen') {
                $audiences[$audience] = count($this->people->audience($bot, $audience));
            }
        }

        return response()->json([
            'bot' => $bot,
            /* The bot as its people see it: the head of the page's Telegram-like preview. */
            'me' => $this->me($bot),
            'admin' => $this->broadcasts->adminId($bot),
            'audiences' => $audiences,
            'people' => $rows->reject(static fn (array $row) => $row['state'] === 'banned')
                ->map(static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'username' => $row['username'], 'state' => $row['state']])
                ->values(),
            'broadcasts' => TelegramBotBroadcast::query()
                ->where('bot', $bot)
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (TelegramBotBroadcast $b): array => $this->shown($b))
                ->values(),
        ]);
    }

    public function show(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);

        return response()->json(['broadcast' => $this->shown($this->broadcasts->refresh($broadcast))]);
    }

    /** A new draft, or the draft changed: the words, the button, the audience; the file comes by media(). */
    public function store(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $this->validated($request);

        $broadcast = TelegramBotBroadcast::query()->create([
            ...$data,
            'bot' => $bot,
            'status' => TelegramBotBroadcast::DRAFT,
            'created_by' => $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json(['message' => __('driver_check.bot_broadcast.messages.saved'), 'broadcast' => $this->shown($broadcast)]);
    }

    public function update(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);
        $this->draft($broadcast);

        $broadcast->fill($this->validated($request, $broadcast->media_kind !== null))->save();

        return response()->json(['message' => __('driver_check.bot_broadcast.messages.saved'), 'broadcast' => $this->shown($broadcast)]);
    }

    /** The draft's file itself, for the page's Telegram-like preview. */
    public function file(Request $request, TelegramBotBroadcast $broadcast): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->mine($request, $broadcast);
        abort_if($broadcast->media_path === null || ! Storage::disk(BotBroadcasts::DISK)->exists($broadcast->media_path), 404);

        return Storage::disk(BotBroadcasts::DISK)->response($broadcast->media_path, $broadcast->media_name, [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    /** The file of a draft: a photo, a video, any other file; empty - taken off. */
    public function media(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);
        $this->draft($broadcast);

        $request->validate(['file' => ['nullable', 'file', 'max:' . self::FILE_MAX_KB]]);

        if ($broadcast->media_path !== null) {
            Storage::disk(BotBroadcasts::DISK)->delete($broadcast->media_path);
        }

        /** @var UploadedFile|null $file */
        $file = $request->file('file');

        if ($file === null) {
            $broadcast->forceFill(['media_kind' => null, 'media_path' => null, 'media_name' => null, 'media_file_id' => null])->save();

            return response()->json(['message' => __('driver_check.bot_broadcast.messages.file_removed'), 'broadcast' => $this->shown($broadcast)]);
        }

        $mime = (string) $file->getMimeType();
        $kind = match (true) {
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && $file->getSize() <= 10 * 1024 * 1024 => 'photo',
            $mime === 'video/mp4' => 'video',
            default => 'document',
        };

        if (mb_strlen((string) $broadcast->text) > self::CAPTION_MAX) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.caption_long', ['max' => self::CAPTION_MAX])], 422);
        }

        $name = mb_substr($file->getClientOriginalName() ?: 'file', 0, 200);
        $path = $file->storeAs('bot-broadcasts/' . $broadcast->id, uniqid('', true) . '.' . ($file->getClientOriginalExtension() ?: 'bin'), BotBroadcasts::DISK);

        $broadcast->forceFill(['media_kind' => $kind, 'media_path' => $path, 'media_name' => $name, 'media_file_id' => null])->save();

        return response()->json(['message' => __('driver_check.bot_broadcast.messages.file_added'), 'broadcast' => $this->shown($broadcast)]);
    }

    /** The test: to the bot's admin in Telegram. */
    public function test(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);

        $admin = $this->broadcasts->adminId($broadcast->bot);

        if ($admin === null) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.no_admin')], 422);
        }

        try {
            $this->broadcasts->test($broadcast, $admin);
        } catch (BotApiError $e) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.test_failed', ['reason' => $e->reason()])], 422);
        } catch (DomainException) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.no_bot')], 422);
        }

        return response()->json(['message' => __('driver_check.bot_broadcast.messages.test_sent')]);
    }

    /** Started for its audience: the password first - it goes to everyone. */
    public function start(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);
        $this->draft($broadcast);

        $data = $request->validate([
            'chosen' => ['nullable', 'array', 'max:100000'],
            'chosen.*' => ['integer'],
        ]);

        if (trim((string) $broadcast->text) === '' && $broadcast->media_kind === null) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.empty_message')], 422);
        }

        $count = count($this->people->audience($broadcast->bot, $broadcast->audience, $data['chosen'] ?? []));

        if ($count === 0) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.nobody')], 422);
        }

        ActionPassword::confirm($request, 'bot_broadcast.start', ['bot' => $broadcast->bot, 'broadcast' => $broadcast->id, 'people' => $count]);

        try {
            $count = $this->broadcasts->start($broadcast, $data['chosen'] ?? []);
        } catch (DomainException $e) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.' . $e->getMessage())], 422);
        }

        return response()->json([
            'message' => __('driver_check.bot_broadcast.messages.started', ['count' => $count]),
            'broadcast' => $this->shown($broadcast->refresh()),
        ]);
    }

    /** Pause / go on / stop. */
    public function state(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);
        $action = $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'cancel'])]])['action'];

        $allowed = match ($action) {
            'pause' => [TelegramBotBroadcast::SENDING],
            'resume' => [TelegramBotBroadcast::PAUSED],
            'cancel' => [TelegramBotBroadcast::SENDING, TelegramBotBroadcast::PAUSED],
        };

        if (! in_array($broadcast->status, $allowed, true)) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.state')], 422);
        }

        $broadcast->forceFill([
            'status' => match ($action) {
                'pause' => TelegramBotBroadcast::PAUSED,
                'resume' => TelegramBotBroadcast::SENDING,
                'cancel' => TelegramBotBroadcast::CANCELLED,
            },
            'finished_at' => $action === 'cancel' ? now() : $broadcast->finished_at,
            'error' => $action === 'resume' ? null : $broadcast->error,
        ])->save();

        return response()->json([
            'message' => __('driver_check.bot_broadcast.messages.' . $action),
            'broadcast' => $this->shown($this->broadcasts->refresh($broadcast)),
        ]);
    }

    /** Taken back from everyone it reached: the password; only within 48 hours. */
    public function takeBack(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);

        if ($broadcast->started_at === null || $broadcast->started_at->lt(now()->subHours(BotBroadcasts::DELETE_HOURS))) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.late')], 422);
        }

        ActionPassword::confirm($request, 'bot_broadcast.take_back', ['bot' => $broadcast->bot, 'broadcast' => $broadcast->id]);

        try {
            $this->broadcasts->takeBack($broadcast);
        } catch (DomainException $e) {
            return response()->json(['message' => __('driver_check.bot_broadcast.errors.' . $e->getMessage())], 422);
        }

        return response()->json([
            'message' => __('driver_check.bot_broadcast.messages.taking_back'),
            'broadcast' => $this->shown($broadcast->refresh()),
        ]);
    }

    /** A draft nobody needs. */
    public function destroy(Request $request, TelegramBotBroadcast $broadcast): JsonResponse
    {
        $this->mine($request, $broadcast);
        $this->draft($broadcast);

        if ($broadcast->media_path !== null) {
            Storage::disk(BotBroadcasts::DISK)->delete($broadcast->media_path);
        }

        $broadcast->delete();

        return response()->json(['message' => __('driver_check.bot_broadcast.messages.deleted')]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?bool $withMedia = null): array
    {
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:' . self::TEXT_MAX],
            'audience' => ['required', Rule::in(BotPeople::AUDIENCES)],
            'buttons' => ['nullable', 'array', 'max:' . TelegramBotBroadcast::ROWS_MAX],
            'buttons.*' => ['array', 'max:' . TelegramBotBroadcast::ROW_MAX],
            'buttons.*.*.text' => ['required', 'string', 'max:64'],
            'buttons.*.*.url' => ['required', 'string', 'max:500', 'url:http,https,tg'],
            'buttons.*.*.style' => ['nullable', Rule::in(TelegramBotBroadcast::STYLES)],
        ]);

        if ($withMedia === true && mb_strlen((string) ($data['text'] ?? '')) > self::CAPTION_MAX) {
            abort(response()->json(['message' => __('driver_check.bot_broadcast.errors.caption_long', ['max' => self::CAPTION_MAX])], 422));
        }

        return [
            'text' => isset($data['text']) && trim($data['text']) !== '' ? $data['text'] : null,
            'audience' => $data['audience'],
            'buttons' => self::rows($data['buttons'] ?? []),
        ];
    }

    /**
     * The rows as saved: the words trimmed, empty rows dropped; none - null.
     *
     * @param array<int, mixed> $rows
     * @return list<list<array{text: string, url: string, style: string|null}>>|null
     */
    private static function rows(array $rows): ?array
    {
        $out = [];

        foreach ($rows as $row) {
            $buttons = [];

            foreach (is_array($row) ? $row : [] as $button) {
                $buttons[] = [
                    'text' => trim((string) $button['text']),
                    'url' => trim((string) $button['url']),
                    'style' => in_array($button['style'] ?? null, TelegramBotBroadcast::STYLES, true) ? $button['style'] : null,
                ];
            }

            if ($buttons !== []) {
                $out[] = $buttons;
            }
        }

        return $out === [] ? null : $out;
    }

    /** @return array<string, mixed> */
    private function shown(TelegramBotBroadcast $broadcast): array
    {
        return [
            'id' => $broadcast->id,
            'audience' => $broadcast->audience,
            'text' => $broadcast->text,
            'media_kind' => $broadcast->media_kind,
            'media_name' => $broadcast->media_name,
            'buttons' => $broadcast->buttons ?? [],
            'file_url' => $broadcast->media_path !== null ? route('api.telegram.bot-broadcasts.file', ['broadcast' => $broadcast->id, 'bot' => $broadcast->bot, 'v' => md5((string) $broadcast->media_path)]) : null,
            'status' => $broadcast->status,
            'total' => $broadcast->total,
            'sent' => $broadcast->sent,
            'failed' => $broadcast->failed,
            'blocked' => $broadcast->blocked,
            'removed' => $broadcast->removed,
            'error' => $broadcast->error,
            'created_at' => $broadcast->created_at?->toIso8601String(),
            'started_at' => $broadcast->started_at?->toIso8601String(),
            'finished_at' => $broadcast->finished_at?->toIso8601String(),
            'can_take_back' => $broadcast->started_at !== null
                && $broadcast->started_at->gte(now()->subHours(BotBroadcasts::DELETE_HOURS))
                && in_array($broadcast->status, [TelegramBotBroadcast::SENDING, TelegramBotBroadcast::PAUSED, TelegramBotBroadcast::DONE, TelegramBotBroadcast::CANCELLED], true),
        ];
    }

    /** @return array{name: string|null, username: string|null} */
    private function me(string $bot): array
    {
        $saved = $bot === BotPaymentSettings::SENDER
            ? (app(\App\Application\Telegram\Services\SenderBotSettings::class)->current()['bot'] ?? null)
            : (app(\App\Application\Telegram\SecurityBot\SecurityBotSettings::class)->current()['bot'] ?? null);
        $saved = is_array($saved) ? $saved : [];

        return [
            'name' => ($saved['name'] ?? $saved['first_name'] ?? null) ?: null,
            'username' => ($saved['username'] ?? null) ?: null,
        ];
    }

    private function mine(Request $request, TelegramBotBroadcast $broadcast): void
    {
        abort_unless($broadcast->bot === $this->bot($request), 404);
    }

    private function draft(TelegramBotBroadcast $broadcast): void
    {
        if ($broadcast->status !== TelegramBotBroadcast::DRAFT) {
            abort(response()->json(['message' => __('driver_check.bot_broadcast.errors.started')], 422));
        }
    }

    private function bot(Request $request): string
    {
        $bot = (string) $request->input('bot', $request->query('bot', BotPaymentSettings::SENDER));

        abort_unless(in_array($bot, BotPaymentSettings::BOTS, true), 404);

        return $bot;
    }
}
