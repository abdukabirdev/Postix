<?php

declare(strict_types=1);

namespace App\Application\Telegram\Contracts;

use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The lawyer's terms into the CRM's contragent cards (the owner, 12-23):
 * POST /v1/external/contragents/legal-reviews/bulk, up to 100 at a time,
 * with a token of its own (CONTRAGENTS_API_TOKEN; empty - nothing is sent).
 *
 * The CRM keeps one review per contragent, found by the INN: of several
 * contracts of one INN the latest answered one with a decision goes. What
 * was sent is remembered by its hash, so an answer goes once, and again
 * only when the lawyer changed it.
 *
 * Started by the scheduler every minute (telegram:contracts-crm); the first
 * runs take the whole history, newest first.
 */
final class ContractCrm
{
    public const STATE = 'contracts.crm';

    /** telegram_contracts.crm_status; an answered contract without one waits to be sent. */
    public const SENT = 'sent';

    public const NOT_FOUND = 'not_found';

    public const INVALID = 'invalid';

    /** The CRM holds a later answer than ours. */
    public const OUTDATED = 'outdated';

    /** Another contract of the same INN has a later answer: that one is sent. */
    public const REPLACED = 'replaced';

    public const NO_INN = 'no_inn';

    public const NO_DECISION = 'no_decision';

    /** Not a status of the table: answered, not sent yet. */
    public const WAITING = 'waiting';

    /** The order of the page. */
    public const STATUSES = [self::SENT, self::WAITING, self::NOT_FOUND, self::INVALID, self::NO_INN, self::NO_DECISION, self::OUTDATED, self::REPLACED];

    private const RESULTS = [
        'created' => self::SENT,
        'updated' => self::SENT,
        'unchanged' => self::SENT,
        'outdated' => self::OUTDATED,
        'not_found' => self::NOT_FOUND,
        'invalid' => self::INVALID,
    ];

    private const PATH = '/v1/external/contragents/legal-reviews/bulk';

    private const BATCH = 100;

    /** The CRM takes 60 requests a minute from all of us. */
    private const BATCHES_PER_RUN = 5;

    private const TIMEOUT_SECONDS = 30;

    private const RETRY_SECONDS = 300;

    private const TERMS = [
        'decision', 'prepayment_percent', 'prepayment_minimum', 'vehicle_after_payment', 'rest_percent',
        'rest_due', 'rest_days', 'under_control', 'extra_terms', 'answer_text', 'answered_by',
    ];

    /**
     * Yes or no only, the CRM refuses a null here. "Prepayment 100%" says
     * nothing about the vehicle, and a "no" would be read as "send it before
     * the money": what the lawyer did not write is left out.
     */
    private const FLAGS = ['prepayment_minimum', 'vehicle_after_payment'];

    public function __construct(private readonly ContractReader $reader) {}

    public function configured(): bool
    {
        return $this->token() !== '';
    }

    /**
     * @return array{checked_at: string|null, sent_at: string|null, retry_at: string|null, error: string|null}
     */
    public function state(): array
    {
        $state = TelegramSetting::get(self::STATE);

        return (is_array($state) ? $state : []) + ['checked_at' => null, 'sent_at' => null, 'retry_at' => null, 'error' => null];
    }

    /**
     * For the page: the sending in a word, the times and how many contracts
     * stand where.
     *
     * @return array{status: string, checked_at: Carbon|null, sent_at: Carbon|null, error: string|null, counts: array<string, int>}
     */
    public function progress(): array
    {
        $state = $this->state();
        $time = static fn (?string $value): ?Carbon => $value === null ? null : Carbon::parse($value)->setTimezone((string) config('app.timezone'));
        $checked = $time($state['checked_at']);
        $counts = $this->counts();

        return [
            'status' => match (true) {
                ! $this->configured() => 'off',
                $this->reader->state()['caught_up_at'] === null => 'reading',
                /* A run is every minute, after an error every five. */
                $checked === null || $checked->lt(now()->subMinutes(10)) => 'stale',
                $state['error'] !== null => 'error',
                $counts[self::WAITING] > 0 => 'sending',
                default => 'done',
            },
            'checked_at' => $checked,
            'sent_at' => $time($state['sent_at']),
            'error' => $state['error'],
            'counts' => $counts,
        ];
    }

