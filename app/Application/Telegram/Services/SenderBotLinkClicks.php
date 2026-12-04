<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramLinkClick;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Who followed the links of the sender bot's posts (the owner, 12-02):
 * every visit of /t/{name}, every press of its button on to Telegram and
 * every time the page went on to Telegram by itself (auto, 12-03),
 * with the post and the group the link was in. "People" are told apart by
 * the browser's own ID (the owner, 12-04): a random ID the page keeps in a
 * cookie on the phone for BROWSER_DAYS, so a phone whose address changed is
 * still the same person. Visits before 12-04 were told apart by a hash of the
 * address and the browser. No address is kept.
 *
 * Not counted: Telegram's own link preview and search robots (kept with
 * is_bot), and the same person opening the same link again within
 * REPEAT_SECONDS (a page reloaded, a double tap).
 */
final class SenderBotLinkClicks
{
    public const PERIODS = ['today', 'yesterday', '7d', '30d', 'month', 'last_month', 'all', 'custom'];

    public const DEVICES = ['android', 'iphone', 'computer', 'other'];

    public const STEPS = [TelegramLinkClick::STEP_OPEN, TelegramLinkClick::STEP_GO, TelegramLinkClick::STEP_AUTO];

    /** The cookie with the browser's own ID. */
    public const BROWSER_COOKIE = 'pxv';

    /** How long the phone keeps it, days (browsers keep a cookie 400 days at most); every visit renews it. */
    public const BROWSER_DAYS = 400;

    /** The same step of the same link by the same person within this: once. */
    private const REPEAT_SECONDS = 30;

    private const BOTS = '~bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|vkshare|skype|curl|wget|python|go-http|okhttp|headless~i';

    public const LIST_SIZE = 50;

    private const TOP = 100;

    /** The links in the select of the links. */
    private const OPTIONS = 200;

    /** A line a day for this many days at most. */
    private const MAX_DAYS = 366;

    private const SUMS = "SUM(CASE WHEN step = 'open' THEN 1 ELSE 0 END) as opens, "
        . "SUM(CASE WHEN step = 'go' THEN 1 ELSE 0 END) as goes, "
        . "SUM(CASE WHEN step = 'auto' THEN 1 ELSE 0 END) as autos, "
        . 'COUNT(DISTINCT visitor) as people, MAX(created_at) as last_at';

    /** The kind of device by the browser's name, the same way as device(). */
    private const DEVICE_SQL = "CASE WHEN LOWER(user_agent) LIKE '%iphone%' OR LOWER(user_agent) LIKE '%ipad%' THEN 'iphone'"
        . " WHEN LOWER(user_agent) LIKE '%android%' THEN 'android'"
        . " WHEN LOWER(user_agent) LIKE '%windows%' OR LOWER(user_agent) LIKE '%mac os%' OR LOWER(user_agent) LIKE '%linux%' THEN 'computer'"
        . " ELSE 'other' END";

    /** The browser's ID from its cookie, or a new one when it has none yet. */
    public static function browserId(Request $request): string
    {
        $id = $request->cookie(self::BROWSER_COOKIE);

        return is_string($id) && preg_match('/^[A-Za-z0-9]{32}$/', $id) === 1 ? $id : Str::random(32);
    }

