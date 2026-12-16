<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\Payments\BotPayments;
use Illuminate\Console\Command;

/**
 * The bots' subscriptions, started by the scheduler every few minutes
 * while a bot asks for money: the paid months that ended shut and their
 * people told with the pay buttons, the ones ending in a few days
 * reminded (once), old unpaid offers closed.
 */
final class TelegramBotPaymentsCommand extends Command
{
    protected $signature = 'telegram:bot-payments';

    protected $description = 'Bot subscriptions: shut the ended ones, remind the ones ending soon';

    public function handle(BotPayments $payments): int
    {
        $told = $payments->sweep();

        if ($told > 0) {
            $this->info(sprintf('told: %d', $told));
        }

        return self::SUCCESS;
    }
}
