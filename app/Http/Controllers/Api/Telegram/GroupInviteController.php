<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\GroupInviteBase;
use App\Application\Telegram\Services\GroupInviteDayProgress;
use App\Application\Telegram\Services\GroupInviteService;
use App\Application\Telegram\Services\GroupInviteSettings;
use App\Application\Telegram\Services\PeopleActivity;
use App\Console\Commands\Telegram\TelegramGroupInviteCommand;
use App\Enums\Telegram\TelegramAccountProcess as ProcessEnum;
use App\Http\Controllers\Controller;
use App\Jobs\Telegram\StartGroupInviteJob;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramAccountProcess;
use App\Models\Telegram\TelegramGroupInvite;
use App\Models\Telegram\TelegramGroupInviteLog;
use App\Models\Telegram\TelegramInviteGroup;
use App\Models\Telegram\TelegramSetting;
use App\Telegram\TelegramProcessLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Group invites: the overview, the buttons that start and stop a run, the
 * run log and the settings. The groups, the people, the accounts and the
 * analysis have controllers of their own.
 * Access is the `role:driverCheck,superadmin` middleware of the route group.
 */
final class GroupInviteController extends Controller
{
    public function __construct(
        private readonly GroupInviteSettings $settings,
        private readonly GroupInviteBase $base,
        private readonly GroupInviteDayProgress $progress,
    ) {}

