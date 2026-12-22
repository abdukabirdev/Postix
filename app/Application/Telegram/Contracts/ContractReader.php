<?php

declare(strict_types=1);

namespace App\Application\Telegram\Contracts;

use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramContractMessage;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the contracts group into telegram_contracts, oldest first, from a
 * cursor: the first run goes through the whole history, a few pages a
 * tick; then each tick takes what is new, and after a stop of the process
 * nothing is missed. Reads only: writes nothing to the group and does not
 * mark it as read.
 *
 * Every message is saved by its id, so reading one again changes nothing
 * but what was edited: the newest page is read again now and then for that.
 *
 * Run by the process whose account has the duty (DutyOwners, "contracts").
 */
final class ContractReader
{
    public const STATE = 'contracts.reader';

    private const PAGE = 100;

    private const CHANNEL_OFFSET = 1_000_000_000_000;

    /**
     * How far the reading is, for the report.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = TelegramSetting::get(self::STATE);
        $chatId = (int) config('contracts.chat_id');

        /* Another group: from its beginning. */
        if (! is_array($state) || (int) ($state['chat_id'] ?? 0) !== $chatId) {
            return [
                'chat_id' => $chatId,
                'last_id' => 0,
                'top_id' => 0,
                'started_at' => null,
                'caught_up_at' => null,
                'checked_at' => null,
                'edits_at' => 0,
                'error' => null,
            ];
        }

