<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Enums\QueryStatus;
use App\Models\Telegram\TelegramSenderBotCargo;
use App\Models\Telegram\TelegramSenderBotCargoRound;
use App\Models\Telegram\TelegramSenderBotPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The cargo requests from the channel go by their status in the CRM (the
 * owner, 12-10):
 *
 * - before each round the CRM is asked (GET /v1/queries?filter[custom_id]=…);
 *   only a request that is "Актуальный" or "Поиск перевозчика"
 *   (QueryStatus::isActual) goes, and it goes again and again, `interval`
 *   apart, for as long as it stays so - rarer the more it went (SLOWER,
 *   the owner, 12-22: a group's admin complained of too many posts);
 * - once it is not (another status, cancelled, gone from the CRM), it is
 *   stopped - the requests between their rounds are asked every
 *   CHECK_EVERY seconds for that; its copies stay in the groups (the owner,
 *   12-14: no more deleting them);
 * - each request is kept by its number (custom_id, what everything of ours
 *   goes by): its last status, how many times and when it went.
 *
 * The CRM cannot answer (down, slow, our login refused): a request goes as
 * before the CRM (the owner, 12-14: "при ошибке пусть отправит как раньше
 * 8 раз") - up to the channel's `times` rounds, and only one younger than
 * WITHOUT_CRM_HOURS; past that it waits for the CRM, tried again in
 * RETRY_MINUTES, and goes on once the CRM calls it actual. No CRM login in
 * .env: the requests go as before, `times` rounds.
 */
final class SenderBotCrm
{
    public const ACTUAL = 'actual';

    public const OFF = 'off';

    /** The CRM does not know the request yet: wait. */
    public const UNKNOWN = 'unknown';

    /** The CRM itself failed (login refused, down, slow): it may go the old way (goesWithoutCrm). */
    public const DOWN = 'down';

    /** A request between its rounds is asked this often, seconds. */
    public const CHECK_EVERY = 300;

    /** A round waits this long when the CRM cannot say, minutes. */
    public const RETRY_MINUTES = 5;

    /** Before a round an answer younger than this is enough, seconds. */
    private const FRESH = 60;

    /** A request the CRM never knew is given up after this, hours. */
    private const MISSING_HOURS = 24;

    /** While the CRM fails, only a request younger than this goes without it, hours: old ones wait for the CRM. */
    private const WITHOUT_CRM_HOURS = 24;

    /** Requests asked in one look between the rounds. */
    private const SWEEP = 20;

    /** After this many rounds the channel's pause is this many times longer (30 min: 1 h, 2 h, 4 h). */
    private const SLOWER = [30 => 8, 20 => 4, 10 => 2];

    /** A request number the CRM knows (EGS22552); one without ("msg123") is not asked. */
    private const NUMBER = '/^[A-Z]{2,6}\d+$/';

    private const NOT_FOUND = 'not_found';

    /** After the CRM failed to answer it is not asked again for this, seconds (it may hang 5 s a request). */
    private const DOWN_SECONDS = 60;

    /** Until when the CRM is taken for down (unix time). */
    private int $downUntil = 0;

    /** Why it is: the requests not asked meanwhile keep the real reason, not "a moment ago". */
    private string $downError = '';

    public function __construct(
        private readonly CrmApiClient $crm,
        private readonly SenderBotCargo $cargo,
    ) {}

    /** The CRM is asked at all: its login is in .env. */
    public function on(): bool
    {
        return $this->crm->configured();
    }

    /** This post goes while the CRM says its request is actual, not `times` rounds. */
    public static function endless(TelegramSenderBotPost $post): bool
    {
        return $post->isRelay()
            && (bool) $post->until_crm
            && self::knowsNumber($post->relay_ref)
            && app(CrmApiClient::class)->configured();
    }

    /**
     * The pause after round $round of a request that goes while it is
     * actual, minutes: its own one (the channel's, when it has none), then
     * the channel's one made longer by SLOWER. The rounds a manager asked
     * for by "4 times in 4 hours" (SenderBotCargo::quick) keep their pause.
     */
    public static function pauseAfter(TelegramSenderBotPost $post, int $round): int
    {
        $channel = SenderBotRelay::options();
        $own = $post->interval_minutes < 1 ? $channel['interval'] : $post->interval_minutes;

        if ($round < $post->times && $post->times > $channel['times']) {
            return $own;
        }

        foreach (self::SLOWER as $rounds => $longer) {
            if ($round >= $rounds) {
                return $channel['interval'] * $longer;
            }
        }

        return $own;
    }

    /**
     * The CRM failed for this request: does its round go all the same, as
     * before the CRM - fewer than the channel's `times` rounds sent, and
     * fresh?
     */
    public static function goesWithoutCrm(TelegramSenderBotPost $post): bool
    {
        return $post->sent_times < SenderBotRelay::options()['times']
            && $post->created_at !== null
            && $post->created_at->gt(now()->subHours(self::WITHOUT_CRM_HOURS));
    }

    /** May a cargo request with this number be put under the CRM (a new one from the channel)? */
    public static function knowsNumber(?string $ref): bool
    {
        return preg_match(self::NUMBER, (string) $ref) === 1;
    }

    /**
     * Right before a round: what the CRM says of the post's request now.
     *
     * @return self::ACTUAL|self::OFF|self::UNKNOWN|self::DOWN
     */
    public function beforeRound(TelegramSenderBotPost $post): string
    {
        $cargo = $this->cargoOf((string) $post->relay_ref, $post);

        if ($cargo->crm_checked_at === null || $cargo->crm_checked_at->lt(now()->subSeconds(self::FRESH)) || $cargo->crm_error !== null) {
            $this->ask($cargo);
        }

        return $this->verdict($cargo, $post);
    }

    /**
     * Between the rounds: the requests not asked for CHECK_EVERY are asked,
     * and the ones that are no longer actual are stopped.
     *
     * @param callable(string): void $say
     *
     * @return int requests taken out
     */
    public function sweep(callable $say): int
    {
        if (! $this->on()) {
            return 0;
        }

        /* Each request number once, with its newest post. */
        $latest = $this->watched()
            ->selectRaw('relay_ref, MAX(id) as id')
            ->groupBy('relay_ref')
            ->pluck('id', 'relay_ref')
            ->filter(fn (mixed $id, mixed $ref) => self::knowsNumber((string) $ref));

        if ($latest->isEmpty()) {
            return 0;
        }

        $known = TelegramSenderBotCargo::query()->whereIn('custom_id', $latest->keys()->all())->get()->keyBy('custom_id');
        $stale = now()->subSeconds(self::CHECK_EVERY);

        $refs = $latest->keys()
            ->map(fn (mixed $ref) => (string) $ref)
            ->filter(function (string $ref) use ($known, $stale): bool {
                $checked = $known->get($ref)?->crm_checked_at;

                return $checked === null || $checked->lt($stale);
            })
            ->sortBy(fn (string $ref) => $known->get($ref)?->crm_checked_at?->getTimestamp() ?? 0)
            ->take(self::SWEEP);

        $out = 0;

        foreach ($refs as $ref) {
            $post = TelegramSenderBotPost::query()->find($latest[$ref]);

            if ($post === null) {
                continue;
            }

            $cargo = $this->cargoOf($ref, $post);
            $this->ask($cargo);

            /* The CRM does not answer: the rest wait for the next look. */
            if ($this->downUntil > now()->getTimestamp()) {
                break;
            }

            if ($this->verdict($cargo, $post) === self::OFF) {
                $out += $this->takeOut($ref, $say) ? 1 : 0;
            }
        }

        return $out;
    }

    /**
     * The request is not actual any more: each running or paused post of it
     * is stopped, its manager in the bot told. Its copies stay in the groups
     * (the owner, 12-14: "пусть все останется").
     *
     * @param callable(string): void $say
     *
     * @return bool anything was stopped
     */
    public function takeOut(string $ref, callable $say): bool
    {
        $cargo = TelegramSenderBotCargo::query()->where('custom_id', $ref)->first();
        $status = $cargo?->status();
        $label = $status?->label() ?? ($cargo?->crm_error === self::NOT_FOUND ? 'нет в CRM' : (string) $cargo?->crm_status);
        /* Not only the watched ones: a stopped request started again by its manager is stopped once more. */
        $posts = TelegramSenderBotPost::query()
            ->where('relay_ref', $ref)
            ->whereIn('status', TelegramSenderBotPost::OPEN)
            ->get();
        $changed = false;

        foreach ($posts as $post) {
            $stopped = TelegramSenderBotPost::query()
                ->whereKey($post->id)
                ->whereIn('status', TelegramSenderBotPost::OPEN)
                ->update([
                    'status' => TelegramSenderBotPost::STATUS_STOPPED,
                    'stopped_by' => 'crm',
                    'next_at' => null,
                    'paused_at' => null,
                    'finished_at' => now(),
                ]) > 0;

            if (! $stopped) {
                continue;
            }

            $changed = true;

            SenderBotHistory::add('cargo_crm_off', post: $post, data: ['ref' => $ref, 'status' => $label]);

            if ($post->sent_times > 0) {
                $this->cargo->removed($post, $label);
            }
        }

        if ($cargo !== null && $cargo->removed_at === null) {
            $cargo->forceFill(['removed_at' => now(), 'removed_status' => $cargo->crm_status])->save();
        }

        if ($changed) {
            Log::info('Sender bot: a cargo request is not actual in the CRM, stopped, its copies stay', ['ref' => $ref, 'status' => $label]);
            $say("cargo {$ref}: CRM says \"{$label}\", stopped, its copies stay");
        }

        return $changed;
    }

    /**
     * A round of a cargo request went: kept by its number - how many times,
     * when, how many copies.
     */
    public function recordRound(TelegramSenderBotPost $post, int $round, int $groups, int $copies): void
    {
        if (! $post->isRelay()) {
            return;
        }

        try {
            $cargo = $this->cargoOf((string) $post->relay_ref, $post);

            $cargo->forceFill([
                'sender_bot_post_id' => $post->id,
                'rounds' => $cargo->rounds + 1,
                'copies' => $cargo->copies + $copies,
                'first_sent_at' => $cargo->first_sent_at ?? now(),
                'last_sent_at' => now(),
            ])->save();

            TelegramSenderBotCargoRound::query()->create([
                'cargo_id' => $cargo->id,
                'sender_bot_post_id' => $post->id,
                'round' => $round,
                'groups' => $groups,
                'copies' => $copies,
                'crm_status' => $cargo->crm_status,
                'sent_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Sender bot: a cargo round was not kept', ['post' => $post->id, 'ref' => $post->relay_ref, 'error' => $e->getMessage()]);
        }
    }

    /** A copy put off for the network got there later: counted with its round. */
    public function copyRetried(TelegramSenderBotPost $post, int $round): void
    {
        if (! $post->isRelay()) {
            return;
        }

        try {
            $cargo = TelegramSenderBotCargo::query()->where('custom_id', (string) $post->relay_ref)->first();

            if ($cargo === null) {
                return;
            }

            $cargo->increment('copies');
            TelegramSenderBotCargoRound::query()
                ->where('cargo_id', $cargo->id)
                ->where('sender_bot_post_id', $post->id)
                ->where('round', $round)
                ->increment('copies');
        } catch (Throwable $e) {
            Log::warning('Sender bot: a late copy of a cargo request was not counted', ['post' => $post->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The cargo requests still to watch: running or paused under the CRM.
     *
     * @return Builder<TelegramSenderBotPost>
     */
    private function watched(): Builder
    {
        return TelegramSenderBotPost::query()
            ->whereNotNull('relay_ref')
            ->whereNull('delete_asked_at')
            ->whereIn('status', TelegramSenderBotPost::OPEN)
            ->where('until_crm', true);
    }

    private function ask(TelegramSenderBotCargo $cargo): void
    {
        if ($this->downUntil > now()->getTimestamp()) {
            $cargo->forceFill(['crm_checked_at' => now(), 'crm_error' => $this->downError !== '' ? $this->downError : 'CRM did not answer a moment ago'])->save();

            return;
        }

        try {
            $row = $this->crm->findQuery($cargo->custom_id);
        } catch (Throwable $e) {
            Log::warning('Sender bot: the CRM did not say the status of a cargo request', ['ref' => $cargo->custom_id, 'error' => $e->getMessage()]);
            $this->downError = mb_substr($e->getMessage(), 0, 255);
            $cargo->forceFill(['crm_checked_at' => now(), 'crm_error' => $this->downError])->save();
            $this->downUntil = now()->getTimestamp() + self::DOWN_SECONDS;

            return;
        }

        if ($row === null) {
            $cargo->forceFill(['crm_checked_at' => now(), 'crm_error' => self::NOT_FOUND])->save();

            return;
        }

        $status = isset($row['query_status_id']) && is_numeric($row['query_status_id']) ? (int) $row['query_status_id'] : null;

        /* Cancelled whatever the status says. */
        if (! empty($row['cancelled_at'])) {
            $status = QueryStatus::CANCELED->value;
        }

        if ($cargo->crm_status !== null && $cargo->crm_status !== $status) {
            Log::info('Sender bot: a cargo request changed its CRM status', ['ref' => $cargo->custom_id, 'from' => $cargo->crm_status, 'to' => $status]);
        }

        $cargo->forceFill([
            'crm_query_id' => isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : $cargo->crm_query_id,
            'crm_status' => $status,
            'crm_checked_at' => now(),
            'crm_error' => null,
        ])->save();
    }

    /**
     * @return self::ACTUAL|self::OFF|self::UNKNOWN|self::DOWN
     */
    private function verdict(TelegramSenderBotCargo $cargo, TelegramSenderBotPost $post): string
    {
        if ($cargo->crm_error === self::NOT_FOUND) {
            /* It was in the CRM and is gone, or the CRM never had it for a day. */
            return $cargo->crm_query_id !== null || $post->created_at?->lt(now()->subHours(self::MISSING_HOURS))
                ? self::OFF
                : self::UNKNOWN;
        }

        if ($cargo->crm_error !== null) {
            return self::DOWN;
        }

        return $cargo->status()?->isActual() ? self::ACTUAL : self::OFF;
    }

    private function cargoOf(string $ref, TelegramSenderBotPost $post): TelegramSenderBotCargo
    {
        return TelegramSenderBotCargo::query()->firstOrCreate(['custom_id' => $ref], ['sender_bot_post_id' => $post->id]);
    }
}
