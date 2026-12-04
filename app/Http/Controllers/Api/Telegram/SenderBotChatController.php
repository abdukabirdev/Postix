<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\SenderBotChat;
use App\Application\Telegram\Services\SenderBotFiles;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramSenderBotMessage;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The page "Переписка" of the sender bot: everyone who wrote to the bot,
 * their whole dialog with it (what they wrote and pressed, what the bot and
 * the admin said, the files), the admin's answer with files and quotes,
 * the admin's own messages changed or taken back, the person's card.
 */
final class SenderBotChatController extends Controller
{
    private const LIST_SIZE = 100;

    private const THREAD_SIZE = 300;

    /** New messages asked every few seconds: at most this many at once. */
    private const NEWER_SIZE = 200;

    private const MEDIA_KINDS = ['photo', 'video', 'animation'];

    private const FILE_KINDS = ['document', 'audio'];

    private const VOICE_KINDS = ['voice', 'video_note'];

    public function __construct(
        private readonly SenderBotChat $chat,
        private readonly SenderBotSettings $settings,
    ) {}

    /** The conversations, the latest first; ?q= name, @username, id or text. */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));

        $last = TelegramSenderBotMessage::query()
            ->selectRaw('sender_bot_user_id, MAX(id) as last_id')
            ->groupBy('sender_bot_user_id');

        $unread = TelegramSenderBotMessage::query()
            ->unread()
            ->selectRaw('sender_bot_user_id, COUNT(*) as cnt')
            ->groupBy('sender_bot_user_id')
            ->pluck('cnt', 'sender_bot_user_id');

        $rows = TelegramSenderBotMessage::query()
            ->joinSub($last, 'last', fn ($join) => $join->on('last.last_id', '=', 'telegram_sender_bot_messages.id'))
            ->join('telegram_sender_bot_users as u', 'u.id', '=', 'telegram_sender_bot_messages.sender_bot_user_id')
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . ltrim($q, '@') . '%';

                $query->where(fn ($w) => $w
                    ->where('u.first_name', 'like', $like)
                    ->orWhere('u.last_name', 'like', $like)
                    ->orWhere('u.username', 'like', $like)
                    ->orWhere('u.telegram_user_id', 'like', $like)
                    ->orWhere('u.note', 'like', $like)
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')
                        ->from('telegram_sender_bot_messages as m')
                        ->whereColumn('m.sender_bot_user_id', 'u.id')
                        ->where('m.text', 'like', '%' . $q . '%')));
            })
            ->orderByDesc('telegram_sender_bot_messages.id')
            ->limit(self::LIST_SIZE)
            ->get(['telegram_sender_bot_messages.*']);

        $users = TelegramSenderBotUser::query()->whereIn('id', $rows->pluck('sender_bot_user_id'))->get()->keyBy('id');

        return response()->json([
            'chats' => $rows->map(function (TelegramSenderBotMessage $m) use ($users, $unread) {
                $user = $users->get($m->sender_bot_user_id);

                return [
                    'user' => $user !== null ? self::person($user) : null,
                    'last' => self::message($m),
                    'unread' => (int) ($unread[$m->sender_bot_user_id] ?? 0),
                ];
            })->filter(fn (array $row) => $row['user'] !== null)->values(),
            'unread' => (int) $unread->sum(),
        ]);
    }

    /**
     * One dialog, oldest first: the latest THREAD_SIZE with the person's
     * card; ?before=<id> the ones before it; ?after=<id> only the new ones
     * (asked every few seconds). What the person wrote is now seen.
     */
    public function show(Request $request, TelegramSenderBotUser $senderBotUser): JsonResponse
    {
        $range = $request->validate([
            'before' => ['nullable', 'integer', 'min:1'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);
        $before = (int) ($range['before'] ?? 0);
        $after = array_key_exists('after', $range) && $range['after'] !== null ? (int) $range['after'] : null;

        /* The first unread one: the "unread" line is put before it. */
        $firstUnread = $before === 0 && $after === null
            ? TelegramSenderBotMessage::query()->unread()->where('sender_bot_user_id', $senderBotUser->id)->min('id')
            : null;

        if ($before === 0) {
            $this->chat->markRead($senderBotUser);
        }

        if ($after !== null) {
            $rows = TelegramSenderBotMessage::query()
                ->where('sender_bot_user_id', $senderBotUser->id)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit(self::NEWER_SIZE)
                ->get();

            return response()->json([
                'user' => self::person($senderBotUser),
                'messages' => $this->messages($rows, $senderBotUser),
                'unread' => SenderBotChat::unreadCount(),
            ]);
        }

        $rows = TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $senderBotUser->id)
            ->when($before > 0, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::THREAD_SIZE + 1)
            ->get();

        $more = $rows->count() > self::THREAD_SIZE;

        return response()->json([
            'user' => self::person($senderBotUser),
            'messages' => $this->messages($rows->take(self::THREAD_SIZE)->reverse()->values(), $senderBotUser),
            'more' => $more,
            'first_unread' => $firstUnread !== null ? (int) $firstUnread : null,
            'card' => $before === 0 ? $this->card($senderBotUser) : null,
            'unread' => SenderBotChat::unreadCount(),
        ]);
    }

    /** The admin's answer from the panel: text, files (each its own message), a quote. */
    public function store(Request $request, TelegramSenderBotUser $senderBotUser): JsonResponse
    {
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:3500', 'required_without:files'],
            'files' => ['nullable', 'array', 'max:10', 'required_without:text'],
            'files.*' => ['file', 'max:' . intdiv(50 * 1024 * 1024, 1024)],
            'reply_to' => ['nullable', 'integer', 'min:1'],
        ]);

        $text = trim((string) ($data['text'] ?? ''));
        $files = $request->file('files') ?? [];
        $replyTo = isset($data['reply_to']) ? (int) $data['reply_to'] : null;
        $adminId = $request->user()?->id;

        if ($text === '' && $files === []) {
            return response()->json(['message' => __('driver_check.sender_bot.errors.empty_message')], 422);
        }

        $rows = $files !== []
            ? $this->chat->sendFiles($senderBotUser, $text, $files, $replyTo, $adminId)
            : [$this->chat->send($senderBotUser, $text, $replyTo, $adminId)];

        $failed = collect($rows)->filter(fn (TelegramSenderBotMessage $r) => $r->error !== null);
        $shown = $this->messages(collect($rows), $senderBotUser);

        return response()->json([
            'message' => $failed->isEmpty()
                ? __('driver_check.sender_bot.messages.message_sent', ['name' => $senderBotUser->name()])
                : __('driver_check.sender_bot.errors.message_failed', ['reason' => $failed->first()->error]),
            'row' => $shown[0] ?? null,
            'rows' => $shown,
        ], $failed->count() === count($rows) ? 422 : 200);
    }

    /** The admin's text changed (in Telegram too). */
    public function update(Request $request, TelegramSenderBotMessage $senderBotMessage): JsonResponse
    {
        $text = trim($request->validate(['text' => ['required', 'string', 'max:3500']])['text']);
        $error = $this->chat->edit($senderBotMessage, $text);

        return $error === null
            ? response()->json(['message' => __('driver_check.sender_bot.messages.message_edited'), 'row' => $this->messages(collect([$senderBotMessage->refresh()]), $senderBotMessage->user)[0]])
            : response()->json(['message' => __('driver_check.sender_bot.errors.message_failed', ['reason' => $error])], 422);
    }

    /** The admin's message taken back from the person's chat. */
    public function destroy(TelegramSenderBotMessage $senderBotMessage): JsonResponse
    {
        $error = $this->chat->delete($senderBotMessage);

        return $error === null
            ? response()->json(['message' => __('driver_check.sender_bot.messages.message_deleted')])
            : response()->json(['message' => __('driver_check.sender_bot.errors.message_failed', ['reason' => $error])], 422);
    }

    /** A photo, video, voice or file of the dialog; ?download=1 to save it. */
    public function file(Request $request, TelegramSenderBotMessage $senderBotMessage, SenderBotFiles $files): BinaryFileResponse|JsonResponse
    {
        abort_if($senderBotMessage->file_id === null, 404);

        try {
            $file = $files->get($senderBotMessage);
        } catch (BotApiError $e) {
            return response()->json(['message' => __('driver_check.sender_bot.errors.file_gone', ['reason' => $e->reason()])], 404);
        }

        $headers = ['Content-Type' => $file['mime'], 'Cache-Control' => 'private, max-age=604800'];

        return $request->boolean('download')
            ? response()->download($file['path'], $file['name'], $headers)
            : response()->file($file['path'], $headers);
    }

    /**
     * The rows as the page shows them: who of the panel wrote, the message
     * quoted, what may be done with it.
     *
     * @param Collection<int, TelegramSenderBotMessage> $rows
     * @return list<array<string, mixed>>
     */
    private function messages(Collection $rows, TelegramSenderBotUser $user): array
    {
        $admins = User::query()->whereIn('id', $rows->pluck('admin_user_id')->filter()->unique())->pluck('name', 'id');

        $quoted = TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $user->id)
            ->whereIn('chat_message_id', $rows->pluck('reply_to')->filter()->unique())
            ->orderBy('id')
            ->get()
            ->keyBy('chat_message_id');

        return $rows->map(function (TelegramSenderBotMessage $m) use ($admins, $quoted) {
            $row = self::message($m);
            $row['admin'] = $m->admin_user_id !== null ? ($admins[$m->admin_user_id] ?? null) : null;

            $q = $m->reply_to !== null ? $quoted->get($m->reply_to) : null;
            $row['reply'] = $m->reply_to === null ? null : ($q === null ? ['id' => null] : [
                'id' => $q->id,
                'direction' => $q->direction,
                'via' => $q->via,
                'kind' => $q->kind,
                'text' => $q->text !== null ? mb_substr($q->text, 0, 140) : null,
            ]);

            return $row;
        })->values()->all();
    }

    /** The person's card at the side: who they are with the bot, their posts, the files of the dialog. */
    private function card(TelegramSenderBotUser $u): array
    {
        $u->loadCount([
            'posts',
            'posts as active_posts_count' => fn ($q) => $q->where('status', TelegramSenderBotPost::STATUS_ACTIVE),
            'posts as paused_posts_count' => fn ($q) => $q->where('status', TelegramSenderBotPost::STATUS_PAUSED),
        ]);
        $u->loadMax('posts as last_post_at', 'created_at');

        $files = TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $u->id)
            ->whereNotNull('file_id')
            ->whereNull('deleted_at');

        $counts = (clone $files)->selectRaw('kind, COUNT(*) as cnt')->groupBy('kind')->pluck('cnt', 'kind');
        $sum = fn (array $kinds) => (int) collect($kinds)->sum(fn ($k) => $counts[$k] ?? 0);
        $latest = fn (array $kinds, int $n) => (clone $files)->whereIn('kind', $kinds)->orderByDesc('id')->limit($n)->get()->map(fn ($m) => self::message($m))->values();

        return [
            'note' => $u->note,
            'language' => $u->language,
            'operator' => $u->operationUser?->name,
            'is_admin' => $this->settings->isAdmin($u->telegram_user_id),
            'first_at' => $u->created_at?->toIso8601String(),
            'requested_at' => $u->requested_at?->toIso8601String(),
            'decided_at' => $u->decided_at?->toIso8601String(),
            'last_seen_at' => $u->last_seen_at?->toIso8601String(),
            'posts' => (int) $u->posts_count,
            'active_posts' => (int) $u->active_posts_count,
            'paused_posts' => (int) $u->paused_posts_count,
            'last_post_at' => $u->last_post_at,
            'counts' => ['media' => $sum(self::MEDIA_KINDS), 'files' => $sum(self::FILE_KINDS), 'voices' => $sum(self::VOICE_KINDS)],
            'media' => $latest(self::MEDIA_KINDS, 12),
            'files' => $latest([...self::FILE_KINDS, ...self::VOICE_KINDS], 6),
        ];
    }

    private static function person(TelegramSenderBotUser $u): array
    {
        return [
            'id' => $u->id,
            'telegram_user_id' => $u->telegram_user_id,
            'username' => $u->username,
            'name' => $u->name(),
            'status' => $u->status,
            'language' => $u->language,
        ];
    }

    private static function message(TelegramSenderBotMessage $m): array
    {
        return [
            'id' => $m->id,
            'direction' => $m->direction,
            'kind' => $m->kind,
            'to_admin' => $m->to_admin,
            'text' => $m->text,
            'media' => $m->media,
            'file' => $m->file_id !== null ? route('api.telegram.sender-bot.chats.file', $m->id) : null,
            'buttons' => $m->buttons,
            'chat_message_id' => $m->chat_message_id,
            'via' => $m->via,
            'error' => $m->error,
            'read' => $m->read_at !== null,
            'edited' => $m->edited_at !== null,
            'deleted' => $m->deleted_at !== null,
            'can_edit' => SenderBotChat::editable($m),
            'can_delete' => SenderBotChat::deletable($m),
            'at' => $m->created_at?->toIso8601String(),
        ];
    }
}