    /**
     * The overview. The page asks in stages (`part`), the light ones first
     * and the one it asks again while a run goes on (`now`) the lightest:
     *
     *   now      running or not, what it does, the last lines of the log
     *   light    the settings and how the accounts stand
     *   groups   what each group got, today, the current group's queue,
     *            the last "who left" - scans of the invites table
     *   base     the base in numbers (kept for half a minute)
     *   activity who is worth inviting: green / red / not checked, why the
     *            green are green, how far the accounts' looks went
     *   day      the ideal day and how far the accounts are into it
     *
     * Without `part` everything comes at once, as it used to.
     */
    public function show(Request $request): JsonResponse
    {
        $config = $this->settings->current();

        return response()->json(match ($request->query('part')) {
            'now' => $this->nowPart(),
            'light' => $this->lightPart($config),
            'groups' => $this->groupsPart($config),
            'base' => ['base' => $this->base->cachedCounts($config)],
            'activity' => ['activity' => $this->activityPart($config)],
            'day' => ['progress' => $this->progress->today($config)],
            default => [
                ...$this->nowPart(),
                ...$this->lightPart($config),
                ...$this->groupsPart($config),
                'base' => $this->base->cachedCounts($config),
                'activity' => $this->activityPart($config),
                'progress' => $this->progress->today($config),
            ],
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function nowPart(): array
    {
        $running = TelegramProcessLock::isHeld(TelegramGroupInviteCommand::LOCK_NAME);
        $latest = TelegramGroupInviteLog::query()->where('event', 'started')->latest('id')->value('run_id');

        return [
            'running' => $running,
            'now' => self::now($running),
            'recent' => $latest !== null ? self::lines($latest, 8) : [],
        ];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function lightPart(array $config): array
    {
        $states = TelegramAccountProcess::query()
            ->where('process', ProcessEnum::GroupInvite->value)
            ->get()
            ->keyBy('telegram_account_id');

        $accounts = TelegramAccount::query()->where('is_authorized', true)->pluck('id');
        $taking = $accounts->reject(fn (int $id) => in_array($id, $config['excluded_accounts'], true));

        return [
            'accounts' => [
                'total' => $accounts->count(),
                'taking_part' => $taking->count(),
                'resting' => $taking->filter(fn (int $id) => self::future(((array) ($states->get($id)?->meta ?? []))['rest_until'] ?? null) !== null)->count(),
                'held' => $taking->filter(fn (int $id) => $states->has($id) && ! $states->get($id)->is_available)->count(),
            ],
            'settings' => $config,
            'times' => GroupInviteSettings::times($config),
        ];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function groupsPart(array $config): array
    {
        $today = now()->startOfDay();

        /* Archived groups are left out of the overview; their rows stay counted on the groups page. */
        $byStatus = TelegramGroupInvite::query()
            ->selectRaw('invite_group_id, status, COUNT(*) as total')
            ->groupBy('invite_group_id', 'status')
            ->get()
            ->groupBy('invite_group_id');

        $groups = TelegramInviteGroup::query()
            ->orderBy('id')
            ->get()
            ->map(fn (TelegramInviteGroup $group) => [
                'id' => $group->id,
                'title' => $group->title ?: $group->link,
                'link' => $group->link,
                'is_active' => $group->is_active,
                'last_error' => $group->last_error,
                ...GroupInviteGroupController::counts($byStatus->get($group->id, collect())->pluck('total', 'status')->all()),
            ]);

        /* The button's run, or the lists an invite run reads before and after itself. */
        $lastLeft = TelegramGroupInviteLog::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('event', 'finished')->where('context->left_check', true))
                ->orWhere(fn ($q) => $q->where('event', TelegramGroupInviteLog::EVENT_CHECK)->whereNotNull('context->auto')))
            ->latest('id')
            ->first();

        $current = TelegramInviteGroup::current();

        return [
            'added' => [
                'total' => (int) $groups->sum('added'),
                'still' => (int) $groups->sum('invited'),
                'left' => (int) $groups->sum('left'),
                'not_added' => (int) $groups->sum('not_added'),
                'failed' => (int) $groups->sum('failed'),
                'already' => (int) $groups->sum('already'),
                'sent' => (int) $groups->sum('sent'),
            ],
            'today' => [
                'added' => TelegramGroupInvite::query()
                    ->whereIn('status', TelegramGroupInvite::ADDED)
                    ->where('attempted_at', '>=', $today)
                    ->count(),
                'calls' => array_sum(TelegramGroupInviteLog::callsToday()),
                'lookups' => TelegramGroupInvite::query()
                    ->where('via', TelegramGroupInvite::VIA_USERNAME)
                    ->whereIn('status', TelegramGroupInvite::SETTLED)
                    ->where('attempted_at', '>=', $today)
                    ->count(),
                'stops' => TelegramGroupInviteLog::query()
                    ->whereIn('event', TelegramGroupInviteLog::STOP_EVENTS)
                    ->where('created_at', '>=', $today)
                    ->count(),
            ],
            'groups' => $groups->values(),
            /* The one group people are added into now, and who is still left to try for it. */
            'current' => $current ? [
                ...($groups->firstWhere('id', $current->id) ?? []),
                /* Two scans of the whole base: kept for half a minute. */
                'queue' => $this->base->cachedQueue($current, $config),
            ] : null,
            'last_left_check' => $lastLeft ? [
                'at' => $lastLeft->created_at,
                'left' => (int) ($lastLeft->context['left'] ?? 0),
                'stayed' => (int) ($lastLeft->context['stayed'] ?? 0),
                'stopped' => (bool) ($lastLeft->context['stopped'] ?? false),
            ] : null,
        ];
    }

    /**
     * Who is worth inviting (PeopleActivity), as the owner asks it: how many
     * are green - the only ones invited while "only active" is on - how many
     * red (left our groups), how many nobody looked at yet; what is known of
     * the green; how many
     * of the accounts taking part looked at their people lately, and what
     * the looks of the last day found.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function activityPart(array $config): array
    {
        $counts = $this->base->cachedCounts($config);
        $checked = $counts['green'] + $counts['red'];

        /* Over the green only (indexed): a few thousand rows, not the whole base. Kept like the counts. */
        /* seen: Telegram told when they were online - any status, "long ago" too. */
        $why = Cache::remember('group_invite.activity_why:known:' . $config['posted_days'], 30, function () use ($config) {
            $row = $this->base->people()
                ->where('invite_ok', true)
                ->selectRaw('SUM(last_posted_at >= ?) as posted, SUM(seen_status IS NOT NULL OR last_seen_at IS NOT NULL) as seen, SUM(our_group_at >= ?) as ours', [
                    now()->subDays((int) $config['posted_days'])->toDateTimeString(),
                    now()->subDays(PeopleActivity::OUR_GROUP_DAYS)->toDateTimeString(),
                ])
                ->first();

            return [
                'posted' => (int) ($row->posted ?? 0),
                'seen' => (int) ($row->seen ?? 0),
                'ours' => (int) ($row->ours ?? 0),
            ];
        });

        $taking = $this->takingPart($config);
        $looks = collect(PeopleActivity::lastLooks())->only($taking->all());
        $fresh = now()->subHours((int) $config['activity_hours']);

        /* What the accounts' looks found in the last day, added up. */
        $found = ['contacts' => 0, 'groups' => 0, 'authors' => 0, 'green' => 0, 'new' => 0, 'looks' => 0];

        TelegramGroupInviteLog::query()
            ->where('event', TelegramGroupInviteLog::EVENT_CHECK)
            ->where('context->mode', 'activity')
            ->where('created_at', '>=', now()->subDay())
            ->pluck('context')
            ->each(function ($context) use (&$found) {
                foreach (['contacts', 'groups', 'authors', 'green', 'new'] as $key) {
                    $found[$key] += (int) (((array) $context)[$key] ?? 0);
                }

                $found['looks']++;
            });

        $lastRun = TelegramGroupInviteLog::query()
            ->where('event', 'finished')
            ->where('context->activity_check', true)
            ->latest('id')
            ->first();

        /* The green by when they were online (the owner, 2026-12-02): the panel's choice of whom to invite. */
        $who = Cache::remember('group_invite.activity_who', 60, fn () => PeopleActivity::whoCounts($this->base->people()->toBase()));

        return [
            'only_active' => (bool) ($config['only_active'] ?? false),
            'invite_who' => $config['invite_who'],
            'who' => $who,
            'total' => $counts['total'],
            'green' => $counts['green'],
            'red' => $counts['red'],
            'unchecked' => $counts['unchecked'],
            'checked' => $checked,
            'checked_today' => $this->base->people()->where('activity_checked_at', '>=', now()->startOfDay())->count(),
            'why' => $why,
            'accounts' => [
                'taking_part' => $taking->count(),
                'looked' => $looks->filter(fn ($at) => $at->gte($fresh))->count(),
                'never' => $taking->count() - $looks->count(),
                'last_at' => $looks->max()?->toIso8601String(),
            ],
            'day' => $found,
            'last_run' => $lastRun ? [
                'at' => $lastRun->created_at,
                'stopped' => (bool) ($lastRun->context['stopped'] ?? false),
            ] : null,
            'welcome_groups' => TelegramInviteGroup::query()->where('members_welcome', true)->pluck('title')->filter()->values(),
        ];
    }

    /**
     * The authorized accounts the invite may use: not switched off on the panel.
     *
     * @param array<string, mixed> $config
     *
     * @return Collection<int, int>
     */
    private function takingPart(array $config): Collection
    {
        return TelegramAccount::query()
            ->where('is_authorized', true)
            ->pluck('id')
            ->reject(fn (int $id) => in_array($id, $config['excluded_accounts'], true))
            ->values();
    }

    public function settings(): JsonResponse
    {
        $current = $this->settings->current();

        return response()->json([
            'settings' => $current,
            'times' => GroupInviteSettings::times($current),
            'saved' => $this->settings->isSaved(),
            'limits' => GroupInviteSettings::LIMITS,
            'audiences' => GroupInviteSettings::AUDIENCES,
            'who' => PeopleActivity::WHO,
            'defaults' => $this->settings->defaults(),
        ]);
    }

    /**
     * The settings page leaves the accounts out: who takes part is set on
     * the accounts page, and stays as it is when absent here.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        [$runsMin, $runsMax] = GroupInviteSettings::LIMITS['runs_per_day'];
        [$batchMin, $batchMax] = GroupInviteSettings::LIMITS['batch_size'];
        [$timesMin, $timesMax] = GroupInviteSettings::LIMITS['batches_per_day'];
        [$delayMin, $delayMax] = GroupInviteSettings::LIMITS['delay_min'];
        [$usernamesMin, $usernamesMax] = GroupInviteSettings::LIMITS['usernames_per_day'];

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'schedule_at' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'runs_per_day' => ['nullable', 'integer', "min:{$runsMin}", "max:{$runsMax}"],
            'batch_size' => ['required', 'integer', "min:{$batchMin}", "max:{$batchMax}"],
            'batches_per_day' => ['required', 'integer', "min:{$timesMin}", "max:{$timesMax}"],
            'delay_min' => ['required', 'integer', "min:{$delayMin}", "max:{$delayMax}"],
            'delay_max' => ['required', 'integer', "min:{$delayMin}", "max:{$delayMax}", 'gte:delay_min'],
            'use_usernames' => ['required', 'boolean'],
            'warm_up' => ['nullable', 'boolean'],
            'usernames_per_day' => ['required', 'integer', "min:{$usernamesMin}", "max:{$usernamesMax}"],
            'audience' => ['nullable', 'in:' . implode(',', GroupInviteSettings::AUDIENCES)],
            'only_active' => ['nullable', 'boolean'],
            'invite_who' => ['nullable', 'in:' . implode(',', PeopleActivity::WHO)],
            'posted_days' => self::bounded('posted_days'),
            'seen_days' => self::bounded('seen_days'),
            'activity_hours' => self::bounded('activity_hours'),
            'activity_groups' => self::bounded('activity_groups'),
            'excluded_accounts' => ['nullable', 'array'],
            'excluded_accounts.*' => ['integer', 'exists:telegram_accounts,id'],
        ]);

        $current = $this->settings->current();

        $saved = $this->settings->save([
            ...$current,
            ...array_filter($data, fn ($value) => $value !== null),
            'excluded_accounts' => $request->has('excluded_accounts')
                ? ($data['excluded_accounts'] ?? [])
                : $current['excluded_accounts'],
        ]);

        return response()->json([
            'settings' => $saved,
            'times' => GroupInviteSettings::times($saved),
            'saved' => true,
            'message' => __('driver_check.invites.messages.settings_saved'),
        ]);
    }

    /**
     * @return list<string>
     */
    private static function bounded(string $key): array
    {
        [$min, $max] = GroupInviteSettings::LIMITS[$key];

        return ['nullable', 'integer', "min:{$min}", "max:{$max}"];
    }

    /**
     * Run now; `who` chooses whom this run alone invites (PeopleActivity::WHO_*),
     * the panel's choice when left out.
     */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'who' => ['nullable', 'in:' . implode(',', PeopleActivity::WHO)],
        ]);

