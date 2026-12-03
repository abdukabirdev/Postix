<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Models\Telegram\TelegramLinkClick;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Who followed the links of the sender bot's posts (the owner, 12-02):
 * every visit of /t/{name}, every press of its button on to Telegram and
 * every time the page went on to Telegram by itself (auto, 12-03),
 * with the post and the group the link was in. "People" are told apart by
 * a hash of the address and the browser - no address is kept.
 *
 * Not counted: Telegram's own link preview and search robots (kept with
 * is_bot), and the same person opening the same link again within
 * REPEAT_SECONDS (a page reloaded, a double tap).
 */
final class SenderBotLinkClicks
{
    public const PERIODS = ['today', '7d', '30d', 'all'];

    /** The same step of the same link by the same person within this: once. */
    private const REPEAT_SECONDS = 30;

    private const BOTS = '~bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|vkshare|skype|curl|wget|python|go-http|okhttp|headless~i';

    public const LIST_SIZE = 100;

    private const TOP = 50;

    public function record(Request $request, string $step, string $name, string $kind, ?string $start): void
    {
        try {
            $agent = mb_substr((string) $request->userAgent(), 0, 255);
            $visitor = sha1((string) $request->ip() . '|' . $agent);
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
     * The panel's page: the readings, a line a day, by link / post / group,
     * the latest visits.
     *
     * @return array<string, mixed>
     */
    public function report(string $period): array
    {
        $period = in_array($period, self::PERIODS, true) ? $period : '7d';
        $from = match ($period) {
            'today' => SenderBotStats::today(),
            '7d' => SenderBotStats::today()->subDays(6),
            '30d' => SenderBotStats::today()->subDays(29),
            default => null,
        };

        $base = fn (): Builder => TelegramLinkClick::query()
            ->where('is_bot', false)
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from));

        $sums = 'SUM(CASE WHEN step = \'open\' THEN 1 ELSE 0 END) as opens, '
            . 'SUM(CASE WHEN step = \'go\' THEN 1 ELSE 0 END) as goes, '
            . 'SUM(CASE WHEN step = \'auto\' THEN 1 ELSE 0 END) as autos, '
            . 'COUNT(DISTINCT visitor) as people, MAX(created_at) as last_at';

        $totals = $base()->selectRaw($sums . ', COUNT(DISTINCT post_id) as posts')->first();

        $links = $base()
            ->selectRaw('name, kind, ' . $sums)
            ->groupBy('name', 'kind')
            ->orderByDesc('opens')
            ->limit(self::TOP)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->name,
                'kind' => $row->kind,
                ...self::numbers($row),
            ]);

        $postRows = $base()
            ->whereNotNull('post_id')
            ->selectRaw('post_id, ' . $sums)
            ->groupBy('post_id')
            ->orderByDesc('opens')
            ->limit(self::TOP)
            ->get();

        $posts = TelegramSenderBotPost::query()->with('user')->whereIn('id', $postRows->pluck('post_id'))->get()->keyBy('id');

        $groupRows = $base()
            ->whereNotNull('group_id')
            ->selectRaw('group_id, ' . $sums)
            ->groupBy('group_id')
            ->orderByDesc('opens')
            ->limit(self::TOP)
            ->get();

        $groups = TelegramSenderBotGroup::query()->whereIn('id', $groupRows->pluck('group_id'))->get()->keyBy('id');

        $clicks = $base()->latest('id')->limit(self::LIST_SIZE)->get();
        $clickPosts = TelegramSenderBotPost::query()->whereIn('id', $clicks->pluck('post_id')->filter()->unique())->get()->keyBy('id');
        $clickGroups = TelegramSenderBotGroup::query()->whereIn('id', $clicks->pluck('group_id')->filter()->unique())->get()->keyBy('id');

        return [
            'period' => $period,
            'totals' => [...self::numbers($totals), 'posts' => (int) ($totals->posts ?? 0)],
            'days' => $this->days($period === 'all' || $period === '30d' ? 30 : ($period === 'today' ? 1 : 7)),
            'links' => $links,
            'posts' => $postRows->map(fn ($row) => [
                'post' => self::post($posts[$row->post_id] ?? null, (int) $row->post_id),
                ...self::numbers($row),
            ]),
            'groups' => $groupRows->map(fn ($row) => [
                'group' => ($g = $groups[$row->group_id] ?? null) ? ['id' => $g->id, 'title' => $g->label()] : ['id' => (int) $row->group_id, 'title' => '#' . $row->group_id],
                ...self::numbers($row),
            ]),
            'clicks' => $clicks->map(fn (TelegramLinkClick $c) => [
                'id' => $c->id,
                'at' => $c->created_at?->toIso8601String(),
                'step' => $c->step,
                'name' => $c->name,
                'kind' => $c->kind,
                'post' => $c->post_id ? self::post($clickPosts[$c->post_id] ?? null, $c->post_id) : null,
                'group' => $c->group_id ? (($g = $clickGroups[$c->group_id] ?? null) ? $g->label() : '#' . $c->group_id) : null,
                'device' => self::device($c->user_agent),
            ]),
            'list_size' => self::LIST_SIZE,
        ];
    }

    /**
     * A line a day, the newest first.
     *
     * @return list<array{day: string, opens: int, goes: int, autos: int, people: int}>
     */
    private function days(int $days): array
    {
        $from = SenderBotStats::today()->subDays($days - 1);

        $rows = TelegramLinkClick::query()
            ->where('is_bot', false)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, SUM(CASE WHEN step = \'open\' THEN 1 ELSE 0 END) as opens, SUM(CASE WHEN step = \'go\' THEN 1 ELSE 0 END) as goes, SUM(CASE WHEN step = \'auto\' THEN 1 ELSE 0 END) as autos, COUNT(DISTINCT visitor) as people')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $out = [];

        for ($i = 0; $i < $days; $i++) {
            $day = SenderBotStats::today()->subDays($i)->toDateString();
            $row = $rows[$day] ?? null;
            $out[] = ['day' => $day, 'opens' => (int) ($row->opens ?? 0), 'goes' => (int) ($row->goes ?? 0), 'autos' => (int) ($row->autos ?? 0), 'people' => (int) ($row->people ?? 0)];
        }

        return $out;
    }

    /** @return array{opens: int, goes: int, autos: int, people: int, last_at: string|null} */
    private static function numbers(mixed $row): array
    {
        return [
            'opens' => (int) ($row->opens ?? 0),
            'goes' => (int) ($row->goes ?? 0),
            'autos' => (int) ($row->autos ?? 0),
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
