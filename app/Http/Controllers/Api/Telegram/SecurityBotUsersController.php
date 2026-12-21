<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotOnboarding;
use App\Application\Telegram\SecurityBot\SecurityBotPrefs;
use App\Http\Controllers\Controller;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use App\Models\Telegram\TelegramSecurityBotUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who of ours uses the profile bot and who does not: every employee of the
 * base (operation_users) with what the bot knows of them - added to the
 * profile and working, on pause, the terms not accepted, removed, only
 * opened the bot, never. And the people using it who are not in the base.
 */
final class SecurityBotUsersController extends Controller
{
    /** What a person's state counts as in the filters. */
    public const GROUPS = [
        'on' => 'using',
        'paused' => 'using',
        'no_terms' => 'using',
        'waiting' => 'using',
        'denied' => 'using',
        'banned' => 'using',
        'off' => 'off',
        'started' => 'not_using',
        'never' => 'not_using',
        'no_telegram' => 'not_using',
    ];

    public function index(SecurityBotPrefs $prefs): JsonResponse
    {
        $connections = TelegramSecurityBotConnection::query()->with('owner')->orderByDesc('id')->get();
        $people = TelegramSecurityBotUser::query()->get();
        $stats = $this->stats();

        $operators = OperationUser::query()
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'telegram_id', 'telegram_username', 'is_active']);

        $claimed = [];

        $users = $operators->map(function (OperationUser $operator) use ($connections, $people, $stats, $prefs, &$claimed): ?array {
            $username = $operator->telegramUsername() !== null ? strtolower($operator->telegramUsername()) : null;
            $mine = $connections->filter(fn (TelegramSecurityBotConnection $c) => $c->operation_user_id === $operator->id
                || ($operator->telegram_id !== null && (int) $c->user_id === (int) $operator->telegram_id)
                || ($username !== null && strtolower(ltrim((string) $c->username, '@')) === $username));
            /* Added more than once: the one working, else the latest. */
            $connection = $mine->first(fn (TelegramSecurityBotConnection $c) => $c->is_enabled) ?? $mine->first();
            $person = $people->first(fn (TelegramSecurityBotUser $p) => ($operator->telegram_id !== null && (int) $p->user_id === (int) $operator->telegram_id)
                || ($connection !== null && (int) $p->user_id === (int) $connection->user_id)
                || ($username !== null && strtolower((string) $p->username) === $username));

            foreach ($mine as $one) {
                $claimed[$one->id] = true;
            }

            /* Left the work and never used the bot: not shown. */
            if (! $operator->is_active && $connection === null) {
                return null;
            }

            return [
                'id' => $operator->id,
                'name' => $operator->name,
                'role' => $operator->role,
                'username' => $operator->telegramUsername(),
                'telegram_id' => $operator->telegram_id,
                'active' => (bool) $operator->is_active,
                'in_base' => true,
                ...$this->usage($connection, $person, $stats, $prefs, $operator->telegram_id !== null || $username !== null),
            ];
        })->filter()->values();

        /* Using the bot, not in the base: the owner, someone let in by hand. */
        $others = $connections
            ->reject(fn (TelegramSecurityBotConnection $c) => isset($claimed[$c->id]))
            ->unique('user_id')
            ->map(fn (TelegramSecurityBotConnection $c) => [
                'id' => 'c' . $c->id,
                'name' => $c->name ?: 'ID ' . $c->user_id,
                'role' => null,
                'username' => $c->username,
                'telegram_id' => $c->user_id,
                'active' => true,
                'in_base' => false,
                ...$this->usage(
                    $connections->first(fn (TelegramSecurityBotConnection $one) => $one->user_id === $c->user_id && $one->is_enabled) ?? $c,
                    $people->firstWhere('user_id', $c->user_id),
                    $stats,
                    $prefs,
                    true,
                ),
            ])
            ->values();

        $all = $users->concat($others);

        return response()->json([
            'users' => $all,
            'counts' => [
                'all' => $users->count(),
                'using' => $users->where('group', 'using')->count(),
                'not_using' => $users->where('group', 'not_using')->count(),
                'off' => $users->where('group', 'off')->count(),
                'others' => $others->count(),
            ],
        ]);
    }

    /**
     * What the bot knows of one person.
     *
     * @param Collection<string, object> $stats
     *
     * @return array<string, mixed>
     */
    private function usage(?TelegramSecurityBotConnection $connection, ?TelegramSecurityBotUser $person, Collection $stats, SecurityBotPrefs $prefs, bool $reachable): array
    {
        $state = match (true) {
            $connection !== null && $connection->is_enabled => match (true) {
                ! SecurityBotOnboarding::agreed($connection->user_id) => 'no_terms',
                $connection->access === SecurityBotAccess::BANNED => 'banned',
                $connection->access === SecurityBotAccess::DENIED => 'denied',
                ! SecurityBotAccess::granted($connection->access) => 'waiting',
                $prefs->on($connection, 'paused') => 'paused',
                default => 'on',
            },
            $connection !== null => 'off',
            $person !== null => 'started',
            ! $reachable => 'no_telegram',
            default => 'never',
        };

        $numbers = $connection !== null ? $stats->get($connection->connection_id) : null;

        return [
            'state' => $state,
            'group' => self::GROUPS[$state],
            'profile_id' => $connection?->id,
            /* The panel's status, changed right here as on Профили (12-19). */
            'access' => $connection?->access,
            'status' => $connection !== null ? SecurityBotAccess::shownStatus($person?->status, $connection->access) : null,
            'status_manual' => $person?->status !== null,
            'connected_at' => ($connection?->connected_at ?? $connection?->created_at)?->toIso8601String(),
            'disconnected_at' => $connection !== null && ! $connection->is_enabled ? ($connection->disconnected_at ?? $connection->updated_at)?->toIso8601String() : null,
            'started_at' => $person?->created_at?->toIso8601String(),
            'agreed_at' => $person?->agreed_at?->toIso8601String(),
            'messages' => (int) ($numbers->messages ?? 0),
            'week' => (int) ($numbers->week ?? 0),
            'chats' => (int) ($numbers->chats ?? 0),
            'deleted' => (int) ($numbers->deleted ?? 0),
            'last_at' => isset($numbers->last_at) ? Carbon::parse($numbers->last_at)->toIso8601String() : null,
        ];
    }

    /** @return Collection<string, object> per profile: messages, this week's, chats, deleted, the last one's time */
    private function stats(): Collection
    {
        return TelegramSecurityBotUpdate::query()
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
            ->whereNotNull('connection_id')
            ->groupBy('connection_id')
            ->selectRaw(
                'connection_id, COUNT(*) as messages, COUNT(DISTINCT chat_id) as chats, MAX(created_at) as last_at,'
                . ' SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as week,'
                . ' SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) as deleted',
                [now()->subDays(7)],
            )
            ->get()
            ->keyBy('connection_id');
    }
}
