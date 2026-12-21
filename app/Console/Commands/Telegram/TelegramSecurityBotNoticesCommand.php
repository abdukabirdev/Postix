<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotBursts;
use App\Application\Telegram\Payments\BotBroadcasts;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\SecurityBot\SecurityBotCommands;
use App\Application\Telegram\SecurityBot\SecurityBotHandler;
use App\Application\Telegram\SecurityBot\SecurityBotMedia;
use App\Application\Telegram\SecurityBot\SecurityBotNotifier;
use App\Application\Telegram\SecurityBot\SecurityBotReminders;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The profile bot's minute, started by the scheduler while the bot is on:
 *
 *   - notices of deleted messages that did not go after the webhook, again
 *     (the gaps growing: SecurityBotNotifier::RETRY_MINUTES, for a day);
 *   - mass deletions gone quiet for 5 minutes: their file to the owner;
 *   - the chats' files downloaded to keep (30 days, up to 20 MB each),
 *     Telegram out of reach: again with the same growing gaps;
 *   - "no answer for an hour" reminders;
 *   - files older than 30 days and profiles taken off 30 days ago removed
 *     (once an hour);
 *   - the command menu set when it changed;
 *   - the answers owed since Telegram was out of reach, once per person
 *     (BotOwedReplies), and the admin's requests that did not reach them;
 *   - the panel's mailing to the bot's people (BotBroadcasts), ~40 s a run.
 *
 * One part failing does not stop the others.
 */
final class TelegramSecurityBotNoticesCommand extends Command
{
    protected $signature = 'telegram:security-bot-notices';

    protected $description = 'Profile bot minute: notices again, mass deletion files, media kept, reminders, cleanup';

    public function handle(
        SecurityBotNotifier $notifier,
        SecurityBotBursts $bursts,
        SecurityBotMedia $media,
        SecurityBotReminders $reminders,
        SecurityBotCommands $commands,
        SecurityBotHandler $handler,
        BotBroadcasts $broadcasts,
    ): int {
        $steps = [
            'menu' => static fn () => $commands->ensureMenu(),
            'owed' => static fn () => $handler->retryOwed(),
            'notices' => static fn () => $notifier->retry(),
            'bursts' => static fn () => $bursts->close(),
            'reminders' => static fn () => $reminders->run(),
            'media' => static fn () => $media->fetch(),
            /* Once an hour is enough for what is 30 days old. */
            'cleanup' => static fn () => now()->minute === 17 ? array_sum($media->cleanup()) : 0,
            /* Last: it takes what is left of the minute. */
            'broadcast' => static fn () => $broadcasts->run(BotPaymentSettings::SECURITY, 40),
        ];

        foreach ($steps as $name => $step) {
            try {
                $done = $step();

                if (is_int($done) && $done > 0) {
                    $this->info(sprintf('%s: %d', $name, $done));
                }
            } catch (Throwable $e) {
                Log::error('Security bot minute failed', ['step' => $name, 'error' => $e->getMessage()]);
                $this->error(sprintf('%s: %s', $name, $e->getMessage()));
            }
        }

        return self::SUCCESS;
    }
}
