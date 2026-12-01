<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramOutreachMessage;
use danog\MadelineProto\RPCError\RateLimitError;
use danog\MadelineProto\RPCErrorException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Telegram side of the outreach: the listener switched on for it sends
 * the queued private messages (TelegramOutreachMessage) one at a time, and
 * writes down the answers that come back.
 *
 * A one-off job of a few hours: 100 messages an hour (one every GAP_SECONDS),
 * a follow-up in a talk that is going first. A person Telegram will not
 * deliver to (PEER_FLOOD) is marked and passed by; a flood wait as long as Telegram
 * says; the message waits in the queue meanwhile.
 *
 * $telegram is the account's API (the listener's handler itself).
 */
final class OutreachSender
{
    /** A message stuck "sending" this long: the process died in the middle - it may or may not have gone. */
    private const STUCK_SECONDS = 300;

    private const MAX_ATTEMPTS = 3;

    /** 100 an hour. */
    private const GAP_SECONDS = 36;

    private const REPLY_KEEP = 2000;

    /** Errors after which the same message to the same person will never go. */
    private const PERMANENT_ERRORS = [
        'USERNAME_NOT_OCCUPIED',
        'USERNAME_INVALID',
        'PEER_ID_INVALID',
        'USER_PRIVACY_RESTRICTED',
        'PRIVACY_PREMIUM_REQUIRED',
        'USER_IS_BLOCKED',
        'YOU_BLOCKED_USER',
        'INPUT_USER_DEACTIVATED',
        'USER_DEACTIVATED',
        'USER_IS_BOT',
        'CHAT_WRITE_FORBIDDEN',
        'MESSAGE_TOO_LONG',
        'not present in the internal peer database',
    ];

