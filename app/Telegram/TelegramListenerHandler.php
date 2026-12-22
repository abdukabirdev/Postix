<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Application\Telegram\Actions\NudgeSilentClientChecks;
use App\Application\Telegram\Actions\PingSilentByName;
use App\Application\Telegram\Actions\ProcessAutoReply;
use App\Application\Telegram\Actions\ProcessClientCheckMessage;
use App\Application\Telegram\Actions\ProcessRequestCancellation;
use App\Application\Telegram\Actions\ProcessUntrackedOrders;
use App\Application\Telegram\Actions\RouteTelegramFile;
use App\Application\Telegram\Contracts\ContractReader;
use App\Application\Telegram\Services\AutoReplyTelegramGifs;
use App\Application\Telegram\Services\ChatReader;
use App\Application\Telegram\Services\ClientCheckSender;
use App\Application\Telegram\Services\DutyOwners;
use App\Application\Telegram\Services\ListenerSpamCheck;
use App\Application\Telegram\Services\MessageReactions;
use App\Application\Telegram\Services\OwnerMessageBackfill;
use App\Application\Telegram\Services\OwnerMessageLog;
use App\Application\Telegram\Services\OwnerTakeover;
use App\Application\Telegram\Services\OutreachProfile;
use App\Application\Telegram\Services\OutreachSender;
use App\Application\Telegram\Services\OwnMessages;
use App\Application\Telegram\Services\RequestCancellationAsker;
use App\Application\Telegram\Services\SenderBotNotices;
use App\Application\Telegram\Services\UntrackedOrdersReminder;
use App\Application\Telegram\Services\ScheduledMessageSender;
use App\Application\Telegram\Services\TelegramDriverCheckChats;
use App\Application\Telegram\Services\TelegramMessageTypeDetector;
use App\Enums\Drivers\TelegramDriverMessageType;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramListener;
use danog\MadelineProto\EventHandler\Attributes\Cron;
use danog\MadelineProto\EventHandler\Attributes\Handler;
use danog\MadelineProto\EventHandler\Media\Document;
use danog\MadelineProto\EventHandler\Message as TelegramIncomingMessage;
use danog\MadelineProto\EventHandler\SimpleFilter\Incoming;
use danog\MadelineProto\EventHandler\SimpleFilter\Outgoing;
use danog\MadelineProto\Loop\Update\UpdateLoop;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\ParseMode;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The event loop of one of the listeners next to Driver Check (CEO, Head
 * Operation ...): the account of a telegram_listeners row, doing what the
 * row's duties say.
 *
 * Driver Check's own handler (TelegramDriverCheckHandler) keeps reading the
 * groups and recording the checks and the penalties; this one carries the
 * plumbing every extra account needs - the start notice, a heartbeat the
 * panel reads, a health probe that asks for a restart - and runs the
 * duties it is given:
 *
 *  - the scheduled messages, when the listener is switched on for them
 *    (TelegramListener::hasDuty());
 *  - the penalties and the files, when DutyOwners says this listener is
 *    their owner ("Who does what" in the panel). Each is the same code
 *    Driver Check runs, on this account's session.
 */
final class TelegramListenerHandler extends SimpleEventHandler
{
    /**
     * Which listener this process is: startAndLoop() builds the handler
     * itself, so the command leaves the key here first.
     */
    public static ?string $key = null;

    private const HEALTH_CHECK_PERIOD = 15.0;

    /** Consecutive failed probes before the process asks to be restarted. */
    private const HEALTH_CHECK_STRIKES = 3;

    private const HEARTBEAT_PERIOD = 30.0;

    /** How long the list of watched groups is kept, seconds. */
    private const WATCH_REFRESH = 30.0;

    /** @var list<int>|null */
    private ?array $watched = null;

    private float $watchedAt = 0.0;

    /** The account this listener holds, re-read every WATCH_REFRESH seconds (the chat reader asks every second). */
    private ?int $readerAccountId = null;

    private float $readerAccountAt = 0.0;

    private int $unhealthyStrikes = 0;

    private bool $restartRequested = false;

    /**
     * The account whose session this process runs. When the panel gives the
     * listener another account, the process stops (the watchdog starts it on
     * the new one) and meanwhile serves nothing asked of the new account.
     */
    private ?int $startedAccountId = null;

