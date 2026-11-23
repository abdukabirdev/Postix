<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramOwnerMessage;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The voices and videos already in the chats (2026-11-23, "прочитать
 * последние 7 дней и найти все медиа"): the private chat of every person
 * we know is read back $days, and each voice, round video and video - his
 * and theirs - goes where OwnerMessageLog puts the new ones, with its file.
 *
 * Asked from the panel or `telegram:voices-backfill` (request()); done by
 * the process that holds the account (tick(), on a cron), a few people a
 * tick, so the account keeps working. Each process reads only the people
 * it writes to (DutyOwners) and keeps its own progress. A message already
 * kept is not taken twice.
 *
 * Ours is passed by: the auto replies' voices go up with a duration of 0,
 * his and theirs come from a phone with the real one.
 */
final class OwnerMessageBackfill
{
    public const REQUEST_KEY = 'voices.backfill';

    public const MAX_DAYS = 30;

    /** One tick does not hold the process longer than this, seconds. */
    private const BUDGET_SECONDS = 25;

    private const PAGE = 100;

    /** A chat is not read further back than this many messages. */
    private const MAX_MESSAGES_PER_CHAT = 3000;

    /**
     * Asks every process to read the chats back $days.
     */
    public function request(int $days): array
    {
        $request = [
            /* Two asks in the same second are two searches. */
            'id' => now()->format('YmdHis') . '-' . bin2hex(random_bytes(3)),
            'days' => max(1, min(self::MAX_DAYS, $days)),
            'requested_at' => now()->toIso8601String(),
        ];

        TelegramSetting::set(self::REQUEST_KEY, $request);

        return $request;
    }

    /**
     * The request and how far each process got.
     *
     * @return array{request: array<string, mixed>|null, progress: array<string, array<string, mixed>>}
     */
    public function status(): array
    {
        $request = TelegramSetting::get(self::REQUEST_KEY);
        $progress = [];

        if (is_array($request)) {
            foreach (TelegramSetting::query()->where('key', 'like', self::REQUEST_KEY . '.%')->get() as $row) {
                $value = $row->value;

                if (is_array($value) && ($value['request_id'] ?? null) === ($request['id'] ?? null)) {
                    $progress[substr($row->key, strlen(self::REQUEST_KEY) + 1)] = $value;
                }
            }
        }

        return ['request' => is_array($request) ? $request : null, 'progress' => $progress];
    }

    /**
     * A part of the work for the process holding the account ($listenerKey;
     * null is Driver Check). $telegram is the account's API.
     */
    public function tick(object $telegram, ?string $listenerKey): void
    {
        $request = TelegramSetting::get(self::REQUEST_KEY);

        if (! is_array($request) || ! isset($request['id'], $request['days'])) {
            return;
        }

        $progressKey = self::REQUEST_KEY . '.' . ($listenerKey ?? 'driver_check');
        $progress = TelegramSetting::get($progressKey);

        if (! is_array($progress) || ($progress['request_id'] ?? null) !== $request['id']) {
            $progress = [
                'request_id' => $request['id'],
                'status' => 'running',
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
                'people_total' => 0,
                'people_done' => [],
                'messages_read' => 0,
                'found' => 0,
                'kept' => 0,
                'already' => 0,
                'ours' => 0,
                'files' => 0,
                'errors' => [],
            ];
        }

        if ($progress['status'] === 'done') {
            return;
        }

        $people = $this->people($listenerKey);
        $progress['people_total'] = count($people);
        $since = now()->subDays((int) $request['days'])->getTimestamp();
        $deadline = microtime(true) + self::BUDGET_SECONDS;

        foreach ($people as $person) {
            if (in_array($person->id, $progress['people_done'], true)) {
                continue;
            }

            if (microtime(true) >= $deadline) {
                TelegramSetting::set($progressKey, $progress);

                return;
            }

            try {
                $this->readChat($telegram, $person, $listenerKey, $since, $progress);
            } catch (Throwable $e) {
                $progress['errors'][] = mb_substr($person->name . ': ' . $e->getMessage(), 0, 300);
                $progress['errors'] = array_slice($progress['errors'], -20);

                Log::warning('Voice backfill: chat not read', ['operation_user_id' => $person->id, 'error' => $e->getMessage()]);
            }

            $progress['people_done'][] = $person->id;
            TelegramSetting::set($progressKey, $progress);
        }

        $progress['status'] = 'done';
        $progress['finished_at'] = now()->toIso8601String();
        TelegramSetting::set($progressKey, $progress);

        Log::info('Voice backfill: done', [
            'listener' => $listenerKey,
            'people' => $progress['people_total'],
            'found' => $progress['found'],
            'kept' => $progress['kept'],
        ]);
    }

    /**
     * Whether a raw MTProto message carries a voice, a round video or a
     * video, and which: [kind, seconds] or null (a GIF is not one).
     *
     * @param array<string, mixed> $message
     * @return array{0: string, 1: int}|null
     */
    public static function spoken(array $message): ?array
    {
        $media = $message['media'] ?? null;

        if (! is_array($media) || ($media['_'] ?? null) !== 'messageMediaDocument') {
            return null;
        }

        $kind = null;
        $seconds = 0;

        foreach ((array) ($media['document']['attributes'] ?? []) as $attribute) {
            switch ((string) ($attribute['_'] ?? '')) {
                case 'documentAttributeAnimated':
                    return null;

                case 'documentAttributeAudio':
                    if (! empty($attribute['voice'])) {
                        $kind = TelegramOwnerMessage::KIND_VOICE;
                        $seconds = (int) round((float) ($attribute['duration'] ?? 0));
                    }

                    break;

                case 'documentAttributeVideo':
                    $kind = ! empty($attribute['round_message']) ? TelegramOwnerMessage::KIND_VIDEO_NOTE : TelegramOwnerMessage::KIND_VIDEO;
                    $seconds = (int) round((float) ($attribute['duration'] ?? 0));

                    break;
            }
        }

        return $kind === null ? null : [$kind, $seconds];
    }

    /**
     * @return list<OperationUser>
     */
    private function people(?string $listenerKey): array
    {
        $owners = app(DutyOwners::class);

        return OperationUser::query()
            /* Some are known only by the username (RAJABOVA, 11-23). */
            ->where(fn ($query) => $query->where('telegram_id', '>', 0)->orWhere('telegram_username', '!=', ''))
            ->orderBy('id')
            ->get()
            ->filter(fn (OperationUser $person): bool => $owners->penaltyOwner($person->roleOrDefault()) === $listenerKey)
            ->values()
            ->all();
    }

    /**
     * @param array<string, mixed> $progress
     */
    private function readChat(object $telegram, OperationUser $person, ?string $listenerKey, int $since, array &$progress): void
    {
        $chatId = (int) $person->telegram_id;

        if ($chatId <= 0) {
            $username = $person->telegramUsername();

            if ($username === null || $username === '' || ! method_exists($telegram, 'getId')) {
                return;
            }

            $chatId = (int) $telegram->getId('@' . $username);

            if ($chatId <= 0) {
                return;
            }
        }

        $offsetId = 0;
        $read = 0;

        while ($read < self::MAX_MESSAGES_PER_CHAT) {
            $page = (array) $telegram->messages->getHistory([
                'peer' => $chatId,
                'offset_id' => $offsetId,
                'offset_date' => 0,
                'add_offset' => 0,
                'limit' => self::PAGE,
                'max_id' => 0,
                'min_id' => 0,
                'hash' => 0,
            ]);

            $messages = array_values(array_filter((array) ($page['messages'] ?? []), 'is_array'));

            if ($messages === []) {
                return;
            }

            foreach ($messages as $message) {
                $read++;
                $progress['messages_read']++;
                $offsetId = (int) ($message['id'] ?? $offsetId);

                if ((int) ($message['date'] ?? 0) < $since) {
                    return;
                }

                $this->take($telegram, $person, $listenerKey, $chatId, $message, $progress);
            }

            if (count($messages) < self::PAGE) {
                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $progress
     */
    private function take(object $telegram, OperationUser $person, ?string $listenerKey, int $chatId, array $message, array &$progress): void
    {
        $spoken = self::spoken($message);

        if ($spoken === null) {
            return;
        }

        [$kind, $seconds] = $spoken;
        $out = ! empty($message['out']);
        $progress['found']++;

        /* The auto replies' voices go up with no duration. */
        if ($out && $kind === TelegramOwnerMessage::KIND_VOICE && $seconds === 0) {
            $progress['ours']++;

            return;
        }

        $messageId = (int) ($message['id'] ?? 0);

        if (TelegramOwnerMessage::query()->where('chat_id', $chatId)->where('message_id', $messageId)->exists()) {
            $progress['already']++;

            return;
        }

        $row = app(OwnerMessageLog::class)->record(
            person: $person,
            listenerKey: $listenerKey,
            chatId: $chatId,
            messageId: $messageId,
            replyTo: isset($message['reply_to']['reply_to_msg_id']) ? (int) $message['reply_to']['reply_to_msg_id'] : null,
            kind: $kind,
            text: is_string($message['message'] ?? null) ? $message['message'] : null,
            seconds: $seconds,
            date: (int) ($message['date'] ?? 0),
            direction: $out ? TelegramOwnerMessage::DIRECTION_OUT : TelegramOwnerMessage::DIRECTION_IN,
        );

        if ($row === null) {
            return;
        }

        $progress['kept']++;

        if (app(OwnerMessageLog::class)->downloadRaw($telegram, $row, (array) $message['media'])) {
            $progress['files']++;
        }
    }
}