        return $state;
    }

    /**
     * The same for the page: its state in a word, the share read, the times.
     *
     * @return array{status: string, percent: int, checked_at: Carbon|null, error: string|null}
     */
    public function progress(): array
    {
        $state = $this->state();
        $checked = $state['checked_at'] === null ? null : Carbon::parse($state['checked_at'])->setTimezone((string) config('app.timezone'));
        $top = max(1, (int) ($state['top_id'] ?? 0));

        return [
            'status' => match (true) {
                $checked === null => 'waiting',
                /* A tick is every 30 seconds: silent for five minutes is a stopped process. */
                $checked->lt(now()->subMinutes(5)) => 'stale',
                $state['error'] !== null => 'error',
                $state['caught_up_at'] === null => 'reading',
                default => 'done',
            },
            'percent' => $state['caught_up_at'] !== null ? 100 : min(99, intdiv((int) $state['last_id'] * 100, $top)),
            'checked_at' => $checked,
            'error' => $state['error'],
        ];
    }

    public function tick(object $telegram): void
    {
        $state = $this->state();

        if ($state['chat_id'] === 0) {
            return;
        }

        $state['started_at'] ??= now()->toIso8601String();

        try {
            $this->read($telegram, $state);
            $state['error'] = null;
        } catch (Throwable $e) {
            /* Not a member, a flood wait: said in the report, tried again at the next tick from the same place. */
            if ($state['error'] !== $e->getMessage()) {
                Log::warning('Contracts: the group was not read', ['chat_id' => $state['chat_id'], 'error' => $e->getMessage()]);
            }

            $state['error'] = $e->getMessage();
        }

        $state['checked_at'] = now()->toIso8601String();
        TelegramSetting::set(self::STATE, $state);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function read(object $telegram, array &$state): void
    {
        $chatId = (int) $state['chat_id'];

        /* How far there is to go, for the progress on the page. */
        if ((int) ($state['top_id'] ?? 0) === 0) {
            $state['top_id'] = (int) max([0, ...array_column($this->page($telegram, $chatId, 0, 0)['messages'], 'id')]);
        }

        for ($i = 0; $i < max(1, (int) config('contracts.pages_per_tick', 5)); $i++) {
            $last = (int) $state['last_id'];

            /* The page right after the cursor: 100 up from the message next to it. */
            $page = $this->page($telegram, $chatId, $last + 1, -self::PAGE);
            $new = array_values(array_filter($page['messages'], static fn (array $message): bool => (int) ($message['id'] ?? 0) > $last));

            if ($new === []) {
                if ($last === 0) {
                    throw new \RuntimeException('Telegram gave no messages of the group from its beginning');
                }

                $state['caught_up_at'] ??= now()->toIso8601String();

                break;
            }

            $state['last_id'] = $this->save($chatId, $new, $page['names']);
            TelegramSetting::set(self::STATE, $state);
        }

        $every = (int) config('contracts.edits_every', 600);

        if ($state['caught_up_at'] !== null && now()->getTimestamp() - (int) $state['edits_at'] >= $every) {
            $page = $this->page($telegram, $chatId, 0, 0);
            $last = (int) $state['last_id'];

            /* What is newer than the cursor is left to the next tick: the order stays. */
            $this->save($chatId, array_filter($page['messages'], static fn (array $message): bool => (int) ($message['id'] ?? 0) <= $last), $page['names']);
            $state['edits_at'] = now()->getTimestamp();
        }
    }

    /**
     * @return array{messages: list<array<string, mixed>>, names: array<int, string>}
     */
    private function page(object $telegram, int $chatId, int $offsetId, int $addOffset): array
    {
        $page = (array) $telegram->messages->getHistory([
            'peer' => $chatId,
            'offset_id' => $offsetId,
            'offset_date' => 0,
            'add_offset' => $addOffset,
            'limit' => self::PAGE,
            'max_id' => 0,
            'min_id' => 0,
            'hash' => 0,
        ]);

        $names = [];

        foreach ((array) ($page['users'] ?? []) as $user) {
            if (is_array($user) && isset($user['id'])) {
                $names[(int) $user['id']] = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            }
        }

        return [
            'messages' => array_values(array_filter((array) ($page['messages'] ?? []), 'is_array')),
            'names' => $names,
        ];
    }

    /**
     * Saves the messages in the order they were written.
     *
     * @param array<array<string, mixed>> $messages
     * @param array<int, string> $names
     *
     * @return int the last message's id
     */
    private function save(int $chatId, array $messages, array $names): int
    {
        usort($messages, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return DB::transaction(function () use ($chatId, $messages, $names): int {
            $last = 0;

            foreach ($messages as $message) {
                $last = (int) $message['id'];
                $this->take($chatId, $message, $names);
            }

            return $last;
        });
    }

    /**
     * @param array<string, mixed> $message
     * @param array<int, string> $names
     */
    private function take(int $chatId, array $message, array $names): void
    {
        $text = trim((string) ($message['message'] ?? ''));

        if (($message['_'] ?? 'message') !== 'message' || $text === '') {
            return;
        }

        $key = ['chat_id' => $chatId, 'message_id' => (int) $message['id']];
        $card = ContractCard::parse($text);

        if ($card !== null) {
            /* A reaction changes edit_date too, with edit_hide. */
            $edited = empty($message['edit_hide']) ? (int) ($message['edit_date'] ?? 0) : 0;

            TelegramContract::query()->updateOrCreate($key, $card + [
                'posted_at' => $this->time((int) ($message['date'] ?? 0)),
                'raw_text' => $text,
                'edited_at' => $edited > 0 ? $this->time($edited) : null,
            ]);

            return;
        }

        $fromId = $this->peerId($message['from_id'] ?? null);
        $replyTo = (int) ($message['reply_to']['reply_to_msg_id'] ?? 0);
        $contract = $replyTo > 0 ? $this->contractOf($chatId, $replyTo) : null;

        TelegramContractMessage::query()->updateOrCreate($key, [
            'telegram_contract_id' => $contract?->id,
            'reply_to' => $replyTo > 0 ? $replyTo : null,
            'from_id' => $fromId,
            'from_name' => ($names[$fromId ?? 0] ?? '') !== '' ? mb_substr($names[$fromId], 0, 255) : null,
            'is_lawyer' => in_array($fromId, array_map('intval', (array) config('contracts.lawyer_ids', [])), true),
            'text' => $text,
            'written_at' => $this->time((int) ($message['date'] ?? 0)),
        ]);

        if ($contract !== null) {
            $this->answer($contract);
        }
    }

    /**
     * The contract a reply is about: the card itself, or the one the
     * answered message belongs to.
     */
    private function contractOf(int $chatId, int $messageId): ?TelegramContract
    {
        return TelegramContract::query()->where('chat_id', $chatId)->where('message_id', $messageId)->first()
            ?? TelegramContractMessage::query()->where('chat_id', $chatId)->where('message_id', $messageId)->first()?->contract;
    }

    /**
     * The terms of a contract from everything the lawyer wrote to it. He
     * answered twice: the later terms count, the text keeps both.
     */
    private function answer(TelegramContract $contract): void
    {
        $answers = $contract->messages()->where('is_lawyer', true)->orderBy('message_id')->get();

        $terms = null;
        $from = null;

        foreach ($answers as $answer) {
            $parsed = LawyerTerms::parse($answer->text);

            if ($parsed !== null) {
                $terms = $parsed;
                $from = $answer;
            }
        }

        $from ??= $answers->last();

        /* He wrote, but no terms were found in it: for a client that is to be looked at. */
        $terms ??= array_fill_keys(['decision', 'prepayment_percent', 'prepayment_minimum', 'vehicle_after_payment', 'rest_percent', 'rest_due', 'rest_days', 'extra_terms'], null)
            + ['under_control' => false, 'needs_review' => $from !== null && $contract->party === TelegramContract::PARTY_CLIENT];

        $contract->update($terms + [
            'answered_at' => $from?->written_at,
            'answered_by' => $from?->from_name,
            'answer_text' => $answers->isEmpty() ? null : $answers->pluck('text')->implode("\n"),
        ]);
    }

    private function time(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, (string) config('app.timezone'));
    }

    /** A peer as MadelineProto gives it: the id itself, or a Peer. */
    private function peerId(mixed $peer): ?int
    {
        if (is_numeric($peer)) {
            return (int) $peer === 0 ? null : (int) $peer;
        }

        return match (is_array($peer) ? ($peer['_'] ?? '') : '') {
            'peerUser' => (int) $peer['user_id'],
            'peerChat' => -(int) $peer['chat_id'],
            'peerChannel' => -self::CHANNEL_OFFSET - (int) $peer['channel_id'],
            default => null,
        };
    }
}
