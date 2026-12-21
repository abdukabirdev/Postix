<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Support\BotOwedReplies;
use App\Models\Telegram\TelegramBotOwedReply;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An update just kept, after the webhook has answered: who does what
 * with it - the notices (deleted, edited, the bot added or taken off),
 * the warnings, the bot's own chat (commands and buttons). An answer that
 * found Telegram out of reach is owed and given later, once
 * (BotOwedReplies; the owner, 12-21).
 */
final class SecurityBotHandler
{
    public function __construct(
        private readonly SecurityBotNotifier $notifier,
        private readonly SecurityBotGuard $guard,
        private readonly SecurityBotCommands $commands,
        private readonly SecurityBotOnboarding $onboarding,
        private readonly BotOwedReplies $owedReplies,
    ) {}

    public function handle(TelegramSecurityBotUpdate $row): void
    {
        $unreachable = SecurityBotOut::unreachable();
        $delivered = SecurityBotOut::delivered();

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

        try {
            $this->owed($row, SecurityBotOut::unreachable() > $unreachable, SecurityBotOut::delivered() > $delivered);
        } catch (Throwable $e) {
            Log::error('Security bot owed answer not kept', ['update_id' => $row->update_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Each minute (telegram:security-bot-notices): the answers that could
     * not go while Telegram was out of reach, once per person - their last
     * message answered again, or (a button, the bot added) what /start says
     * now. Then the admin's requests that did not reach the admin.
     *
     * @return int answered
     */
    public function retryOwed(): int
    {
        $answered = $this->owedReplies->retry(BotPaymentSettings::SECURITY, function (TelegramBotOwedReply $owed): bool {
            $unreachable = SecurityBotOut::unreachable();
            $update = $owed->update_ref !== null ? TelegramSecurityBotUpdate::query()->find($owed->update_ref) : null;

            if (SecurityBotAccess::banned($owed->telegram_user_id)) {
                return true;
            }

            $update?->type === 'message'
                ? $this->commands->message($update)
                : $this->commands->state($owed->chat_id, $owed->telegram_user_id);

            return SecurityBotOut::unreachable() === $unreachable;
        });

        return $answered + $this->notifier->askAdminAgain();
    }

    /**
     * The person's own chat (a message, a button) or the bot added: no
     * answer could go because Telegram was out of reach - one is owed;
     * something went - nothing is owed any more.
     */
    private function owed(TelegramSecurityBotUpdate $row, bool $unreachable, bool $delivered): void
    {
        [$person, $chat] = match ($row->type) {
            'message' => [$row->from_id, $row->chat_id],
            'callback_query' => [$row->from_id, (int) ($row->body()['message']['chat']['id'] ?? $row->from_id)],
            TelegramSecurityBotUpdate::BUSINESS_CONNECTION => (function () use ($row): array {
                $connection = $row->connection_id !== null ? TelegramSecurityBotConnection::query()->where('connection_id', $row->connection_id)->first() : null;

                return $connection !== null && $connection->is_enabled ? [$connection->user_id, $connection->ownerChat()] : [null, null];
            })(),
            default => [null, null],
        };

        if ($person === null || $chat === null) {
            return;
        }

        /* Nothing went at all (half of an answer is not given twice). */
        if ($unreachable && ! $delivered) {
            $this->owedReplies->owe(BotPaymentSettings::SECURITY, (int) $person, (int) $chat, $row->id, 'Telegram out of reach');
        } elseif ($delivered) {
            $this->owedReplies->settle(BotPaymentSettings::SECURITY, (int) $person);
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
