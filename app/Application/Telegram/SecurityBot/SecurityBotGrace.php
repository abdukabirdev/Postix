<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The week after a paid month (the owner, 12-21: "если срок закончится,
 * он ещё 7 дней будет собирать данные, но не будет оповещать, и оповестит
 * только после оплаты, сразу компактно, если собралось много").
 *
 * The profile's chats are still kept for DAYS days after the end, its
 * deletions marked held and told nothing. Paid again (or time given): a
 * few are told one by one, many come as one summary with a file.
 */
final class SecurityBotGrace
{
    public const DAYS = 7;

    /** Held deletions told one by one up to this many; more - one summary and a file. */
    private const ONE_BY_ONE = 3;

    public function __construct(
        private readonly SecurityBotOut $out,
        private readonly SecurityBotExport $export,
        private readonly SecurityBotNotifier $notifier,
    ) {}

    /** The paid month ended less than DAYS days ago: the chats are kept, quietly. */
    public static function keeps(TelegramSecurityBotConnection $connection): bool
    {
        return $connection->access === SecurityBotAccess::EXPIRED
            && TelegramBotSubscription::query()
                ->where('bot', BotPaymentSettings::SECURITY)
                ->where('telegram_user_id', $connection->user_id)
                ->where('paid_until', '>', now()->subDays(self::DAYS))
                ->exists();
    }

    /**
     * Paid again: what was held told now - a few one by one, many in one
     * summary with the file of the deleted messages.
     *
     * @return int deletions told
     */
    public function release(int $userId): int
    {
        $profiles = TelegramSecurityBotConnection::query()->where('user_id', $userId)->get()->keyBy('connection_id');

        if ($profiles->isEmpty()) {
            return 0;
        }

        $held = TelegramSecurityBotUpdate::query()
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
            ->whereIn('connection_id', $profiles->keys())
            ->where('notice', TelegramSecurityBotUpdate::NOTICE_HELD)
            ->orderBy('id')
            ->get();

        if ($held->isEmpty()) {
            return 0;
        }

        if ($held->count() <= self::ONE_BY_ONE) {
            foreach ($held as $row) {
                $row->forceFill(['notice' => null, 'notify_tries' => 0, 'notify_error' => null])->save();
                $this->notifier->deletion($row->fresh() ?? $row);
            }

            return $held->count();
        }

        TelegramSecurityBotUpdate::query()->whereKey($held->modelKeys())->update(['notice' => TelegramSecurityBotUpdate::NOTICE_LATER, 'notified_at' => now()]);

        foreach ($held->groupBy('connection_id') as $connectionId => $rows) {
            $profile = $profiles->get($connectionId);

            if ($profile !== null) {
                $this->summary($profile, $rows);
            }
        }

        Log::info('Security bot: the held week told', ['user_id' => $userId, 'deletions' => $held->count()]);

        return $held->count();
    }

    /** One profile's held deletions: how many, from when, and the file. @param Collection<int, TelegramSecurityBotUpdate> $rows */
    private function summary(TelegramSecurityBotConnection $profile, Collection $rows): void
    {
        $locale = $profile->locale();
        /** @var Carbon $from */
        $from = $rows->first()->created_at;
        $own = app(SecurityBotPrefs::class)->on($profile, 'own');

        $messages = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $profile->connection_id)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', $from->copy()->subSecond())
            ->when(! $own, fn ($query) => $query->where(fn ($q) => $q->where('outgoing', false)->orWhereNull('outgoing')))
            ->orderByDesc('id')
            ->limit(6000)
            ->get()
            ->unique(static fn (TelegramSecurityBotUpdate $row) => $row->chat_id . ':' . $row->message_id)
            ->values();

        $text = __('security_bot.held', [
            'from' => $from->copy()->timezone(config('app.timezone'))->format('d.m H:i'),
            'count' => $messages->count(),
            'chats' => $rows->pluck('chat_id')->unique()->count(),
        ], $locale);

        try {
            $this->out->text($profile->ownerChat(), $text);

            $file = $messages->isEmpty() ? null : $this->export->messages(
                $profile,
                $messages,
                __('security_bot.held_file', [], $locale),
                $locale,
                'deleted_' . now()->format('Y-m-d') . '.html',
            );

            if ($file !== null) {
                try {
                    $this->out->upload('sendDocument', [
                        'chat_id' => $profile->ownerChat(),
                        'caption' => strip_tags(__('security_bot.held_file', [], $locale)) . ' · ' . $file['count'],
                        'parse_mode' => 'HTML',
                    ], 'document', $file['path'], $file['name']);
                } finally {
                    @unlink($file['path']);
                }
            }
        } catch (BotApiError $e) {
            Log::warning('Security bot: the held week not told', ['profile' => $profile->id, 'error' => $e->reason()]);
        }
    }
}
