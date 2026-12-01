<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotLead;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotSend;
use App\Models\Telegram\TelegramSenderBotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The sender bot in numbers, for the panel's overview and the developer's
 * report: today / yesterday / 7 days, a line a day, the copies by hour of
 * today, who posts the most, each group's day, and the queue - what is
 * running, what is late, how many copies the next hour holds.
 *
 * The timestamps are written in the app's time zone (Tashkent), so DATE()
 * and the hour of a row are already Tashkent's.
 */
final class SenderBotStats
{
    /** A round this much past its time means the posting command is behind. */
    private const LATE_SECONDS = 120;

    public function overview(int $days = 14): array
    {
        $today = self::today();
        $week = $today->copy()->subDays(6);

        return [
            'periods' => [
                'today' => $this->period($today, null),
                'yesterday' => $this->period($today->copy()->subDay(), $today),
                'week' => $this->period($week, null),
            ],
            'days' => $this->days(max(1, min(60, $days))),
            'hours' => $this->hours($today),
            'top' => $this->top($week),
            'groups' => $this->groups($today),
            'queue' => $this->queue(),
        ];
    }

    /**
     * What happened between $from and $to (null: now).
     *
     * @return array<string, int>
     */
    public function period(Carbon $from, ?Carbon $to): array
    {
        $between = fn ($query, string $column = 'created_at') => $query
            ->where($column, '>=', $from)
            ->when($to !== null, fn ($q) => $q->where($column, '<', $to));

        $sends = $between(TelegramSenderBotSend::query())
            ->selectRaw('SUM(CASE WHEN error IS NULL THEN 1 ELSE 0 END) as ok, SUM(CASE WHEN error IS NULL THEN 0 ELSE 1 END) as failed')
            ->first();

        $leads = $between(TelegramSenderBotLead::query())
            ->select('status', DB::raw('COUNT(*) as cnt'))
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $posts = $between(TelegramSenderBotPost::query());

        return [
            'requests' => $between(TelegramSenderBotUser::query(), 'requested_at')->count(),
            'approved' => $between(TelegramSenderBotEvent::query())->where('type', 'approved')->count(),
            'posts' => (clone $posts)->count(),
            'posters' => (int) (clone $posts)->distinct()->count('sender_bot_user_id'),
            'rounds' => $between(TelegramSenderBotEvent::query())->where('type', 'round')->count(),
            'copies' => (int) ($sends->ok ?? 0),
            'failed' => (int) ($sends->failed ?? 0),
            'deleted' => $between(TelegramSenderBotSend::query(), 'deleted_at')->count(),
            'leads' => (int) $leads->except(TelegramSenderBotLead::STATUS_NOT_FOUND)->sum(),
            'leads_link' => (int) ($leads[TelegramSenderBotLead::STATUS_LINK] ?? 0),
            'leads_asked' => (int) ($leads[TelegramSenderBotLead::STATUS_ASKED] ?? 0),
            'leads_contact' => (int) ($leads[TelegramSenderBotLead::STATUS_SENT] ?? 0),
            'leads_not_found' => (int) ($leads[TelegramSenderBotLead::STATUS_NOT_FOUND] ?? 0),
        ];
    }

