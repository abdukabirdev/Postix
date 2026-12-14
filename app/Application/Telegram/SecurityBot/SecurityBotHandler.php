<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An update just kept, after the webhook has answered: who does what
 * with it - the notices (deleted, edited, the bot added or taken off),
 * the warnings, the bot's own chat (commands and buttons).
 */
final class SecurityBotHandler
{
    public function __construct(
        private readonly SecurityBotNotifier $notifier,
        private readonly SecurityBotGuard $guard,
        private readonly SecurityBotCommands $commands,
    ) {}

    public function handle(TelegramSecurityBotUpdate $row): void
    {
        try {
            match ($row->type) {
                TelegramSecurityBotUpdate::BUSINESS_DELETED => $this->notifier->deletion($row),
                TelegramSecurityBotUpdate::BUSINESS_EDITED => $this->notifier->edit($row),
                TelegramSecurityBotUpdate::BUSINESS_CONNECTION => $this->notifier->connectionChanged($row),
                TelegramSecurityBotUpdate::BUSINESS_MESSAGE => $this->message($row),
                'message' => $this->commands->message($row),
                'callback_query' => $this->commands->callback($row),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('Security bot update not handled', ['update_id' => $row->update_id, 'type' => $row->type, 'error' => $e->getMessage()]);
        }
    }

    private function message(TelegramSecurityBotUpdate $row): void
    {
        $connection = $row->connection_id !== null
            ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first()
            : null;

        if ($connection === null || ! SecurityBotAccess::granted($connection->access)) {
            return;
        }

        $row->outgoing === true
            ? $this->guard->viewOnce($row, $connection)
            : $this->guard->check($row, $connection);
    }
}
