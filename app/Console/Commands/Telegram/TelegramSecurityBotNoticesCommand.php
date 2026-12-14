<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotNotifier;
use Illuminate\Console\Command;

/**
 * The profile bot's notices of deleted messages that did not go right
 * after the webhook (Telegram unreachable): again, at most
 * SecurityBotNotifier::TRIES times, for a day. Started by the scheduler
 * every minute while the bot is on.
 */
final class TelegramSecurityBotNoticesCommand extends Command
{
    protected $signature = 'telegram:security-bot-notices';

    protected $description = 'Send again the profile bot notices of deleted messages that did not go';

    public function handle(SecurityBotNotifier $notifier): int
    {
        $settled = $notifier->retry();

        if ($settled > 0) {
            $this->info(sprintf('Notices settled: %d', $settled));
        }

        return self::SUCCESS;
    }
}