    /**
     * @return array<string, int> every status, also those with nothing
     */
    public function counts(): array
    {
        $rows = TelegramContract::query()
            ->whereNotNull('answered_at')
            ->selectRaw('crm_status, COUNT(*) as total')
            ->groupBy('crm_status')
            ->toBase()
            ->get();

        $counts = array_fill_keys(self::STATUSES, 0);

        foreach ($rows as $row) {
            $counts[$row->crm_status ?? self::WAITING] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Sends what is new or changed.
     *
     * @return int how many reviews the CRM answered about
     */
    public function sync(): int
    {
        /* While the history is being read an old answer would go first and be replaced a minute later. */
        if (! $this->configured() || $this->reader->state()['caught_up_at'] === null) {
            return 0;
        }

        $state = $this->state();

        if ($state['retry_at'] !== null && now()->lt(Carbon::parse($state['retry_at']))) {
            return 0;
        }

        $done = 0;
        $error = null;
        $wait = self::RETRY_SECONDS;

        try {
            foreach (array_slice(array_chunk($this->due(), self::BATCH), 0, self::BATCHES_PER_RUN) as $batch) {
                $done += $this->send($batch, $wait);
                $state['sent_at'] = now()->toIso8601String();
            }
        } catch (Throwable $e) {
            /* The whole request failed: said on the page, the same contracts go again later. */
            $error = mb_substr($e->getMessage(), 0, 500);

            if ($state['error'] !== $error) {
                Log::warning('Contracts: the CRM did not take the lawyer\'s terms', ['error' => $error]);
            }
        }

        TelegramSetting::set(self::STATE, [
            'checked_at' => now()->toIso8601String(),
            'error' => $error,
            'retry_at' => $error === null ? null : now()->addSeconds($wait)->toIso8601String(),
        ] + $state);

        return $done;
    }

    /**
     * The INN as the CRM takes it, 7-14 digits: "302 215 290.",
     * "202099756 ОКЭД: 47110". Null when it is not one.
     */
    public static function inn(?string $value): ?string
    {
        if (preg_match('/^\d+(?:[\s-]+\d+)*+(?=$|[\s.,;])/u', trim((string) $value), $m) !== 1) {
            return null;
        }

        $inn = (string) preg_replace('/\D+/', '', $m[0]);

        return strlen($inn) >= 7 && strlen($inn) <= 14 ? $inn : null;
    }

    /**
     * Every answered contract put in its place, and those to be sent now.
     *
     * @return list<array{id: int, hash: string, review: array<string, mixed>}>
     */
    private function due(): array
    {
        $contracts = TelegramContract::query()
            ->whereNotNull('answered_at')
            ->orderByDesc('answered_at')
            ->orderByDesc('message_id')
            ->get(['id', 'inn', 'answered_at', 'crm_status', 'crm_hash', 'crm_sent_at', 'crm_flags', ...self::TERMS]);

        $held = $this->held($contracts);
        $taken = [];
        $due = [];
        $moved = [];

        foreach ($contracts as $contract) {
            $inn = self::inn($contract->inn);
            $status = match (true) {
                $contract->decision === null => self::NO_DECISION,
                $inn === null => self::NO_INN,
                isset($taken[$inn]) => self::REPLACED,
                default => null,
            };

            if ($status === null) {
                $taken[$inn] = true;
                $review = $this->review($contract, (string) $inn, $held[$inn] ?? []);
                $hash = sha1((string) json_encode($review));
                $sent = $contract->crm_hash === $hash;

                /* Not in the CRM, or not taken by it: asked again once a day, the card may have been put right there. */
                $again = in_array($contract->crm_status, [self::NOT_FOUND, self::INVALID], true)
                    && $contract->crm_sent_at?->lt(now()->subDay());

                if (! $sent || $again) {
                    $due[] = ['id' => (int) $contract->id, 'hash' => $hash, 'review' => $review];
                }

                if ($sent) {
                    continue;
                }
            }

            if ($contract->crm_status !== $status) {
                $moved[(string) $status][] = (int) $contract->id;
            }
        }

        foreach ($moved as $status => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $this->mark($chunk, ['crm_status' => $status === '' ? null : $status, 'crm_hash' => null, 'crm_error' => null]);
            }
        }

        return $due;
    }

    /**
     * The yes/no terms the CRM holds from any answer about an INN.
     *
     * @param Collection<int, TelegramContract> $contracts
     *
     * @return array<int|string, array<string, true>> INN => the terms
     */
    private function held(Collection $contracts): array
    {
        $held = [];

        foreach ($contracts as $contract) {
            foreach (array_keys($contract->crm_flags ?? []) as $flag) {
                $held[(string) self::inn($contract->inn)][$flag] = true;
            }
        }

        return $held;
    }

    /**
     * @param array<string, true> $held
     *
     * @return array<string, mixed>
     */
    private function review(TelegramContract $contract, string $inn, array $held): array
    {
        $review = ['tin' => $inn] + $contract->only(self::TERMS) + ['answered_at' => $contract->answered_at->toIso8601String()];

        foreach (self::FLAGS as $flag) {
            if ($review[$flag] !== null) {
                continue;
            }

            /* The CRM keeps what is not sent: an earlier "yes" is taken away by a "no". */
            if (isset($held[$flag])) {
                $review[$flag] = false;
            } else {
                unset($review[$flag]);
            }
        }

        return $review;
    }

    /**
     * @param list<array{id: int, hash: string, review: array<string, mixed>}> $batch
     * @param int $wait how long to hold on after a failure, seconds
     */
    private function send(array $batch, int &$wait): int
    {
        $response = Http::acceptJson()
            ->withToken($this->token())
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(rtrim((string) config('services.crm.api_url'), '/') . self::PATH, ['reviews' => array_column($batch, 'review')]);

        if ($response->failed()) {
            if ($response->status() === 429) {
                $wait = max(60, min(self::RETRY_SECONDS, (int) $response->header('Retry-After')));
            }

            $said = $response->json('message');

            throw new RuntimeException("CRM {$response->status()}" . (is_string($said) && $said !== '' ? ": {$said}" : ''));
        }

        $done = 0;

        foreach ((array) $response->json('data.results') as $result) {
            $sent = is_array($result) ? ($batch[$result['index'] ?? -1] ?? null) : null;
            $status = self::RESULTS[$result['result'] ?? ''] ?? null;

            if ($sent === null || $status === null) {
                continue;
            }

            $this->mark([$sent['id']], [
                'crm_status' => $status,
                'crm_hash' => $sent['hash'],
                'crm_id' => is_numeric($result['crm_id'] ?? null) ? (int) $result['crm_id'] : null,
                'crm_error' => $status === self::INVALID ? $this->errors($result['errors'] ?? null) : null,
                'crm_sent_at' => now(),
            ] + ($status === self::SENT ? ['crm_flags' => json_encode(array_intersect_key($sent['review'], array_flip(self::FLAGS)))] : []));

            $done++;
        }

        if ($done < count($batch)) {
            throw new RuntimeException(sprintf('CRM answered about %d of %d contragents', $done, count($batch)));
        }

        return $done;
    }

    /** {"rest_days": ["..."]} -> "rest_days: ..." */
    private function errors(mixed $errors): ?string
    {
        $lines = [];

        foreach (is_array($errors) ? $errors : [] as $field => $messages) {
            $lines[] = "{$field}: " . implode(' ', array_filter((array) $messages, 'is_string'));
        }

        return $lines === [] ? null : mb_substr(implode('; ', $lines), 0, 500);
    }

    /**
     * Past the model: updated_at stays the contract's own.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $values
     */
    private function mark(array $ids, array $values): void
    {
        TelegramContract::query()->toBase()->whereIn('id', $ids)->update($values);
    }

    private function token(): string
    {
        return trim((string) config('services.crm.contragents_token'));
    }
}
