<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\Services\GroupInviteService;
use App\Application\Telegram\Support\SignalStop;
use App\Telegram\TelegramProcessLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Revolt\EventLoop;
use Throwable;

final class TelegramGroupInviteCommand extends Command
{
    /**
     * Held for as long as a run lasts: the panel reads it to say "running",
     * and a second run is refused.
     */
    public const LOCK_NAME = 'group-invite';

    protected $signature = 'telegram:group-invites
        {--trigger=manual : Who started it: manual or schedule}
        {--check : Only look up the people already sent in their groups, invite nobody}
        {--left : Who left: read the groups\' members lists, look up one by one whoever they do not settle, invite nobody}
        {--activity : Every account looks at who of its people is active (contacts\' statuses, who wrote in its groups), invite nobody}
        {--who= : Who is invited in this run: inactive, low_active, active, wrote_ours, green, all (the panel\'s choice when left out)}';

    protected $description = 'Invite the accounts\' contacts into the chosen groups';

    public function handle(GroupInviteService $invites): int
    {
        EventLoop::setErrorHandler(static function (Throwable $e): void {
            /* A kill (SIGTERM) stops the run the way the panel's Stop does, it is not only logged. */
            if (SignalStop::handle($e, fn () => GroupInviteService::requestStop(null))) {
                return;
            }

            Log::error('Group invite: an exception in the event loop', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        });

        if (TelegramProcessLock::attempt(self::LOCK_NAME) === TelegramProcessLock::HELD) {
            $this->warn('Another group invite is already running.');

            return self::SUCCESS;
        }

        try {
            $trigger = $this->option('trigger') === 'schedule' ? 'schedule' : 'manual';

            $totals = $invites->run(
                fn (string $line) => $this->line($line),
                $trigger,
                (bool) $this->option('check'),
                (bool) $this->option('left'),
                (bool) $this->option('activity'),
                $this->option('who') !== null ? (string) $this->option('who') : null,
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            TelegramProcessLock::release(self::LOCK_NAME);
        }

        $this->info(sprintf(
            'Accounts: %d, batches: %d, added: %d, not added: %d, already in: %d, cannot be added: %d, unchecked: %d, still in: %d, left: %d, back: %d',
            $totals['accounts'],
            $totals['batches'],
            $totals['invited'],
            $totals['not_added'],
            $totals['already'],
            $totals['failed'],
            $totals['sent'],
            $totals['stayed'],
            $totals['left'],
            $totals['back'],
        ));

        return self::SUCCESS;
    }
}
