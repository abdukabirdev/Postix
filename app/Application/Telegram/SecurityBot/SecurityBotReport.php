<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Services\JoinBotSettings;
use App\Application\Telegram\Services\SenderBotReport;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotBurst;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The profile bot on prod, for the developer (/api/telegram/report/security-bot):
 * connected or not, the webhook as Telegram has it, the profiles, what came
 * in, what became of each deletion's notice, the log lines.
 *
 * No message text (only its length) and no token: the people's chats stay
 * in the panel.
 */
final class SecurityBotReport
{
    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotService $bot,
        private readonly SecurityBotPrefs $prefs,
    ) {}

    public function build(int $lines, bool $ping = false): array
    {
        $current = $this->settings->current();

        try {
            $webhook = $this->bot->webhookInfo();
            $webhookError = null;
        } catch (BotApiError $e) {
            $webhook = null;
            $webhookError = $e->reason();
        } catch (Throwable $e) {
            $webhook = null;
            $webhookError = $e->getMessage();
        }

        return [
            'now' => now()->toIso8601String(),
            'bot' => [
                'connected' => $current['token'] !== null,
                'enabled' => $current['enabled'],
                'token' => JoinBotSettings::mask($current['token']),
                /* Asked again by the webhook look above. */
                ...($this->settings->current()['bot'] ?? []),
            ],
            'options' => $this->settings->options(),
            'state' => $this->settings->state(),
            'webhook' => $webhook === null ? null : [...$webhook, 'expected' => SecurityBotService::webhookUrl()],
            'webhook_error' => $webhookError,
            /* ?ping=1: a test update to the webhook's address from outside (SecurityBotService::ping). */
            'ping' => $ping ? $this->bot->ping() : null,
            'last_ping' => $this->settings->lastPing(),
            'updates' => $this->updates(),
            'profiles' => $this->profiles(),
            'deletions' => $this->deletions(),
            'bursts' => $this->bursts(),
            'media' => SecurityBotMedia::stats(),
            'recent' => $this->recent(),
            'log' => [
                'laravel' => SenderBotReport::grep(storage_path('logs/laravel.log'), '/security[ _-]?bot/i', $lines),
                'schedule' => SenderBotReport::grep(storage_path('logs/schedule.log'), '/security-bot/i', $lines),
            ],
        ];
    }

    private function updates(): array
    {
        $byType = static fn ($query) => $query->select('type', DB::raw('COUNT(*) as cnt'))->groupBy('type')->pluck('cnt', 'type')->map(fn ($n) => (int) $n);

        return [
            'total' => TelegramSecurityBotUpdate::query()->count(),
            'last_at' => TelegramSecurityBotUpdate::query()->max('created_at'),
            'today' => $byType(TelegramSecurityBotUpdate::query()->where('created_at', '>=', today())),
            'all' => $byType(TelegramSecurityBotUpdate::query()),
            'notices' => TelegramSecurityBotUpdate::query()
                ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
                ->select(DB::raw("COALESCE(notice, 'waiting') as state"), DB::raw('COUNT(*) as cnt'))
                ->groupBy('state')
                ->pluck('cnt', 'state')
                ->map(fn ($n) => (int) $n),
            /* Who deleted, as far as it can be told: owner = the owner's own messages. */
            'deleted_by' => TelegramSecurityBotUpdate::query()
                ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
                ->select(DB::raw("COALESCE(deleted_by, 'unknown') as who"), DB::raw('COUNT(*) as cnt'))
                ->groupBy('who')
                ->pluck('cnt', 'who')
                ->map(fn ($n) => (int) $n),
            'warned' => TelegramSecurityBotUpdate::query()
                ->whereNotNull('warned')
                ->select('warned', DB::raw('COUNT(*) as cnt'))
                ->groupBy('warned')
                ->pluck('cnt', 'warned')
                ->map(fn ($n) => (int) $n),
        ];
    }

    private function profiles(): array
    {
        return TelegramSecurityBotConnection::query()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (TelegramSecurityBotConnection $row): array => [
                'id' => $row->id,
                'user_id' => $row->user_id,
                'access' => $row->access,
                'access_at' => $row->access_at?->toIso8601String(),
                'agreed_at' => $row->owner?->agreed_at?->toIso8601String(),
                'agreed_version' => $row->owner?->agreed_version,
                'request_notified_at' => $row->request_notified_at?->toIso8601String(),
                'request_error' => $row->request_error,
                'prefs' => $this->prefs->all($row),
                'muted' => count($this->prefs->muted($row)),
                'locale' => $row->locale(),
                'disconnected_at' => $row->disconnected_at?->toIso8601String(),
                'name' => $row->name,
                'username' => $row->username,
                'enabled' => $row->is_enabled,
                'language' => $row->language,
                'rights' => array_keys(array_filter((array) $row->rights)),
                'connected_at' => $row->connected_at?->toIso8601String(),
                'last_update_at' => $row->last_update_at?->toIso8601String(),
                'welcomed_at' => $row->welcomed_at?->toIso8601String(),
                'welcome_error' => $row->welcome_error,
                'messages' => TelegramSecurityBotUpdate::query()
                    ->where('connection_id', $row->connection_id)
                    ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
                    ->count(),
            ])
            ->all();
    }

    private function deletions(): array
    {
        return TelegramSecurityBotUpdate::query()
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(static function (TelegramSecurityBotUpdate $row): array {
                $ids = SecurityBotService::deletedIds((array) ($row->payload[TelegramSecurityBotUpdate::BUSINESS_DELETED] ?? []));
                $known = TelegramSecurityBotUpdate::query()
                    ->where('connection_id', $row->connection_id)
                    ->where('chat_id', $row->chat_id)
                    ->whereIn('message_id', $ids)
                    ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
                    ->distinct()
                    ->count('message_id');

                return [
                    'id' => $row->id,
                    'created_at' => $row->created_at?->toIso8601String(),
                    'connection_id' => $row->connection_id,
                    'messages' => count($ids),
                    'known' => $known,
                    'notice' => $row->notice,
                    'notified_at' => $row->notified_at?->toIso8601String(),
                    'notify_error' => $row->notify_error,
                    'notify_tries' => $row->notify_tries,
                    'deleted_by' => $row->deleted_by,
                    'burst_id' => $row->burst_id,
                ];
            })
            ->all();
    }

    private function bursts(): array
    {
        return TelegramSecurityBotBurst::query()
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(static fn (TelegramSecurityBotBurst $row): array => [
                'id' => $row->id,
                'connection_id' => $row->connection_id,
                'started_at' => $row->started_at?->toIso8601String(),
                'last_at' => $row->last_at?->toIso8601String(),
                'messages' => $row->messages,
                'sent_at' => $row->sent_at?->toIso8601String(),
                'error' => $row->error,
            ])
            ->all();
    }

    private function recent(): array
    {
        return TelegramSecurityBotUpdate::query()
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'update_id', 'type', 'connection_id', 'outgoing', 'kind', 'text', 'created_at', 'deleted_at', 'deleted_by', 'notice', 'warned', 'media_path', 'media_error'])
            ->map(static fn (TelegramSecurityBotUpdate $row): array => [
                'id' => $row->id,
                'update_id' => $row->update_id,
                'type' => $row->type,
                'connection_id' => $row->connection_id,
                'outgoing' => $row->outgoing,
                'kind' => $row->kind,
                'text_length' => $row->text !== null ? mb_strlen($row->text) : 0,
                'created_at' => $row->created_at?->toIso8601String(),
                'deleted_at' => $row->deleted_at?->toIso8601String(),
                'notice' => $row->notice,
                'deleted_by' => $row->deleted_by,
                'warned' => $row->warned,
                'media' => $row->media_path !== null ? 'saved' : $row->media_error,
            ])
            ->all();
    }
}