    public function record(Request $request, string $step, string $name, string $kind, ?string $start, string $browser): void
    {
        try {
            $agent = mb_substr((string) $request->userAgent(), 0, 255);
            $visitor = sha1('browser|' . $browser);
            $postId = self::id($request->query('p'));
            $groupId = self::id($request->query('g'));

            $postId = $postId !== null && TelegramSenderBotPost::query()->whereKey($postId)->exists() ? $postId : null;
            $groupId = $groupId !== null && TelegramSenderBotGroup::query()->whereKey($groupId)->exists() ? $groupId : null;

            $repeat = TelegramLinkClick::query()
                ->where('visitor', $visitor)
                ->where('step', $step)
                ->where('name', $name)
                ->where('kind', $kind)
                ->where('created_at', '>=', now()->subSeconds(self::REPEAT_SECONDS))
                ->exists();

            if ($repeat) {
                return;
            }

            TelegramLinkClick::query()->create([
                'step' => $step,
                'name' => $name,
                'kind' => $kind,
                'start' => $start,
                'post_id' => $postId,
                'group_id' => $groupId,
                'visitor' => $visitor,
                'user_agent' => $agent !== '' ? $agent : null,
                'is_bot' => $agent === '' || preg_match(self::BOTS, $agent) === 1,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            /* A count that failed never keeps a driver from Telegram. */
            Log::warning('Sender bot link click was not counted', ['name' => $name, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The panel's page (the owner, 12-04: more days, more filters): the
     * readings, by post / group / link / day / hour / device, and the visits
     * themselves a page at a time (before = the last id seen). Every filter
     * narrows all of it; the choices of the selects are of all time.
     *
     * @param  array<string, mixed>  $f  period, from, to, kind, name, post, group, device, visitor, step, before
     * @return array<string, mixed>
     */
    public function report(array $f): array
    {
        $period = in_array($f['period'] ?? null, self::PERIODS, true) ? $f['period'] : '7d';
        [$from, $to] = self::range($period, $f['from'] ?? null, $f['to'] ?? null);

        $base = fn (): Builder => $this->filtered($f)
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<', $to));

        $totals = $base()->selectRaw(self::SUMS . ', COUNT(DISTINCT post_id) as post_count, COUNT(DISTINCT group_id) as group_count')->first();

        /* New: never seen before the period, on any link. */
        $new = $from === null
            ? (int) ($totals->people ?? 0)
            : $base()
                ->whereNotIn('visitor', fn ($q) => $q->select('visitor')->from((new TelegramLinkClick())->getTable())->where('is_bot', false)->where('created_at', '<', $from))
                ->distinct()
                ->count('visitor');

        $top = fn (string $column): Collection => $base()
            ->whereNotNull($column)
            ->selectRaw($column . ', ' . self::SUMS)
            ->groupBy($column)
            ->orderByDesc('opens')
            ->limit(self::TOP)
            ->get();

        $links = $base()
            ->selectRaw('name, kind, ' . self::SUMS)
            ->groupBy('name', 'kind')
            ->orderByDesc('opens')
            ->limit(self::TOP)
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'kind' => $row->kind, ...self::numbers($row)]);

        $postRows = $top('post_id');
        $groupRows = $top('group_id');
        $groupIds = $groupRows->pluck('group_id');

        $clicks = $base()
            ->when(in_array($f['step'] ?? null, self::STEPS, true), fn (Builder $q) => $q->where('step', $f['step']))
            ->when(($before = self::id((string) ($f['before'] ?? ''))) !== null, fn (Builder $q) => $q->where('id', '<', $before))
            ->latest('id')
            ->limit(self::LIST_SIZE)
            ->get();

        $postIds = $postRows->pluck('post_id')->merge($clicks->pluck('post_id'))->push(self::id((string) ($f['post'] ?? '')))->filter()->unique();
        $posts = TelegramSenderBotPost::query()->with('user')->whereIn('id', $postIds)->get()->keyBy('id');

        /* The groups select: every group a link was ever followed from. */
        $everGroups = TelegramLinkClick::query()->where('is_bot', false)->whereNotNull('group_id')->distinct()->pluck('group_id');
        $groups = TelegramSenderBotGroup::query()
            ->whereIn('id', $groupIds->merge($clicks->pluck('group_id'))->merge($everGroups)->filter()->unique())
            ->get()
            ->keyBy('id');
        $groupTitle = fn (int $id): string => ($g = $groups[$id] ?? null) ? $g->label() : '#' . $id;

        $lastDay = ($to ?? SenderBotStats::today()->addDay())->copy()->subDay();
        $lastDay = $lastDay->gt(SenderBotStats::today()) ? SenderBotStats::today() : $lastDay;
        $firstDay = $from ?? (($first = $this->filtered($f)->min('created_at')) ? Carbon::parse($first)->startOfDay() : $lastDay->copy());

        return [
            'period' => $period,
            'from' => $from?->toDateString() ?? $firstDay->toDateString(),
            'to' => $lastDay->toDateString(),
            'totals' => [
                ...self::numbers($totals),
                'new' => $new,
                'posts' => (int) ($totals->post_count ?? 0),
                'groups' => (int) ($totals->group_count ?? 0),
            ],
            'days' => $this->days($base, $firstDay, $lastDay),
            'hours' => $this->hours($base),
            'devices' => $this->devices($base),
            'links' => $links,
            'posts' => $postRows->map(fn ($row) => [
                'post' => self::post($posts[$row->post_id] ?? null, (int) $row->post_id),
                ...self::numbers($row),
            ]),
            'groups' => $groupRows->map(fn ($row) => [
                'group' => ['id' => (int) $row->group_id, 'title' => $groupTitle((int) $row->group_id)],
                ...self::numbers($row),
            ]),
            'clicks' => $clicks->map(fn (TelegramLinkClick $c) => [
                'id' => $c->id,
                'at' => $c->created_at?->toIso8601String(),
                'step' => $c->step,
                'name' => $c->name,
                'kind' => $c->kind,
                'post' => $c->post_id ? self::post($posts[$c->post_id] ?? null, $c->post_id) : null,
                'group' => $c->group_id ? ['id' => $c->group_id, 'title' => $groupTitle($c->group_id)] : null,
                'device' => self::device($c->user_agent),
                'visitor' => $c->visitor,
            ]),
            'more' => $clicks->count() === self::LIST_SIZE,
            'list_size' => self::LIST_SIZE,
            'options' => [
                'groups' => $everGroups->map(fn ($id) => ['id' => (int) $id, 'title' => $groupTitle((int) $id)])->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values(),
                'links' => TelegramLinkClick::query()
                    ->where('is_bot', false)
                    ->selectRaw('name, MIN(kind) as kind, COUNT(*) as n')
                    ->groupBy('name')
                    ->orderByDesc('n')
                    ->limit(self::OPTIONS)
                    ->get()
                    ->map(fn ($row) => ['name' => $row->name, 'kind' => $row->kind]),
            ],
            /* What the chips of the filters chosen by a click say. */
            'labels' => [
                'post' => ($id = self::id((string) ($f['post'] ?? ''))) !== null ? self::post($posts[$id] ?? null, $id) : null,
            ],
        ];
    }

    /**
     * The first and the day after the last day of a period (null: no bound).
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    private static function range(string $period, mixed $from, mixed $to): array
    {
        $today = SenderBotStats::today();

        return match ($period) {
            'today' => [$today, null],
            'yesterday' => [$today->copy()->subDay(), $today],
            '7d' => [$today->copy()->subDays(6), null],
            '30d' => [$today->copy()->subDays(29), null],
            'month' => [$today->copy()->startOfMonth(), null],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->startOfMonth()],
            'custom' => self::custom($from, $to),
            default => [null, null],
        };
    }

    /** @return array{0: Carbon|null, 1: Carbon|null} "from" and "to" of the page's own dates, both days counted */
    private static function custom(mixed $from, mixed $to): array
    {
        $day = static fn (mixed $value): ?Carbon => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? Carbon::createFromFormat('!Y-m-d', $value, config('app.timezone'))
            : null;

        $a = $day($from);
        $b = $day($to);

        if ($a !== null && $b !== null && $b->lt($a)) {
            [$a, $b] = [$b, $a];
        }

        return [$a, $b?->copy()->addDay()];
    }

    /** Every filter but the period. */
    private function filtered(array $f): Builder
    {
        $post = self::id((string) ($f['post'] ?? ''));
        $group = self::id((string) ($f['group'] ?? ''));
        $name = is_string($f['name'] ?? null) ? $f['name'] : '';
        $visitor = is_string($f['visitor'] ?? null) && preg_match('/^[0-9a-f]{40}$/', $f['visitor']) === 1 ? $f['visitor'] : null;

        return TelegramLinkClick::query()
            ->where('is_bot', false)
            ->when(in_array($f['kind'] ?? null, SenderBotLinks::KINDS, true), fn (Builder $q) => $q->where('kind', $f['kind']))
            ->when($name !== '', fn (Builder $q) => $q->where('name', $name))
            ->when($post !== null, fn (Builder $q) => $q->where('post_id', $post))
            ->when($group !== null, fn (Builder $q) => $q->where('group_id', $group))
            ->when($visitor !== null, fn (Builder $q) => $q->where('visitor', $visitor))
            ->when(in_array($f['device'] ?? null, self::DEVICES, true), fn (Builder $q) => $q->whereRaw(self::DEVICE_SQL . ' = ?', [$f['device']]));
    }

    /**
     * A line a day of the period, the newest first (MAX_DAYS at most).
     *
     * @param  callable(): Builder  $base
     * @return list<array<string, mixed>>
     */
    private function days(callable $base, Carbon $first, Carbon $last): array
    {
        $first = $first->copy()->startOfDay()->max($last->copy()->subDays(self::MAX_DAYS - 1));

        $rows = $base()
            ->selectRaw('DATE(created_at) as day, ' . self::SUMS)
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $out = [];

        for ($day = $last->copy(); $day->gte($first); $day->subDay()) {
            $out[] = ['day' => $day->toDateString(), ...self::numbers($rows[$day->toDateString()] ?? null)];
        }

        return $out;
    }

    /**
     * The hours of the day 0-23: when people follow the links.
     *
     * @param  callable(): Builder  $base
     * @return list<array<string, mixed>>
     */
    private function hours(callable $base): array
    {
        $rows = $base()
            ->selectRaw('HOUR(created_at) as hour, ' . self::SUMS)
            ->groupBy('hour')
            ->get()
            ->keyBy(fn ($row) => (int) $row->hour);

        return array_map(fn (int $hour) => ['hour' => $hour, ...self::numbers($rows[$hour] ?? null)], range(0, 23));
    }

    /**
     * Phones and computers, in Telegram's own browser or another.
     *
     * @param  callable(): Builder  $base
     * @return list<array<string, mixed>>
     */
    private function devices(callable $base): array
    {
        return $base()
            ->selectRaw(self::DEVICE_SQL . ' as device, CASE WHEN LOWER(user_agent) LIKE \'%telegram%\' THEN 1 ELSE 0 END as in_telegram, ' . self::SUMS)
            ->groupBy('device', 'in_telegram')
            ->orderByDesc('opens')
            ->get()
            ->map(fn ($row) => ['device' => (string) $row->device, 'telegram' => (bool) $row->in_telegram, ...self::numbers($row)])
            ->all();
    }

    /** @return array{opens: int, goes: int, autos: int, gone: int, people: int, last_at: string|null} */
    private static function numbers(mixed $row): array
    {
        $goes = (int) ($row->goes ?? 0);
        $autos = (int) ($row->autos ?? 0);

        return [
            'opens' => (int) ($row->opens ?? 0),
            'goes' => $goes,
            'autos' => $autos,
            'gone' => $goes + $autos,
            'people' => (int) ($row->people ?? 0),
            'last_at' => $row?->last_at ? Carbon::parse($row->last_at)->toIso8601String() : null,
        ];
    }

    /** @return array{id: int, ref: string|null, author: string|null, text: string} */
    private static function post(?TelegramSenderBotPost $post, int $id): array
    {
        return [
            'id' => $id,
            'ref' => $post?->relay_ref,
            'author' => $post === null ? null : ($post->author_name ?: $post->user?->name()),
            'text' => $post === null ? '' : SenderBotDialog::preview($post, 'ru', 70),
        ];
    }

    /** "Android · Telegram", "iPhone", "Windows" - enough to tell the phone from the desk. */
    private static function device(?string $agent): string
    {
        $agent = (string) $agent;
        $os = match (true) {
            stripos($agent, 'iphone') !== false || stripos($agent, 'ipad') !== false => 'iPhone',
            stripos($agent, 'android') !== false => 'Android',
            stripos($agent, 'windows') !== false => 'Windows',
            stripos($agent, 'mac os') !== false => 'Mac',
            stripos($agent, 'linux') !== false => 'Linux',
            default => '—',
        };

        return stripos($agent, 'telegram') !== false ? $os . ' · Telegram' : $os;
    }

    private static function id(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,18}$/', $value) === 1 ? (int) $value : null;
    }
}