    public function onStart(): void
    {
        $listener = $this->listener();

        if ($listener === null) {
            Log::critical('TelegramListenerHandler: no such listener, stopping', ['key' => self::$key]);

            $this->restartRequested = true;

            return;
        }

        $this->startedAccountId = $listener->telegram_account_id === null ? null : (int) $listener->telegram_account_id;

        try {
            $self = $this->getSelf();

            $account = $listener->account;

            $account?->update([
                ...(is_array($self) ? TelegramAccount::profileFrom($self) : []),
                'last_checked_at' => now(),
                'status' => 'running',
                'last_error' => null,
            ]);

            $this->messages->sendMessage([
                'peer' => 'me',
                'message' => "✅ <b>Listener «" . htmlspecialchars($listener->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "» запущен</b>\n\n"
                    . '🆔 Account ID: ' . ($account?->id ?? '—') . "\n"
                    . '⚙️ Обязанности: ' . ($this->dutyNames($listener) === [] ? '—' : implode(', ', $this->dutyNames($listener))) . "\n"
                    . '🕐 Время: ' . now()->format('Y-m-d H:i:s'),
                'parse_mode' => ParseMode::HTML,
                'no_webpage' => true,
            ]);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: start notice failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        Log::info('TelegramListenerHandler: started', ['key' => self::$key, 'duties' => $listener->duties()]);
    }

    /**
     * The panel's "is it alive" - the account's last_checked_at.
     */
    #[Cron(period: self::HEARTBEAT_PERIOD)]
    public function heartbeat(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            $listener = $this->listener();

            /* Switched off or removed in the panel: leave; the watchdog waits instead of restarting. */
            if ($listener === null || ! $listener->is_enabled) {
                $this->restartRequested = true;

                Log::warning('TelegramListenerHandler: switched off, stopping', ['key' => self::$key]);

                $this->stop();

                return;
            }

            /* Another account chosen in the panel: this session is not it any more; the watchdog starts the new one. */
            if ($this->accountMoved($listener)) {
                $this->restartRequested = true;

                Log::warning('TelegramListenerHandler: account changed, restarting on the new one', [
                    'key' => self::$key,
                    'from' => $this->startedAccountId,
                    'to' => $listener->telegram_account_id,
                ]);

                $this->stop();

                return;
            }

            $listener->account?->update(['last_checked_at' => now(), 'status' => 'running']);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: heartbeat failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Duty: the scheduled messages set to be written from this account.
     */
    #[Cron(period: 5.0)]
    public function sendScheduledMessages(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            $listener = $this->listener();

            /* Whatever is set to be written from this account, no switch needed. */
            if ($listener === null || $listener->telegram_account_id === null) {
                return;
            }

            app(ScheduledMessageSender::class)->flush($this, $listener->key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: scheduled messages failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Duty "outreach": the private messages to group admins the developer
     * queued, one at a time at OutreachSender's pace.
     */
    #[Cron(period: 10.0)]
    public function sendOutreach(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            $listener = $this->listener();

            if ($listener === null || $listener->telegram_account_id === null || ! $listener->hasDuty(TelegramListener::DUTY_OUTREACH) || $this->accountMoved($listener)) {
                return;
            }

            app(OutreachProfile::class)->tick($this, (int) $listener->telegram_account_id);
            app(OutreachSender::class)->flush($this, (int) $listener->telegram_account_id);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: outreach failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * The sender bot's new requests: the admin is told in a private message,
     * when the panel chose this listener for it (or it is the first one on).
     */
    #[Cron(period: 5.0)]
    public function notifySenderBotRequests(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            app(SenderBotNotices::class)->flush($this, (string) self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: sender bot notice failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Messages to this account: the notifications bots' files (for the kinds
     * it forwards), the penalties of the watched groups (when it owns the
     * penalty intake) and the private replies to penalties (for the roles it
     * delivers). Driver checks are never read here; that stays with Driver Check.
     */
    /**
     * A reaction under our message in a private chat (👍, 🤝): an answer of
     * the person like a message - it spares the nudge "why are you silent",
     * and an "ok" one is thanked now and then (ProcessAutoReply).
     *
     * @param array<string, mixed> $update
     */
    public function onUpdateMessageReactions(array $update): void
    {
        try {
            $owns = app(DutyOwners::class)->ownsPenalties(self::$key);

            Log::info('TelegramListenerHandler: reaction update', [
                'peer' => json_encode($update['peer'] ?? null),
                'first_reaction' => mb_substr((string) json_encode($update['reactions']['recent_reactions'][0] ?? $update['reactions']['results'][0] ?? null), 0, 300),
                'msg_id' => $update['msg_id'] ?? null,
                'recent' => count($update['reactions']['recent_reactions'] ?? []),
                'results' => count($update['reactions']['results'] ?? []),
                'owns_penalties' => $owns,
            ]);

            if (! $owns) {
                return;
            }

            $reaction = app(MessageReactions::class)->incoming($update);

            if ($reaction === null) {
                Log::info('TelegramListenerHandler: reaction not taken (not theirs, not new, or too old)');

                return;
            }

            app(ProcessAutoReply::class)->execute(
                telegram: $this,
                senderId: $reaction['sender'],
                messageId: $reaction['message'],
                text: $reaction['text'],
                listenerKey: self::$key,
                reaction: $reaction['agrees'],
            );
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: reaction failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    #[Handler]
    public function handleIncomingMessage(Incoming&TelegramIncomingMessage $message): void
    {
        try {
            $chatId = (int) ($message->chatId ?? 0);

            if ($chatId === 0 || $this->restartRequested) {
                return;
            }

            /* An answer of a group admin this account wrote an offer to: written down, nothing else is done with it. */
            if ($chatId > 0 && $this->noteOutreachReply($message, $chatId)) {
                return;
            }

            $owners = app(DutyOwners::class);

            if (
                $message->media instanceof Document
                && $owners->ownsFiles(self::$key)
                && app(RouteTelegramFile::class)->execute(
                    telegram: $this,
                    chatId: $chatId,
                    messageId: (int) ($message->id ?? 0),
                    fileName: (string) ($message->media->fileName ?? ''),
                    caption: (string) ($message->message ?? ''),
                    listenerKey: self::$key,
                )
            ) {
                return;
            }

            /* A watched place may be a private chat too: the CRM bot writes the tracking report to the account. */
            if ($owners->ownedBy(TelegramListener::DUTY_PENALTY_INTAKE, self::$key) && $this->takePenaltyIn($message, $chatId)) {
                return;
            }

            if ($chatId > 0 && $owners->ownsPenalties(self::$key)) {
                app(ProcessAutoReply::class)->execute(
                    telegram: $this,
                    senderId: (int) ($message->senderId ?? 0),
                    messageId: (int) ($message->id ?? 0),
                    text: (string) ($message->message ?? ''),
                    listenerKey: self::$key,
                );

                /* A person's voice or video: kept for its words to be written down. */
                app(OwnerMessageLog::class)->incomingMedia($message, self::$key);
            }
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: handle failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
                'chat_id' => $message->chatId ?? null,
                'message_id' => $message->id ?? null,
            ]);
        }
    }

    /**
     * Our own message in a private chat. Telegram hands back every one -
     * this process's too; one the owner typed by hand on his phone puts the
     * automatic talk in that chat aside for a while (OwnerTakeover).
     */
    #[Handler]
    public function handleOutgoingMessage(Outgoing&TelegramIncomingMessage $message): void
    {
        try {
            $chatId = (int) ($message->chatId ?? 0);

            if ($chatId <= 0 || $this->restartRequested || ! app(DutyOwners::class)->ownsPenalties(self::$key)) {
                return;
            }

            /* A voice or video: his is kept and stands the talk back, one of ours is passed by. */
            if (app(OwnerMessageLog::class)->outgoingMedia($message, self::$key)) {
                return;
            }

            /* A penalty or a report copy is ours whatever the marks say. */
            if (OwnMessages::systemText($message->message ?? null)) {
                return;
            }

            $person = app(OwnerTakeover::class)->outgoing($chatId, self::$key, (int) ($message->date ?? 0));

            /* His own words or voice, kept for the panel and the weekly look at how he talks. */
            if ($person !== null) {
                app(OwnerMessageLog::class)->fromTelegram($message, $person, self::$key);
            }
        } catch (Throwable $e) {
            Log::warning('TelegramListenerHandler: outgoing message not read', [
                'key' => self::$key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function noteOutreachReply(TelegramIncomingMessage $message, int $chatId): bool
    {
        if ($this->readerAccountId === null || microtime(true) - $this->readerAccountAt > self::WATCH_REFRESH) {
            $this->readerAccountId = $this->ownAccountId();
            $this->readerAccountAt = microtime(true);
        }

        if ($this->readerAccountId === null) {
            return false;
        }

        return app(OutreachSender::class)->noteReply(
            (int) $this->readerAccountId,
            (int) ($message->senderId ?? $chatId),
            (string) ($message->message ?? ''),
        );
    }

    /**
     * Duty "penalty intake": a penalty the bot posted in one of the watched
     * groups is recorded here, as Driver Check does when it is the one that
     * reads. The account must be a member of the group.
     */
    private function takePenaltyIn(TelegramIncomingMessage $message, int $chatId): bool
    {
        if (! in_array($chatId, $this->watchedChats(), true)) {
            return false;
        }

        $text = trim(\App\Application\Telegram\Services\LinkedText::expand((string) ($message->message ?? ''), $message->entities ?? []));

        $type = $text === '' ? null : app(TelegramMessageTypeDetector::class)->detect($text);

        /* "❌ Запрос отменён": the one who got its last penalty is asked why. */
        if ($type === TelegramDriverMessageType::REQUEST_CANCELLED) {
            app(ProcessRequestCancellation::class)->execute($chatId, (int) ($message->id ?? 0), $text);

            return true;
        }

        /* "📍 Не назначенные слежения": every operator of the list is hurried. */
        if ($type === TelegramDriverMessageType::UNTRACKED_ORDERS) {
            app(ProcessUntrackedOrders::class)->execute($chatId, (int) ($message->id ?? 0), $text);

            return true;
        }

        if ($type !== TelegramDriverMessageType::PENALTY) {
            return false;
        }

        app(ProcessClientCheckMessage::class)->execute(
            telegram: $this,
            chatId: $chatId,
            messageId: (int) ($message->id ?? 0),
            text: $text,
            raw: [
                'class' => $message::class,
                'id' => $message->id ?? null,
                'chat_id' => $message->chatId ?? null,
                'sender_id' => $message->senderId ?? null,
                'message' => $message->message ?? null,
                'date' => $message->date ?? null,
            ],
            listenerKey: self::$key,
        );

        return true;
    }

    /**
     * The watched groups, re-read from the database every WATCH_REFRESH seconds.
     *
     * @return list<int>
     */
    private function watchedChats(): array
    {
        if ($this->watched === null || microtime(true) - $this->watchedAt > self::WATCH_REFRESH) {
            $this->watched = app(TelegramDriverCheckChats::class)->knownIds();
            $this->watchedAt = microtime(true);
        }

        return $this->watched;
    }

    /**
     * Duty "penalties": the forwards waiting for this account (those Driver
     * Check handed over, and the ones Telegram refused), the comment after
     * the burst, and the nudge for the penalties nobody answered.
     */
    #[Cron(period: 2.0)]
    public function flushClientChecks(): void
    {
        if ($this->restartRequested || ! app(DutyOwners::class)->ownsPenalties(self::$key)) {
            return;
        }

        try {
            app(ClientCheckSender::class)->flush($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: client check flush failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        /* Apart, so a failure here never holds the comments back. */
        try {
            app(NudgeSilentClientChecks::class)->execute($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: client check nudge failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        /* After the nudge: a penalty still unanswered gets the person's name alone. Apart, as the nudge. */
        try {
            app(PingSilentByName::class)->execute($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: client check call by name failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        /* The cancelled requests: "why?" under their last penalty. */
        try {
            app(RequestCancellationAsker::class)->flush($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: cancellation question failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        /* The orders with no tracking: their operators are hurried. */
        try {
            app(UntrackedOrdersReminder::class)->flush($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: untracked orders reminder failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Duty "penalties": the auto replies page looking for a GIF in Telegram.
     */
    #[Cron(period: 1.0)]
    public function answerGifSearches(): void
    {
        if ($this->restartRequested || ! app(DutyOwners::class)->ownsPenalties(self::$key)) {
            return;
        }

        try {
            app(AutoReplyTelegramGifs::class)->serve($this);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: GIF search failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * The voices and videos already in the chats of the people this account
     * writes to, when the panel asked for them (OwnerMessageBackfill).
     */
    #[Cron(period: 15.0)]
    public function backfillVoices(): void
    {
        if ($this->restartRequested || ! app(DutyOwners::class)->ownsPenalties(self::$key)) {
            return;
        }

        try {
            app(OwnerMessageBackfill::class)->tick($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: voice backfill failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The developer's chat reader (GET /api/telegram/reader): this process
     * holds the account's session, so the reads asked of it are answered here.
     */
    #[Cron(period: 1.0)]
    public function serveChatReads(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            if ($this->readerAccountId === null || microtime(true) - $this->readerAccountAt > self::WATCH_REFRESH) {
                $this->readerAccountId = $this->ownAccountId();
                $this->readerAccountAt = microtime(true);
            }

            if ($this->readerAccountId === null) {
                return;
            }

            app(ChatReader::class)->serve($this, (int) $this->readerAccountId);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: chat reads failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * "Проверить спам" on the sessions page for this listener's account:
     * nobody else may open the session, so @SpamBot is asked from here.
     */
    #[Cron(period: 5.0)]
    public function serveSpamCheck(): void
    {
        if ($this->restartRequested || $this->readerAccountId === null) {
            return;
        }

        try {
            app(ListenerSpamCheck::class)->tick($this, (int) $this->readerAccountId);
        } catch (Throwable $e) {
            Log::warning('TelegramListenerHandler: spam check failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Duty "files": the forwards Telegram refused, tried again a minute later.
     */
    #[Cron(period: 60.0)]
    public function retryFileForwards(): void
    {
        if ($this->restartRequested || ! app(DutyOwners::class)->ownsFiles(self::$key)) {
            return;
        }

        try {
            app(RouteTelegramFile::class)->retry($this, self::$key);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: file forward retry failed', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Duty "contracts": the contracts group read into the database - all of
     * it the first time, then what is new (Contracts\ContractReader).
     */
    #[Cron(period: 30.0)]
    public function readContracts(): void
    {
        if ($this->restartRequested || ! app(DutyOwners::class)->ownedBy(TelegramListener::DUTY_CONTRACTS, self::$key)) {
            return;
        }

        try {
            app(ContractReader::class)->tick($this);
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: contracts not read', ['key' => self::$key, 'error' => $e->getMessage(), 'exception' => $e::class]);
        }
    }

    /**
     * MadelineProto can lose its update loop without the process noticing;
     * a dead loop is unrecoverable in place, so the process is stopped and
     * the watchdog starts a new one.
     */
    #[Cron(period: self::HEALTH_CHECK_PERIOD)]
    public function healthCheck(): void
    {
        if ($this->restartRequested) {
            return;
        }

        try {
            if (! $this->updateLoopAlive()) {
                $this->unhealthyStrikes++;

                Log::warning('TelegramListenerHandler: health probe failed', [
                    'key' => self::$key,
                    'strikes' => $this->unhealthyStrikes,
                ]);

                if ($this->unhealthyStrikes >= self::HEALTH_CHECK_STRIKES) {
                    $this->restartRequested = true;

                    Log::critical('TelegramListenerHandler: update loop is dead, asking for a restart', ['key' => self::$key]);

                    $this->stop();
                }

                return;
            }

            $this->unhealthyStrikes = 0;
        } catch (Throwable $e) {
            Log::error('TelegramListenerHandler: health probe error', [
                'key' => self::$key,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }
    }

    private function updateLoopAlive(): bool
    {
        $api = $this->wrapper->getAPI();

        /* An IPC client: the loops live in another process. */
        if (! $api instanceof MTProto) {
            return true;
        }

        $updater = $api->updaters[UpdateLoop::GENERIC] ?? null;

        if ($updater === null) {
            return true;
        }

        if (! $updater->isRunning()) {
            return false;
        }

        $feeder = $api->feeders[UpdateLoop::GENERIC] ?? null;

        return $feeder === null || $feeder->isRunning();
    }

    /**
     * What this listener does right now: its own switches and the duties
     * DutyOwners gives it.
     *
     * @return list<string>
     */
    private function dutyNames(TelegramListener $listener): array
    {
        $owners = app(DutyOwners::class);

        $owned = [];

        if ($owners->ownedBy(TelegramListener::DUTY_PENALTY_INTAKE, $listener->key)) {
            $owned[] = TelegramListener::DUTY_PENALTY_INTAKE;
        }

        if ($owners->ownsPenalties($listener->key)) {
            $owned[] = TelegramListener::DUTY_PENALTIES . ' (' . implode(', ', $owners->penaltyRoles($listener->key)) . ')';
        }

        if ($owners->ownsFiles($listener->key)) {
            $owned[] = TelegramListener::DUTY_FILE_ROUTES;
        }

        if ($owners->ownedBy(TelegramListener::DUTY_CONTRACTS, $listener->key)) {
            $owned[] = TelegramListener::DUTY_CONTRACTS;
        }

        return [...$listener->duties(), ...$owned];
    }

    /**
     * The panel now gives this listener another account than the one whose
     * session the process runs.
     */
    private function accountMoved(TelegramListener $listener): bool
    {
        return $this->startedAccountId !== null && (int) $listener->telegram_account_id !== $this->startedAccountId;
    }

    /**
     * The account this process may serve: its listener's, and only while it
     * is still the one whose session runs here.
     */
    private function ownAccountId(): ?int
    {
        $listener = $this->listener();

        if ($listener === null || $listener->telegram_account_id === null || $this->accountMoved($listener)) {
            return null;
        }

        return (int) $listener->telegram_account_id;
    }

    private function listener(): ?TelegramListener
    {
        return self::$key === null
            ? null
            : TelegramListener::query()->where('key', self::$key)->with('account')->first();
    }
}
