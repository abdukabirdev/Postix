<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\SenderBotChat;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramSenderBotMessage;
use App\Models\Telegram\TelegramSenderBotUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page "Переписка" of the sender bot: everyone who wrote to the bot,
 * their whole dialog with it (what they wrote and pressed, what the bot and
 * the admin said), an answer.
 */
final class SenderBotChatController extends Controller
{
    private const LIST_SIZE = 100;

    private const THREAD_SIZE = 300;

    public function __construct(private readonly SenderBotChat $chat) {}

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
     * One dialog, oldest first, the latest THREAD_SIZE (?before=<id>: the
     * ones before it); what the person wrote is now seen.
     */
    public function show(Request $request, TelegramSenderBotUser $senderBotUser): JsonResponse
    {
        $before = (int) ($request->validate(['before' => ['nullable', 'integer', 'min:1']])['before'] ?? 0);

        if ($before === 0) {
            $this->chat->markRead($senderBotUser);
        }

        $rows = TelegramSenderBotMessage::query()
            ->where('sender_bot_user_id', $senderBotUser->id)
            ->when($before > 0, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::THREAD_SIZE + 1)
            ->get();

        $more = $rows->count() > self::THREAD_SIZE;

        $messages = $rows->take(self::THREAD_SIZE)->reverse()->values();

        return response()->json([
            'user' => self::person($senderBotUser),
            'messages' => $messages->map(fn (TelegramSenderBotMessage $m) => self::message($m)),
            'more' => $more,
            'unread' => SenderBotChat::unreadCount(),
        ]);
    }

    /** The admin's answer from the panel. */
    public function store(Request $request, TelegramSenderBotUser $senderBotUser): JsonResponse
    {
        $text = trim($request->validate(['text' => ['required', 'string', 'max:3500']])['text']);
        $row = $this->chat->send($senderBotUser, $text);

        return response()->json([
            'message' => $row->error === null
                ? __('driver_check.sender_bot.messages.message_sent', ['name' => $senderBotUser->name()])
                : __('driver_check.sender_bot.errors.message_failed', ['reason' => $row->error]),
            'row' => self::message($row),
        ], $row->error === null ? 200 : 422);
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
            'buttons' => $m->buttons,
            'via' => $m->via,
            'error' => $m->error,
            'read' => $m->read_at !== null,
            'at' => $m->created_at?->toIso8601String(),
        ];
    }
}