        return $this->start(new StartGroupInviteJob(who: $data['who'] ?? null), 'run_queued');
    }

    /**
     * Look the people already sent up in their groups, nobody invited.
     */
    public function check(): JsonResponse
    {
        return $this->start(new StartGroupInviteJob(check: true), 'check_queued');
    }

    /**
     * "Who left": one account reads each group's members list, whoever it
     * does not settle is looked up one by one, nobody invited. Every invite
     * run reads the lists by itself; the button adds the look-up one by one.
     */
    public function checkLeft(): JsonResponse
    {
        return $this->start(new StartGroupInviteJob(left: true), 'left_queued');
    }

    /**
     * Every account looks at its people now: the statuses of its contacts,
     * who wrote in its groups lately; our groups' members lists are read
     * too. Who is green and who is red after it - nobody invited.
     */
    public function checkActivity(): JsonResponse
    {
        return $this->start(new StartGroupInviteJob(activity: true), 'activity_queued');
    }

    /**
     * Ask the run to stop: it finishes the step in hand, gives back the
     * people it has taken and ends. The run may be another OS user's
     * process, so it is asked, not killed.
     */
    public function stop(): JsonResponse
    {
        if (! TelegramProcessLock::isHeld(TelegramGroupInviteCommand::LOCK_NAME)) {
            return response()->json([
                'message' => __('driver_check.invites.messages.not_running'),
            ], 409);
        }

        $now = (array) TelegramSetting::get(GroupInviteService::NOW_KEY, []);
        $runId = is_string($now['run_id'] ?? null) && ($now['finished_at'] ?? null) === null ? $now['run_id'] : null;

        GroupInviteService::requestStop($runId);

        TelegramGroupInviteLog::query()->create([
            'run_id' => $runId ?? '',
            'event' => TelegramGroupInviteLog::EVENT_STOP,
            'message' => 'Stop asked from the panel',
            'context' => ['user_id' => auth()->id()],
        ]);

        return response()->json([
            'message' => __('driver_check.invites.messages.stop_queued'),
        ]);
    }

    /**
     * One run's log, newest line first, with the last runs to pick from.
     * Without a run id: the latest run.
     */
    public function logs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'run_id' => ['nullable', 'string', 'max:36'],
            'limit' => ['nullable', 'integer', 'min:20', 'max:1000'],
            /* Only the lines after this one: a page that follows a live run asks for the new ones alone. */
            'after' => ['nullable', 'integer', 'min:0'],
        ]);

        $starts = TelegramGroupInviteLog::query()
            ->where('event', 'started')
            ->latest('id')
            ->limit(30)
            ->get(['id', 'run_id', 'context', 'created_at']);

        $finished = TelegramGroupInviteLog::query()
            ->where('event', 'finished')
            ->whereIn('run_id', $starts->pluck('run_id'))
            ->get(['run_id', 'context', 'created_at'])
            ->keyBy('run_id');

        $runs = $starts->map(fn (TelegramGroupInviteLog $start) => [
            'run_id' => $start->run_id,
            'started_at' => $start->created_at,
            'finished_at' => $finished->get($start->run_id)?->created_at,
            'check_only' => (bool) ($start->context['check_only'] ?? false),
            'left_check' => (bool) ($start->context['left_check'] ?? false),
            'activity_check' => (bool) ($start->context['activity_check'] ?? false),
            'trigger' => $start->context['trigger'] ?? 'manual',
            'stopped' => (bool) ($finished->get($start->run_id)?->context['stopped'] ?? false),
            'totals' => $finished->get($start->run_id)?->context,
        ])->values();

        $runId = $data['run_id'] ?? $starts->first()?->run_id;

        return response()->json([
            'run_id' => $runId,
            'runs' => $runs,
            'lines' => $runId === null ? [] : self::lines($runId, (int) ($data['limit'] ?? 400), (int) ($data['after'] ?? 0)),
        ]);
    }

    private function start(StartGroupInviteJob $job, string $message): JsonResponse
    {
        if (TelegramProcessLock::isHeld(TelegramGroupInviteCommand::LOCK_NAME)) {
            return response()->json([
                'message' => __('driver_check.invites.messages.already_running'),
            ], 409);
        }

        dispatch($job->onQueue('telegram'));

        return response()->json([
            'message' => __("driver_check.invites.messages.{$message}"),
        ]);
    }

    /**
     * A run's lines, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private static function lines(string $runId, int $limit, int $after = 0): array
    {
        return TelegramGroupInviteLog::query()
            ->where('run_id', $runId)
            ->when($after > 0, fn ($query) => $query->where('id', '>', $after))
            ->with(['account:id,phone', 'group:id,title,link'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (TelegramGroupInviteLog $line) => [
                'id' => $line->id,
                'event' => $line->event,
                'message' => $line->message,
                'context' => $line->context,
                'created_at' => $line->created_at,
                'account' => $line->account?->phone,
                'group' => $line->group ? ($line->group->title ?: $line->group->link) : null,
            ])
            ->values()
            ->all();
    }

    /**
     * What the run is doing now, as it last wrote it; or how the last one
     * ended. silent_for: seconds since it last said anything - a live run
     * says something at least every few seconds, so minutes of silence is a
     * run that hangs.
     *
     * @return array<string, mixed>|null
     */
    private static function now(bool $running): ?array
    {
        $now = TelegramSetting::get(GroupInviteService::NOW_KEY);

        if (! is_array($now) || ! isset($now['run_id'])) {
            return null;
        }

        $heartbeat = is_string($now['heartbeat_at'] ?? null) ? strtotime($now['heartbeat_at']) : false;
        $asked = TelegramSetting::get(GroupInviteService::STOP_KEY);

        return [
            ...$now,
            'running' => $running && ($now['finished_at'] ?? null) === null,
            'silent_for' => $heartbeat !== false ? max(0, now()->timestamp - $heartbeat) : null,
            'stop_asked' => $running && $asked !== null && ($asked === '*' || $asked === $now['run_id']),
        ];
    }

    /**
     * An ISO time still ahead, or null.
     */
    public static function future(mixed $at): ?string
    {
        if (! is_string($at) || $at === '') {
            return null;
        }

        $time = strtotime($at);

        return $time !== false && $time > now()->timestamp ? $at : null;
    }
}
