<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\OutreachSender;
use App\Http\Controllers\Api\Telegram\Concerns\ChecksReaderToken;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramListener;
use App\Models\Telegram\TelegramOutreachMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The developer's outreach to group admins: /api/telegram/outreach/... with
 * the chat reader's token (TELEGRAM_READER_TOKEN) as a bearer token. A
 * missing or wrong token gets a 404. The groups and their admins are read
 * with the chat reader; this only queues and lists messages.
 *
 *   GET    accounts           the listeners switched on for outreach, and where each stands
 *   POST   messages           queue a message to a person (first or followup)
 *   GET    messages           what was queued, sent, answered (?account, campaign, status, kind, replied)
 *   DELETE messages/{id}      take back a message that has not gone yet
 *   POST   accounts/{id}/resume   lift the pause after PEER_FLOOD / a flood wait
 *
 * Only an account of an enabled listener with the "outreach" duty may send:
 * the working accounts are never risked by accident. The listener sends at
 * its own pace (OutreachSender): 100 an hour.
 */
final class OutreachController extends Controller
{
    use ChecksReaderToken;

    public function __construct(private readonly OutreachSender $sender) {}

    public function accounts(Request $request): JsonResponse
    {
        $this->checkReaderToken($request);

        $rows = $this->outreachListeners()->map(fn (TelegramListener $listener): array => [
            'listener' => $listener->key,
            'name' => $listener->name,
            'account' => [
                'id' => $listener->telegram_account_id,
                'username' => $listener->account?->username,
                'name' => trim(($listener->account?->first_name ?? '') . ' ' . ($listener->account?->last_name ?? '')) ?: null,
                'status' => $listener->account?->status,
                'last_checked_at' => $listener->account?->last_checked_at?->toDateTimeString(),
            ],
            'outreach' => $this->sender->status((int) $listener->telegram_account_id),
        ])->values()->all();

        return $this->json(['accounts' => $rows]);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        $this->checkReaderToken($request);

        if (! $this->isOutreachAccount($id)) {
            return $this->json(['error' => 'Not an outreach account; see /accounts.'], 422);
        }

        $this->sender->resume($id);

        return $this->json(['outreach' => $this->sender->status($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkReaderToken($request);

        $data = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'campaign' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'kind' => ['nullable', Rule::in(TelegramOutreachMessage::KINDS)],
            /* A person: an id or an @username. Never an invite link. */
            'to' => ['required', 'string', 'max:70', 'regex:/^(\d{1,20}|@?[A-Za-z][A-Za-z0-9_]{3,63})$/'],
            'name' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', Rule::in(TelegramOutreachMessage::SOURCES)],
            'text' => ['required', 'string', 'min:2', 'max:4000'],
            'note' => ['nullable', 'string', 'max:500'],
            'groups' => ['nullable', 'array', 'max:50'],
            'groups.*.id' => ['nullable', 'integer'],
            'groups.*.title' => ['nullable', 'string', 'max:255'],
            'groups.*.username' => ['nullable', 'string', 'max:64'],
            'groups.*.members' => ['nullable', 'integer', 'min:0'],
        ]);

        $account = (int) $data['account'];

        if (! $this->isOutreachAccount($account)) {
            return $this->json(['error' => 'This account is not an enabled listener switched on for outreach; see /accounts.'], 422);
        }

        $kind = $data['kind'] ?? TelegramOutreachMessage::KIND_FIRST;
        $to = ltrim($data['to'], '@');
        $userId = ctype_digit($to) ? (int) $to : null;
        $username = $userId === null ? $to : null;

        $earlier = TelegramOutreachMessage::query()
            ->samePerson($data['campaign'], $userId, $username)
            ->where('telegram_account_id', $account)
            ->whereNotIn('status', [TelegramOutreachMessage::STATUS_FAILED, TelegramOutreachMessage::STATUS_CANCELLED])
            ->orderBy('id')
            ->get();

        if ($kind === TelegramOutreachMessage::KIND_FIRST && $earlier->isNotEmpty()) {
            return $this->json([
                'error' => 'This person already has a message in this campaign; send a followup instead.',
                'existing' => $earlier->map(fn (TelegramOutreachMessage $m): array => $this->row($m))->all(),
            ], 409);
        }

        $first = $earlier->firstWhere('kind', TelegramOutreachMessage::KIND_FIRST);

        if ($kind === TelegramOutreachMessage::KIND_FOLLOWUP && ($first === null || $first->status !== TelegramOutreachMessage::STATUS_SENT)) {
            return $this->json(['error' => 'A followup goes only after the first message of this campaign was sent to the person.'], 422);
        }

        $message = TelegramOutreachMessage::query()->create([
            'telegram_account_id' => $account,
            'campaign' => $data['campaign'],
            'kind' => $kind,
            'target_user_id' => $userId ?? $first?->target_user_id,
            'target_username' => $username ?? $first?->target_username,
            'target_name' => $data['name'] ?? $first?->target_name,
            'source' => $data['source'] ?? $first?->source,
            'groups' => isset($data['groups']) ? array_values($data['groups']) : $first?->groups,
            'text' => $data['text'],
            'note' => $data['note'] ?? null,
            'status' => TelegramOutreachMessage::STATUS_PENDING,
        ]);

        return $this->json(['message' => $this->row($message), 'outreach' => $this->sender->status($account)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkReaderToken($request);

        $data = $request->validate([
            'account' => ['nullable', 'integer'],
            'campaign' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in([
                TelegramOutreachMessage::STATUS_PENDING,
                TelegramOutreachMessage::STATUS_SENDING,
                TelegramOutreachMessage::STATUS_SENT,
                TelegramOutreachMessage::STATUS_FAILED,
                TelegramOutreachMessage::STATUS_CANCELLED,
            ])],
            'kind' => ['nullable', Rule::in(TelegramOutreachMessage::KINDS)],
            'replied' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $query = TelegramOutreachMessage::query()->orderBy('id');

        foreach (['campaign', 'status', 'kind'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        if (! empty($data['account'])) {
            $query->where('telegram_account_id', (int) $data['account']);
        }

        if (array_key_exists('replied', $data) && $data['replied'] !== null) {
            $request->boolean('replied') ? $query->whereNotNull('replied_at') : $query->whereNull('replied_at');
        }

        $rows = $query->limit((int) ($data['limit'] ?? 500))->get();

        return $this->json([
            'count' => $rows->count(),
            'messages' => $rows->map(fn (TelegramOutreachMessage $m): array => $this->row($m))->all(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->checkReaderToken($request);

        $cancelled = TelegramOutreachMessage::query()
            ->whereKey($id)
            ->where('status', TelegramOutreachMessage::STATUS_PENDING)
            ->update(['status' => TelegramOutreachMessage::STATUS_CANCELLED, 'updated_at' => now()]);

        if ($cancelled === 0) {
            return $this->json(['error' => 'No such message waiting to be sent.'], 422);
        }

        return $this->json(['message' => $this->row(TelegramOutreachMessage::query()->findOrFail($id))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(TelegramOutreachMessage $m): array
    {
        return [
            'id' => $m->id,
            'account_id' => $m->telegram_account_id,
            'campaign' => $m->campaign,
            'kind' => $m->kind,
            'to' => [
                'id' => $m->target_user_id,
                'username' => $m->target_username,
                'name' => $m->target_name,
                'link' => $m->target_username ? 'https://t.me/' . $m->target_username : null,
            ],
            'source' => $m->source,
            'groups' => $m->groups ?? [],
            'text' => $m->text,
            'note' => $m->note,
            'status' => $m->status,
            'attempts' => $m->attempts,
            'error' => $m->error,
            'queued_at' => $m->created_at?->toDateTimeString(),
            'sent_at' => $m->sent_at?->toDateTimeString(),
            'replied_at' => $m->replied_at?->toDateTimeString(),
            'last_reply_at' => $m->last_reply_at?->toDateTimeString(),
            'last_reply_text' => $m->last_reply_text,
            'replies' => $m->replies,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, TelegramListener>
     */
    private function outreachListeners()
    {
        return TelegramListener::query()
            ->with('account')
            ->where('is_enabled', true)
            ->whereNotNull('telegram_account_id')
            ->orderBy('name')
            ->get()
            ->filter(fn (TelegramListener $l): bool => $l->hasDuty(TelegramListener::DUTY_OUTREACH))
            ->values();
    }

    private function isOutreachAccount(int $accountId): bool
    {
        return $this->outreachListeners()->contains(fn (TelegramListener $l): bool => (int) $l->telegram_account_id === $accountId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
