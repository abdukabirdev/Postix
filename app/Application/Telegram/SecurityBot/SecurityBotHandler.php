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
        private readonly SecurityBotOnboarding $onboarding,
    ) {}

    public function handle(TelegramSecurityBotUpdate $row): void
    {
        try {
            /* Banned in the panel (the owner, 12-19): the bot is silent to them. */
            if ($this->banned($row)) {
                return;
            }

            match ($row->type) {
                TelegramSecurityBotUpdate::BUSINESS_DELETED => $this->notifier->deletion($row),
                TelegramSecurityBotUpdate::BUSINESS_EDITED => $this->notifier->edit($row),
                TelegramSecurityBotUpdate::BUSINESS_CONNECTION => $this->connection($row),
                TelegramSecurityBotUpdate::BUSINESS_MESSAGE => $this->message($row),
                'message' => $this->commands->message($row),
                'callback_query' => $this->commands->callback($row),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('Security bot update not handled', ['update_id' => $row->update_id, 'type' => $row->type, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The person behind the bot's own chat, a button or the bot added is
     * banned. Their profile's messages never get here: not kept at all.
     */
    private function banned(TelegramSecurityBotUpdate $row): bool
    {
        $userId = match ($row->type) {
            'message', 'callback_query' => $row->from_id,
            TelegramSecurityBotUpdate::BUSINESS_CONNECTION => $row->connection_id !== null
                ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->value('user_id')
                : null,
            default => null,
        };

        return $userId !== null && SecurityBotAccess::banned((int) $userId);
    }

    /** The bot added by someone who has not accepted the terms: the first steps, nothing else yet. */
    private function connection(TelegramSecurityBotUpdate $row): void
    {
        $connection = $row->connection_id !== null
            ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first()
            : null;

        if ($connection !== null && $connection->is_enabled && ! SecurityBotOnboarding::agreed($connection->user_id)) {
            $this->onboarding->begin($connection);

            return;
        }

        $this->notifier->connectionChanged($row);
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
