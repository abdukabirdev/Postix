<?php

declare(strict_types=1);

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\Contracts\ContractCrm;
use Illuminate\Console\Command;

/**
 * The lawyer's terms of the contracts group into the CRM, started by the
 * scheduler every minute: what is new or changed, nothing twice. Opens no
 * Telegram session.
 */
final class TelegramContractsCrmCommand extends Command
{
    protected $signature = 'telegram:contracts-crm';

    protected $description = 'Contracts: send the lawyer\'s terms to the CRM';

    public function handle(ContractCrm $crm): int
    {
        $sent = $crm->sync();

        if ($sent > 0) {
            $this->info(sprintf('sent: %d', $sent));
        }

        return self::SUCCESS;
    }
}
