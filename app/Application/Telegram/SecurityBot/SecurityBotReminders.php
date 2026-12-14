<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\Log;

/**
 * "Нет ответа больше часа" (the owner turns it on in /settings): a person
 * wrote, the owner has not answered for an hour - once, during the day
 * (08:00-22:00), for at most 3 hours after; a chat answered or silenced
 * is not reminded of.
 */
final class SecurityBotReminders
{
    private const AFTER_MINUTES = 60;

    private const UNTIL_MINUTES = 180;

    private const DAY_FROM = 8;

    private const DAY_TO = 22;

    public function __construct(
        private readonly SecurityBotOut $out,
        private readonly SecurityBotPrefs $prefs,
    ) {}

    /** @return int reminders sent */
    public function run(): int
    {
        $hour = (int) now()->timezone(config('app.timezone'))->format('G');

        if ($hour < self::DAY_FROM || $hour >= self::DAY_TO) {
            return 0;
        }

        $sent = 0;

        $profiles = TelegramSecurityBotConnection::query()
            ->where('is_enabled', true)
            ->whereIn('access', [SecurityBotAccess::OPERATOR, SecurityBotAccess::ALLOWED, SecurityBotAccess::ADMIN])
            ->get()
            ->filter(fn (TelegramSecurityBotConnection $c) => $this->prefs->on($c, 'no_reply') && ! $this->prefs->on($c, 'paused'));

        foreach ($profiles as $connection) {
            $sent += $this->profile($connection);
        }

        return $sent;
    }

    private function profile(TelegramSecurityBotConnection $connection): int
    {
        $sent = 0;

        /* The last message of each chat written to within the 3 hours. */
        $lastIds = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
            ->whereNotNull('chat_id')
            ->where('created_at', '>=', now()->subMinutes(self::UNTIL_MINUTES))
            ->groupBy('chat_id')
            ->selectRaw('MAX(id) as id')
            ->pluck('id');

        $waiting = TelegramSecurityBotUpdate::query()
            ->whereKey($lastIds->all())
            ->where('outgoing', false)
            ->whereNull('deleted_at')
            ->where('created_at', '<=', now()->subMinutes(self::AFTER_MINUTES))
            ->get();

        foreach ($waiting as $row) {
            if ((bool) ($row->body()['from']['is_bot'] ?? false) || $this->prefs->isMuted($connection, $row->chat_id) || $this->remindedSinceAnswer($row)) {
                continue;
            }

            $row->forceFill(['reminded_at' => now()])->save();
            $locale = $connection->locale();
            $words = $row->words();

            try {
                $this->out->text($connection->ownerChat(), __('security_bot.no_reply', [
                    'who' => SecurityBotOut::person($row->chat_id, $row->chat_name),
                    'quote' => $words !== '' ? SecurityBotOut::quote(SecurityBotOut::cut($words, 300)) : '<i>' . __('security_bot.kinds.' . ($row->kind ?: 'other'), [], $locale) . '</i>',
                ], $locale), SecurityBotOut::keyboard([[
                    SecurityBotOut::link(__('security_bot.buttons.open', [], $locale), SecurityBotOut::chatLink((int) $row->chat_id, $row->body()['chat']['username'] ?? null)),
                    SecurityBotOut::button(__('security_bot.buttons.mute', [], $locale), 'sb:mute:' . $row->chat_id),
                ]]));
                $sent++;
            } catch (BotApiError $e) {
                Log::warning('Security bot reminder not sent', ['profile' => $connection->id, 'error' => $e->reason()]);
            }
        }

        return $sent;
    }

    /** Reminded already since the owner last answered in this chat. */
    private function remindedSinceAnswer(TelegramSecurityBotUpdate $row): bool
    {
        $answered = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $row->connection_id)
            ->where('chat_id', $row->chat_id)
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)
            ->where('outgoing', true)
            ->max('id');

        return TelegramSecurityBotUpdate::query()
            ->where('connection_id', $row->connection_id)
            ->where('chat_id', $row->chat_id)
            ->where('id', '>', (int) $answered)
            ->whereNotNull('reminded_at')
            ->exists();
    }
}
