<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotBurst;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * A mass deletion (the owner, 12-14): when one chat loses many messages
 * one after another, the owner is not flooded - the bot says it switched
 * to gathering, and once the deleting stops for 5 minutes sends all of it
 * as one file. "Показать сейчас" gives the file so far.
 */
final class SecurityBotBursts
{
    /** Messages deleted in one chat within WINDOW seconds that make a mass deletion. */
    public const THRESHOLD = 5;

    public const WINDOW = 60;

    /** The deleting stopped for this long: the file goes, seconds. */
    public const QUIET = 300;

    public function __construct(
        private readonly SecurityBotOut $out,
        private readonly SecurityBotExport $export,
        private readonly SecurityBotPrefs $prefs,
    ) {}

    /**
     * Whether this deletion goes into a mass deletion (one file later)
     * instead of its own notice.
     */
    public function take(TelegramSecurityBotConnection $connection, TelegramSecurityBotUpdate $deletion, int $messages): bool
    {
        $active = TelegramSecurityBotBurst::query()
            ->where('connection_id', $connection->connection_id)
            ->where('chat_id', $deletion->chat_id)
            ->whereNull('sent_at')
            ->where('last_at', '>=', now()->subSeconds(self::QUIET))
            ->latest('id')
            ->first();

        if ($active !== null) {
            $deletion->forceFill(['burst_id' => $active->id])->save();
            $active->forceFill(['last_at' => now(), 'messages' => $active->messages + $messages])->save();

            return true;
        }

        $recent = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('chat_id', $deletion->chat_id)
            ->where('type', TelegramSecurityBotUpdate::BUSINESS_DELETED)
            ->whereNull('burst_id')
            ->where('id', '<>', $deletion->id)
            ->where('created_at', '>=', now()->subSeconds(self::WINDOW))
            ->get();

        $total = $messages + $recent->sum(static fn (TelegramSecurityBotUpdate $row) => count(SecurityBotService::deletedIds($row->body())));

        if ($total < self::THRESHOLD) {
            return false;
        }

        $burst = TelegramSecurityBotBurst::query()->create([
            'connection_id' => $connection->connection_id,
            'chat_id' => (int) $deletion->chat_id,
            'chat_name' => $deletion->chat_name,
            'started_at' => $recent->min('created_at') ?? now(),
            'last_at' => now(),
            'messages' => $total,
        ]);

        TelegramSecurityBotUpdate::query()->whereKey([$deletion->id, ...$recent->pluck('id')->all()])->update(['burst_id' => $burst->id]);

        Log::info('Security bot mass deletion', ['profile' => $connection->id, 'chat' => $deletion->chat_id, 'burst' => $burst->id, 'messages' => $total]);

        $locale = $connection->locale();

        try {
            $this->out->text(
                $connection->ownerChat(),
                __('security_bot.burst_start', ['who' => SecurityBotOut::person($deletion->chat_id, $deletion->chat_name)], $locale),
                SecurityBotOut::keyboard([[SecurityBotOut::button(__('security_bot.buttons.now', [], $locale), 'sb:burst:' . $burst->id)]]),
            );
        } catch (BotApiError $e) {
            Log::warning('Security bot mass deletion: not told', ['burst' => $burst->id, 'error' => $e->reason()]);
        }

        return true;
    }

    /**
     * The mass deletions that went quiet: their file to the owner.
     *
     * @return int how many went
     */
    public function close(): int
    {
        $sent = 0;

        $quiet = TelegramSecurityBotBurst::query()
            ->whereNull('sent_at')
            ->where('last_at', '<', now()->subSeconds(self::QUIET))
            ->orderBy('id')
            ->limit(10)
            ->get();

        foreach ($quiet as $burst) {
            $connection = TelegramSecurityBotConnection::query()->where('connection_id', $burst->connection_id)->first();

            if ($connection === null) {
                $burst->forceFill(['sent_at' => now(), 'error' => 'no profile'])->save();

                continue;
            }

            try {
                $this->send($burst, $connection, final: true);
                $burst->forceFill(['sent_at' => now(), 'error' => null])->save();
                $sent++;
            } catch (BotApiError $e) {
                $burst->forceFill([
                    'error' => mb_substr($e->reason(), 0, 255),
                    /* Telegram busy: next minute; refused for good: given up. */
                    'sent_at' => $e->transient ? null : now(),
                ])->save();
            }
        }

        return $sent;
    }

    /** "Показать сейчас": the file of what is gathered so far. @throws BotApiError */
    public function snapshot(TelegramSecurityBotBurst $burst, TelegramSecurityBotConnection $connection): void
    {
        $this->send($burst, $connection, final: false);
    }

    /** @throws BotApiError */
    private function send(TelegramSecurityBotBurst $burst, TelegramSecurityBotConnection $connection, bool $final): void
    {
        $locale = $connection->locale();
        $who = SecurityBotOut::person($burst->chat_id, $burst->chat_name);
        $deletions = TelegramSecurityBotUpdate::query()->where('burst_id', $burst->id)->get();
        $ids = $deletions->flatMap(static fn (TelegramSecurityBotUpdate $row) => SecurityBotService::deletedIds($row->body()))->unique()->values();

        $messages = $this->messages($connection, (int) $burst->chat_id, $ids);
        $unknown = max(0, $ids->count() - TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('chat_id', $burst->chat_id)
            ->whereIn('message_id', $ids->all())
            ->distinct()
            ->count('message_id'));

        $timezone = config('app.timezone');
        $head = $final
            ? __('security_bot.burst_done', [
                'who' => $who,
                'count' => $ids->count(),
                'from' => $burst->started_at->copy()->timezone($timezone)->format('H:i'),
                'to' => $burst->last_at->copy()->timezone($timezone)->format('H:i'),
            ], $locale)
            : __('security_bot.burst_so_far', ['who' => $who, 'count' => $ids->count()], $locale);

        if ($unknown > 0) {
            $head .= "\n<i>" . __('security_bot.burst_unknown', ['count' => $unknown], $locale) . '</i>';
        }

        $file = $this->export->messages(
            $connection,
            $messages,
            strip_tags(__('security_bot.burst_title', ['name' => $burst->chat_name ?? $burst->chat_id], $locale)),
            $locale,
            'deleted_' . $burst->chat_id . '_' . $burst->started_at->format('Y-m-d_H-i') . '.html',
        );

        if ($file === null) {
            $this->out->text($connection->ownerChat(), $head);

            return;
        }

        try {
            $this->out->upload('sendDocument', ['chat_id' => $connection->ownerChat(), 'caption' => $head, 'parse_mode' => 'HTML'], 'document', $file['path'], $file['name']);
        } finally {
            @unlink($file['path']);
        }
    }

    /**
     * The deleted messages the base has: the other side's, and the
     * owner's own when they asked for them.
     *
     * @param Collection<int, int> $ids
     *
     * @return Collection<int, TelegramSecurityBotUpdate>
     */
    private function messages(TelegramSecurityBotConnection $connection, int $chatId, Collection $ids): Collection
    {
        $own = $this->prefs->on($connection, 'own');

        return TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('chat_id', $chatId)
            ->whereIn('message_id', $ids->all())
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->when(! $own, fn ($query) => $query->where(fn ($q) => $q->where('outgoing', false)->orWhereNull('outgoing')))
            ->orderBy('id')
            ->get();
    }
}
