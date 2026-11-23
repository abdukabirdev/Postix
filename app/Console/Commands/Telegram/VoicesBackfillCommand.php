<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\Services\OwnerMessageBackfill;
use Illuminate\Console\Command;

/**
 * Asks the running Telegram processes to read the people's private chats
 * back --days and keep every voice, round video and video in them
 * (OwnerMessageBackfill) - the same as the button on Driver Check > ИИ >
 * Голосовые. Only the processes holding the accounts can read: they must
 * be running. --status shows how far they got.
 */
final class VoicesBackfillCommand extends Command
{
    protected $signature = 'telegram:voices-backfill
        {--days=7 : How many days back}
        {--status : Only show how far the last search got}';

    protected $description = 'Find the voices and videos already in the private chats (last N days)';

    public function handle(OwnerMessageBackfill $backfill): int
    {
        if (! $this->option('status')) {
            $request = $backfill->request((int) $this->option('days'));
            $this->info("Asked: {$request['days']} days back. The running Telegram processes pick it up within 15 s.");
        }

        $status = $backfill->status();

        if ($status['progress'] === []) {
            $this->line('Nobody started yet.');

            return self::SUCCESS;
        }

        $this->table(
            ['Process', 'Status', 'People', 'Found', 'Kept', 'Already', 'Files', 'Errors'],
            collect($status['progress'])->map(fn (array $p, string $key): array => [
                $key,
                $p['status'] ?? '?',
                count($p['people_done'] ?? []) . ' / ' . ($p['people_total'] ?? 0),
                $p['found'] ?? 0,
                $p['kept'] ?? 0,
                $p['already'] ?? 0,
                $p['files'] ?? 0,
                count($p['errors'] ?? []),
            ])->values()->all(),
        );

        return self::SUCCESS;
    }
}