    /**
     * Sends the next message of this account, when it is time.
     */
    public function flush(object $telegram, int $accountId): void
    {
        $this->releaseStuck($accountId);

        if ($this->pausedUntil($accountId) !== null) {
            return;
        }

        $next = (int) Cache::get($this->nextKey($accountId), 0);

        if ($next > now()->getTimestamp()) {
            return;
        }

        $row = $this->nextRow($accountId);

        if ($row === null) {
            return;
        }

        $claimed = TelegramOutreachMessage::query()
            ->whereKey($row->id)
            ->where('status', TelegramOutreachMessage::STATUS_PENDING)
            ->update([
                'status' => TelegramOutreachMessage::STATUS_SENDING,
                'attempts' => $row->attempts + 1,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $row->refresh();

        $this->send($telegram, $row);

        Cache::put($this->nextKey($accountId), now()->getTimestamp() + self::GAP_SECONDS, 3600);
    }

    /**
     * A private message from someone this account wrote to: their answer.
     * Every row of the person on this account is marked.
     */
    public function noteReply(int $accountId, int $senderId, string $text): bool
    {
        if ($senderId <= 0) {
            return false;
        }

        $rows = TelegramOutreachMessage::query()
            ->where('telegram_account_id', $accountId)
            ->where('target_user_id', $senderId)
            ->where('status', TelegramOutreachMessage::STATUS_SENT)
            ->get();

        if ($rows->isEmpty()) {
            return false;
        }

        $text = trim($text) === '' ? '[media]' : mb_substr($text, 0, self::REPLY_KEEP);

        foreach ($rows as $row) {
            $row->forceFill([
                'replied_at' => $row->replied_at ?? now(),
                'last_reply_at' => now(),
                'last_reply_text' => $text,
                'replies' => $row->replies + 1,
            ])->save();
        }

        return true;
    }

    /**
     * Where the account stands: for the API and the developer.
     *
     * @return array<string, mixed>
     */
    public function status(int $accountId): array
    {
        $paused = $this->pausedUntil($accountId);
        $next = (int) Cache::get($this->nextKey($accountId), 0);

        $counts = TelegramOutreachMessage::query()
            ->where('telegram_account_id', $accountId)
            ->selectRaw('status, kind, COUNT(*) as total')
            ->groupBy('status', 'kind')
            ->get()
            ->map(fn ($r): array => ['status' => $r->status, 'kind' => $r->kind, 'total' => (int) $r->total])
            ->all();

        return [
            'account_id' => $accountId,
            'new_people_today' => $this->sentToday($accountId),
            'per_hour' => intdiv(3600, self::GAP_SECONDS),
            'paused_until' => $paused === null ? null : Carbon::createFromTimestamp($paused['until'], config('app.timezone'))->format('Y-m-d H:i:s'),
            'paused_because' => $paused['reason'] ?? null,
            'next_send_after' => $next > now()->getTimestamp() ? Carbon::createFromTimestamp($next, config('app.timezone'))->format('Y-m-d H:i:s') : null,
            'counts' => $counts,
        ];
    }

    public function sentToday(int $accountId): int
    {
        return TelegramOutreachMessage::query()
            ->where('telegram_account_id', $accountId)
            ->where('kind', TelegramOutreachMessage::KIND_FIRST)
            ->where('status', TelegramOutreachMessage::STATUS_SENT)
            ->where('sent_at', '>=', now()->startOfDay())
            ->count();
    }

    /**
     * @return array{until: int, reason: string}|null
     */
    public function pausedUntil(int $accountId): ?array
    {
        $paused = Cache::get($this->pauseKey($accountId));

        if (! is_array($paused) || (int) ($paused['until'] ?? 0) <= now()->getTimestamp()) {
            return null;
        }

        return ['until' => (int) $paused['until'], 'reason' => (string) ($paused['reason'] ?? '')];
    }

    public function resume(int $accountId): void
    {
        Cache::forget($this->pauseKey($accountId));
        Cache::forget($this->nextKey($accountId));
    }

    /*
    |--------------------------------------------------------------------------
    | Sending
    |--------------------------------------------------------------------------
    */

    private function send(object $telegram, TelegramOutreachMessage $row): void
    {
        /* By username first: an id alone is known only to the account that saw the person in a group. */
        $peer = ($row->target_username ?? '') !== '' ? '@' . ltrim((string) $row->target_username, '@') : (int) $row->target_user_id;

        try {
            $info = (array) $telegram->getInfo($peer);
            $user = (array) ($info['User'] ?? []);

            if ($user === []) {
                $this->fail($row, 'Not a person: ' . (string) ($info['type'] ?? 'unknown') . ' (a channel, group or bot username).');

                return;
            }

            if (! empty($user['bot'])) {
                $this->fail($row, 'A bot, not a person.');

                return;
            }

            if (! empty($user['deleted'])) {
                $this->fail($row, 'Deleted account.');

                return;
            }

            $userId = (int) ($user['id'] ?? $info['bot_api_id'] ?? 0);

            $result = (array) $telegram->messages->sendMessage([
                'peer' => $userId > 0 ? $userId : $peer,
                'message' => $row->text,
                'no_webpage' => true,
            ]);

            $username = $user['username'] ?? ($user['usernames'][0]['username'] ?? null);
            $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));

            $row->forceFill([
                'status' => TelegramOutreachMessage::STATUS_SENT,
                'sent_at' => now(),
                'error' => null,
                'target_user_id' => $userId > 0 ? $userId : $row->target_user_id,
                'target_username' => $row->target_username ?: (is_string($username) ? $username : null),
                'target_name' => $row->target_name ?: ($name !== '' ? mb_substr($name, 0, 255) : null),
                'telegram_message_id' => $this->messageId($result),
            ])->save();

            Log::info('Outreach: sent', ['id' => $row->id, 'account_id' => $row->telegram_account_id, 'kind' => $row->kind, 'to' => $userId]);
        } catch (Throwable $e) {
            $this->failed($row, $e);
        }
    }