    /**
     * A line a day, the newest first: posts, people who posted, copies that
     * got there and that did not, drivers.
     *
     * @return list<array{day: string, posts: int, posters: int, copies: int, failed: int, leads: int}>
     */
    public function days(int $days): array
    {
        $from = self::today()->subDays($days - 1);

        $posts = TelegramSenderBotPost::query()
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as posts, COUNT(DISTINCT sender_bot_user_id) as posters')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $sends = TelegramSenderBotSend::query()
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, SUM(CASE WHEN error IS NULL THEN 1 ELSE 0 END) as ok, SUM(CASE WHEN error IS NULL THEN 0 ELSE 1 END) as failed')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $leads = TelegramSenderBotLead::query()
            ->where('created_at', '>=', $from)
            ->where('status', '!=', TelegramSenderBotLead::STATUS_NOT_FOUND)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $rows = [];

        for ($day = self::today(); $day->gte($from); $day->subDay()) {
            $key = $day->toDateString();

            $rows[] = [
                'day' => $key,
                'posts' => (int) ($posts[$key]->posts ?? 0),
                'posters' => (int) ($posts[$key]->posters ?? 0),
                'copies' => (int) ($sends[$key]->ok ?? 0),
                'failed' => (int) ($sends[$key]->failed ?? 0),
                'leads' => (int) ($leads[$key] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * The copies of today by hour, 0..23.
     *
     * @return list<array{hour: int, copies: int, failed: int}>
     */
    public function hours(Carbon $today): array
    {
        $hour = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%H', created_at) AS INTEGER)"
            : 'HOUR(created_at)';

        $rows = TelegramSenderBotSend::query()
            ->where('created_at', '>=', $today)
            ->selectRaw("{$hour} as h, SUM(CASE WHEN error IS NULL THEN 1 ELSE 0 END) as ok, SUM(CASE WHEN error IS NULL THEN 0 ELSE 1 END) as failed")
            ->groupBy('h')
            ->get()
            ->keyBy(fn ($row) => (int) $row->h);

        return array_map(fn (int $h) => [
            'hour' => $h,
            'copies' => (int) ($rows[$h]->ok ?? 0),
            'failed' => (int) ($rows[$h]->failed ?? 0),
        ], range(0, 23));
    }

    /**
     * Who posted the most since $from: posts, copies, drivers.
     *
     * @return list<array<string, mixed>>
     */
    public function top(Carbon $from, int $limit = 10): array
    {
        $posts = TelegramSenderBotPost::query()
            ->where('created_at', '>=', $from)
            ->whereNotNull('sender_bot_user_id')
            ->select('sender_bot_user_id', DB::raw('COUNT(*) as posts'))
            ->groupBy('sender_bot_user_id')
            ->orderByDesc('posts')
            ->limit($limit)
            ->pluck('posts', 'sender_bot_user_id');

        if ($posts->isEmpty()) {
            return [];
        }

        $ids = $posts->keys()->all();
        $copies = $this->copiesByUser($ids, $from);
        $leads = $this->leadsByUser($ids, $from);
        $users = TelegramSenderBotUser::query()->whereIn('id', $ids)->get()->keyBy('id');

        return $posts->map(fn ($count, $id) => [
            'id' => (int) $id,
            'name' => $users[$id]?->name() ?? '#' . $id,
            'username' => $users[$id]?->username,
            'status' => $users[$id]?->status,
            'posts' => (int) $count,
            'copies' => (int) ($copies[$id] ?? 0),
            'leads' => (int) ($leads[$id] ?? 0),
        ])->values()->all();
    }

    /**
     * Each group: whether it gets the posts, today's copies and failures,
     * all of them, the last error. The ones in trouble first.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(Carbon $today): array
    {
        $day = TelegramSenderBotSend::query()
            ->where('created_at', '>=', $today)
            ->select('sender_bot_group_id', DB::raw('SUM(CASE WHEN error IS NULL THEN 1 ELSE 0 END) as ok'), DB::raw('SUM(CASE WHEN error IS NULL THEN 0 ELSE 1 END) as failed'))
            ->groupBy('sender_bot_group_id')
            ->get()
            ->keyBy('sender_bot_group_id');

        return TelegramSenderBotGroup::query()
            ->orderByDesc('is_active')
            ->orderBy('title')
            ->get()
            ->map(function (TelegramSenderBotGroup $g) use ($day) {
                $usable = $g->is_active && $g->chat_id !== null && $g->botIsIn();

                return [
                    'id' => $g->id,
                    'title' => $g->label(),
                    'link' => $g->link(),
                    'is_active' => $g->is_active,
                    'bot_status' => $g->bot_status,
                    'usable' => $usable,
                    /* On, but the bot cannot write there, or its last copy failed. */
                    'trouble' => $g->is_active && (! $usable || $g->last_error !== null),
                    'today' => (int) ($day[$g->id]->ok ?? 0),
                    'today_failed' => (int) ($day[$g->id]->failed ?? 0),
                    'last_sent_at' => $g->last_sent_at?->toIso8601String(),
                    'last_error' => $g->last_error,
                ];
            })
            ->sortByDesc(fn (array $g) => [$g['trouble'], $g['is_active'], $g['today']])
            ->values()
            ->all();
    }

    /**
     * The posts waiting to go: running, paused, late (the posting command is
     * behind), and the copies due in the next hour (each round goes into
     * every group that is on).
     *
     * @return array<string, mixed>
     */
    public function queue(): array
    {
        $groups = TelegramSenderBotGroup::query()->usable()->count();
        $hour = now()->addHour();

        $active = TelegramSenderBotPost::query()
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->get(['id', 'times', 'sent_times', 'interval_minutes', 'next_at', 'group_ids']);

        $rounds = 0;

        foreach ($active as $post) {
            $left = max(0, $post->times - $post->sent_times);

            if ($left === 0 || $post->next_at === null || $post->next_at->gt($hour)) {
                continue;
            }

            /* The first round at next_at (or now, if late), then one every interval till the hour is out. */
            $start = $post->next_at->gt(now()) ? $post->next_at : now();
            $minutes = (int) floor(abs($start->diffInSeconds($hour)) / 60);
            $rounds += min($left, 1 + ($post->interval_minutes > 0 ? intdiv($minutes, $post->interval_minutes) : 0));
        }

        $next = $active->whereNotNull('next_at')->min('next_at');

        return [
            'active' => $active->count(),
            'paused' => TelegramSenderBotPost::query()->where('status', TelegramSenderBotPost::STATUS_PAUSED)->count(),
            'late' => $active->filter(fn ($p) => $p->next_at !== null && $p->next_at->lt(now()->subSeconds(self::LATE_SECONDS)))->count(),
            'next_at' => $next !== null ? Carbon::parse($next)->toIso8601String() : null,
            'groups' => $groups,
            'rounds_next_hour' => $rounds,
            'copies_next_hour' => $rounds * $groups,
        ];
    }

    /**
     * The copies that got there, by the author of the post.
     *
     * @param array<int, int> $userIds
     *
     * @return array<int, int>
     */
    public function copiesByUser(array $userIds, ?Carbon $from = null): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('telegram_sender_bot_sends as s')
            ->join('telegram_sender_bot_posts as p', 'p.id', '=', 's.sender_bot_post_id')
            ->whereIn('p.sender_bot_user_id', $userIds)
            ->whereNull('s.error')
            ->when($from !== null, fn ($q) => $q->where('s.created_at', '>=', $from))
            ->groupBy('p.sender_bot_user_id')
            ->selectRaw('p.sender_bot_user_id as uid, COUNT(*) as cnt')
            ->pluck('cnt', 'uid')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The drivers who reached each author (a post of theirs found).
     *
     * @param array<int, int> $userIds
     *
     * @return array<int, int>
     */
    public function leadsByUser(array $userIds, ?Carbon $from = null): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('telegram_sender_bot_leads')
            ->whereIn('sender_bot_user_id', $userIds)
            ->where('status', '!=', TelegramSenderBotLead::STATUS_NOT_FOUND)
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->groupBy('sender_bot_user_id')
            ->selectRaw('sender_bot_user_id as uid, COUNT(*) as cnt')
            ->pluck('cnt', 'uid')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    public static function today(): Carbon
    {
        return now()->timezone(config('app.timezone'))->startOfDay();
    }
}
