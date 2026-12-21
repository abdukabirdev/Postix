<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotBroadcast;
use App\Models\Telegram\TelegramBotBroadcastSend;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * A mailing of a bot to its people (the owner, 12-21: "кнопка для
 * массовой отправки рекламы всем пользователям, как делают другие боты").
 *
 * The panel writes it (text, a photo / video / file, a link button), sends
 * a test to the bot's admin, then starts it for an audience (BotPeople):
 * one row per person (wait). Each minute the bot's own command sends what
 * is waiting (run()) - ~25 a second, under Telegram's 30; the file goes
 * once, then by its file_id. Blocked the bot - marked so; Telegram out of
 * reach - the run stops and goes on next minute. Paused, stopped, or taken
 * back from everyone (within 48 hours: Telegram lets a bot delete its own
 * messages for that long).
 */
final class BotBroadcasts
{
    /** Between two messages: 25 a second at most. */
    private const GAP_US = 40_000;

    /** Telegram lets a bot delete its own message in a private chat this long. */
    public const DELETE_HOURS = 48;

    public const DISK = 'local';

    public function __construct(
        private readonly BotPeople $people,
        private readonly SenderBotSettings $senderSettings,
        private readonly SecurityBotSettings $securitySettings,
    ) {}

    public function api(string $bot): ?BotApi
    {
        return $bot === BotPaymentSettings::SENDER ? $this->senderSettings->api() : $this->securitySettings->api();
    }

    /** The bot's admin in Telegram: the test goes to them. */
    public function adminId(string $bot): ?int
    {
        return $bot === BotPaymentSettings::SENDER ? $this->senderSettings->adminId() : app(SecurityBotAccess::class)->adminId();
    }

    /**
     * Started for its audience: a row per person, then the minute command sends.
     *
     * @param list<int> $chosen for the audience "chosen"
     *
     * @throws DomainException empty | started
     */
    public function start(TelegramBotBroadcast $broadcast, array $chosen = []): int
    {
        if ($broadcast->status !== TelegramBotBroadcast::DRAFT) {
            throw new DomainException('started');
        }

        $ids = $this->people->audience($broadcast->bot, $broadcast->audience, $chosen);

        if ($ids === []) {
            throw new DomainException('empty');
        }

        DB::transaction(static function () use ($broadcast, $ids): void {
            foreach (array_chunk($ids, 500) as $chunk) {
                TelegramBotBroadcastSend::query()->insertOrIgnore(array_map(static fn (int $id): array => [
                    'broadcast_id' => $broadcast->id,
                    'telegram_user_id' => $id,
                    'status' => TelegramBotBroadcastSend::WAIT,
                ], $chunk));
            }

            $broadcast->forceFill([
                'status' => TelegramBotBroadcast::SENDING,
                'total' => count($ids),
                'started_at' => now(),
                'error' => null,
            ])->save();
        });

        Log::info('Bot mailing started', ['bot' => $broadcast->bot, 'id' => $broadcast->id, 'people' => count($ids)]);

        return count($ids);
    }

    /**
     * Taken back from everyone it reached (within 48 hours).
     *
     * @throws DomainException late | not_sent
     */
    public function takeBack(TelegramBotBroadcast $broadcast): void
    {
        if (! in_array($broadcast->status, [TelegramBotBroadcast::SENDING, TelegramBotBroadcast::PAUSED, TelegramBotBroadcast::DONE, TelegramBotBroadcast::CANCELLED], true)) {
            throw new DomainException('not_sent');
        }

        if ($broadcast->started_at === null || $broadcast->started_at->lt(now()->subHours(self::DELETE_HOURS))) {
            throw new DomainException('late');
        }

        /* What has not gone yet does not go. */
        $broadcast->sends()->where('status', TelegramBotBroadcastSend::WAIT)->update(['status' => TelegramBotBroadcastSend::FAILED, 'error' => 'cancelled']);
        $broadcast->forceFill(['status' => TelegramBotBroadcast::DELETING])->save();
    }

    /**
     * The test: the message to one chat (the bot's admin).
     *
     * @throws BotApiError
     * @throws DomainException no_bot
     */
    public function test(TelegramBotBroadcast $broadcast, int $chat): void
    {
        $api = $this->api($broadcast->bot) ?? throw new DomainException('no_bot');

        $this->deliver($api, $broadcast, $chat);
    }

    /**
     * Sends (or takes back) for up to $seconds: the oldest mailing that is
     * running, one at a time.
     *
     * @return int messages handled
     */
    public function run(string $bot, int $seconds): int
    {
        if ($seconds <= 0) {
            return 0;
        }

        $broadcast = TelegramBotBroadcast::query()
            ->where('bot', $bot)
            ->whereIn('status', [TelegramBotBroadcast::SENDING, TelegramBotBroadcast::DELETING])
            ->orderBy('id')
            ->first();

        if ($broadcast === null) {
            return 0;
        }

        $api = $this->api($bot);

        if ($api === null) {
            return 0;
        }

        $lock = Cache::lock('bot-broadcast:' . $bot, $seconds + 30);

        if (! $lock->get()) {
            return 0;
        }

        try {
            return $this->work($api, $broadcast, microtime(true) + $seconds);
        } finally {
            $lock->release();
            $this->count($broadcast);
        }
    }

    private function work(BotApi $api, TelegramBotBroadcast $broadcast, float $until): int
    {
        $handled = 0;
        $deleting = $broadcast->status === TelegramBotBroadcast::DELETING;

        while (microtime(true) < $until) {
            $batch = $broadcast->sends()
                ->where('status', $deleting ? TelegramBotBroadcastSend::SENT : TelegramBotBroadcastSend::WAIT)
                ->when($deleting, static fn ($q) => $q->whereNotNull('message_id'))
                ->orderBy('id')
                ->limit(50)
                ->get();

            if ($batch->isEmpty()) {
                $broadcast->forceFill([
                    'status' => $deleting ? TelegramBotBroadcast::DELETED : TelegramBotBroadcast::DONE,
                    'finished_at' => now(),
                ])->save();

                Log::info('Bot mailing ' . ($deleting ? 'taken back' : 'done'), ['bot' => $broadcast->bot, 'id' => $broadcast->id]);

                return $handled;
            }

            foreach ($batch as $send) {
                if (microtime(true) >= $until) {
                    return $handled;
                }

                $go = $deleting ? $this->remove($api, $send) : $this->sendOne($api, $broadcast, $send);
                $handled++;

                if (! $go) {
                    return $handled;
                }

                usleep(self::GAP_US);
            }

            /* Paused or stopped in the panel meanwhile. */
            $status = TelegramBotBroadcast::query()->whereKey($broadcast->id)->value('status');

            if ($status !== $broadcast->status) {
                return $handled;
            }
        }

        return $handled;
    }

    /** @return bool go on with the next one */
    private function sendOne(BotApi $api, TelegramBotBroadcast $broadcast, TelegramBotBroadcastSend $send): bool
    {
        try {
            $messageId = $this->deliver($api, $broadcast, $send->telegram_user_id);
            $send->forceFill(['status' => TelegramBotBroadcastSend::SENT, 'message_id' => $messageId, 'sent_at' => now(), 'error' => null])->save();

            return true;
        } catch (BotApiError $e) {
            /* Out of reach: the next minute. Too many: wait as told, then the next minute. */
            if ($e->transient) {
                if ($e->getCode() === 429 && $e->retryAfter > 0 && $e->retryAfter <= 30) {
                    sleep($e->retryAfter);
                }

                return false;
            }

            $reason = mb_substr($e->reason(), 0, 255);

            /* The message itself is wrong (the HTML, the file): nobody would get it - paused with the reason. */
            if ($e->getCode() === 400 && preg_match('/parse entities|wrong file|file identifier|IMAGE_PROCESS_FAILED|caption is too long|message is too long|button_url_invalid|BUTTON_URL_INVALID/i', $reason) === 1) {
                $broadcast->forceFill(['status' => TelegramBotBroadcast::PAUSED, 'error' => $reason])->save();
                Log::warning('Bot mailing paused: the message is refused', ['bot' => $broadcast->bot, 'id' => $broadcast->id, 'error' => $reason]);

                return false;
            }

            $send->forceFill([
                'status' => $e->getCode() === 403 ? TelegramBotBroadcastSend::BLOCKED : TelegramBotBroadcastSend::FAILED,
                'error' => $reason,
            ])->save();

            return true;
        }
    }

    /** @return bool go on with the next one */
    private function remove(BotApi $api, TelegramBotBroadcastSend $send): bool
    {
        try {
            $api->call('deleteMessage', ['chat_id' => $send->telegram_user_id, 'message_id' => $send->message_id]);
            $send->forceFill(['status' => TelegramBotBroadcastSend::REMOVED, 'error' => null])->save();
        } catch (BotApiError $e) {
            if ($e->transient) {
                return false;
            }

            /* Gone already, or too old: left as it is. */
            $send->forceFill(['message_id' => null, 'error' => mb_substr('delete: ' . $e->reason(), 0, 255)])->save();
        }

        return true;
    }

    /**
     * One message: the text, or the file with the text under it; the link
     * button under it. The file goes once, then by its file_id.
     *
     * @return int|null the message's id
     *
     * @throws BotApiError
     */
    private function deliver(BotApi $api, TelegramBotBroadcast $broadcast, int $chat): ?int
    {
        $keyboard = self::keyboard($broadcast->buttons);

        $params = array_filter([
            'chat_id' => $chat,
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ], static fn ($v) => $v !== null);

        if ($broadcast->media_kind === null) {
            $result = $api->call('sendMessage', [...$params, 'text' => (string) $broadcast->text]);

            return is_array($result) ? (int) ($result['message_id'] ?? 0) ?: null : null;
        }

        $method = match ($broadcast->media_kind) {
            'photo' => 'sendPhoto',
            'video' => 'sendVideo',
            default => 'sendDocument',
        };
        $field = $broadcast->media_kind === 'photo' || $broadcast->media_kind === 'video' ? $broadcast->media_kind : 'document';
        /* No words under the file: no caption at all (an empty one came out as "null"). */
        if (trim((string) $broadcast->text) !== '') {
            $params['caption'] = (string) $broadcast->text;
        }

        if ($broadcast->media_file_id !== null) {
            $result = $api->call($method, [...$params, $field => $broadcast->media_file_id]);
        } else {
            $path = Storage::disk(self::DISK)->path((string) $broadcast->media_path);
            $result = $api->upload($method, $params, $field, $path, (string) ($broadcast->media_name ?? basename($path)));
            $fileId = self::fileId($result, $field);

            if ($fileId !== null) {
                $broadcast->forceFill(['media_file_id' => $fileId])->save();
            }
        }

        return is_array($result) ? (int) ($result['message_id'] ?? 0) ?: null : null;
    }

    /**
     * The link buttons in their rows, each with its colour (Bot API 9.4
     * `style`; an older app shows the usual one); none - no keyboard.
     *
     * @param array<int, mixed>|null $rows
     * @return array{inline_keyboard: list<list<array<string, string>>>}|null
     */
    public static function keyboard(?array $rows): ?array
    {
        $keyboard = [];

        foreach ($rows ?? [] as $row) {
            $line = [];

            foreach (is_array($row) ? $row : [] as $button) {
                if (! is_array($button) || trim((string) ($button['text'] ?? '')) === '' || trim((string) ($button['url'] ?? '')) === '') {
                    continue;
                }

                $line[] = array_filter([
                    'text' => (string) $button['text'],
                    'url' => (string) $button['url'],
                    'style' => in_array($button['style'] ?? null, TelegramBotBroadcast::STYLES, true) ? $button['style'] : null,
                ], static fn ($v) => $v !== null);
            }

            if ($line !== []) {
                $keyboard[] = $line;
            }
        }

        return $keyboard === [] ? null : ['inline_keyboard' => $keyboard];
    }

    private static function fileId(mixed $message, string $field): ?string
    {
        if (! is_array($message) || ! isset($message[$field])) {
            return null;
        }

        $file = $message[$field];

        /* A photo comes in sizes: the biggest is last. */
        if ($field === 'photo' && is_array($file) && array_is_list($file)) {
            $file = end($file);
        }

        return is_array($file) && isset($file['file_id']) ? (string) $file['file_id'] : null;
    }

    /** The numbers of the mailing from its rows. */
    private function count(TelegramBotBroadcast $broadcast): void
    {
        $by = $broadcast->sends()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        $broadcast->forceFill([
            'sent' => (int) ($by[TelegramBotBroadcastSend::SENT] ?? 0) + (int) ($by[TelegramBotBroadcastSend::REMOVED] ?? 0),
            'failed' => (int) ($by[TelegramBotBroadcastSend::FAILED] ?? 0),
            'blocked' => (int) ($by[TelegramBotBroadcastSend::BLOCKED] ?? 0),
            'removed' => (int) ($by[TelegramBotBroadcastSend::REMOVED] ?? 0),
        ])->save();
    }

    /** The numbers right now, for the panel. */
    public function refresh(TelegramBotBroadcast $broadcast): TelegramBotBroadcast
    {
        $this->count($broadcast);

        return $broadcast;
    }
}