    private function failed(TelegramOutreachMessage $row, Throwable $e): void
    {
        $rpc = null;

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RPCErrorException) {
                $rpc = $current;

                break;
            }
        }

        $error = trim(($rpc?->rpc ?? '') . ' ' . $e->getMessage());

        Log::warning('Outreach: send failed', ['id' => $row->id, 'account_id' => $row->telegram_account_id, 'error' => $error]);

        /*
         * Telegram refuses this one person, not the account: the next ones
         * go through (seen 11-30 on two accounts). Marked as not delivered,
         * the queue goes on.
         */
        if (str_contains($error, 'PEER_FLOOD')) {
            $this->fail($row, 'PEER_FLOOD: Telegram did not deliver to this person');

            return;
        }

        $wait = $rpc instanceof RateLimitError ? $rpc->getWaitTime() : null;

        if ($wait === null && preg_match('/FLOOD(?:_PREMIUM)?_WAIT_(\d+)/', $error, $m) === 1) {
            $wait = (int) $m[1];
        }

        if ($wait !== null) {
            $this->pause($row->telegram_account_id, max(1, $wait) + 30, "FLOOD_WAIT {$wait} s");
            $this->backToQueue($row, 'FLOOD ' . $error);

            return;
        }

        foreach (self::PERMANENT_ERRORS as $permanent) {
            if (str_contains($error, $permanent)) {
                $this->fail($row, $error);

                return;
            }
        }

        if ($row->attempts >= self::MAX_ATTEMPTS) {
            $this->fail($row, $error);

            return;
        }

        $this->backToQueue($row, $error);
    }

    private function fail(TelegramOutreachMessage $row, string $error): void
    {
        $row->forceFill([
            'status' => TelegramOutreachMessage::STATUS_FAILED,
            'error' => mb_substr($error, 0, 500),
        ])->save();
    }

    /** Not the message's fault: it goes again later, the try is not counted. */
    private function backToQueue(TelegramOutreachMessage $row, string $error): void
    {
        $row->forceFill([
            'status' => TelegramOutreachMessage::STATUS_PENDING,
            'attempts' => str_contains($error, 'FLOOD') ? max(0, $row->attempts - 1) : $row->attempts,
            'error' => mb_substr($error, 0, 500),
        ])->save();
    }

    private function pause(int $accountId, int $seconds, string $reason): void
    {
        Cache::put($this->pauseKey($accountId), ['until' => now()->getTimestamp() + $seconds, 'reason' => $reason], $seconds + 60);
    }

    /**
     * A follow-up first (someone is waiting for the answer), then a first message.
     */
    private function nextRow(int $accountId): ?TelegramOutreachMessage
    {
        $base = fn () => TelegramOutreachMessage::query()
            ->where('telegram_account_id', $accountId)
            ->where('status', TelegramOutreachMessage::STATUS_PENDING)
            ->orderBy('id');

        $followup = $base()->where('kind', TelegramOutreachMessage::KIND_FOLLOWUP)->first();

        if ($followup !== null) {
            return $followup;
        }

        return $base()->where('kind', TelegramOutreachMessage::KIND_FIRST)->first();
    }

    private function releaseStuck(int $accountId): void
    {
        TelegramOutreachMessage::query()
            ->where('telegram_account_id', $accountId)
            ->where('status', TelegramOutreachMessage::STATUS_SENDING)
            ->where('updated_at', '<', now()->subSeconds(self::STUCK_SECONDS))
            ->update([
                'status' => TelegramOutreachMessage::STATUS_FAILED,
                'error' => 'The process stopped while sending: it may have gone - look at the chat before sending again.',
                'updated_at' => now(),
            ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function messageId(array $result): ?int
    {
        if (isset($result['id']) && is_int($result['id'])) {
            return $result['id'];
        }

        foreach ((array) ($result['updates'] ?? []) as $update) {
            if (! is_array($update)) {
                continue;
            }

            if (($update['_'] ?? '') === 'updateMessageID' && isset($update['id'])) {
                return (int) $update['id'];
            }

            if (isset($update['message']['id'])) {
                return (int) $update['message']['id'];
            }
        }

        return null;
    }

    private function nextKey(int $accountId): string
    {
        return "outreach:next:{$accountId}";
    }

    private function pauseKey(int $accountId): string
    {
        return "outreach:pause:{$accountId}";
    }
}
