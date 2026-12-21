<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Payments\BotBroadcasts;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Application\Telegram\Support\BotOwedReplies;
use App\Models\Telegram\TelegramBotOwedReply;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotUser;
use DomainException;
use Illuminate\Support\Facades\Log;

/**
 * The sender bot itself: the token from the panel, the updates (they come
 * by the webhook straight to our server; it is set from the panel when a
 * token is connected - never polled), the posts that are due, the groups.
 *
 * 12-16: the site's certificate is back - Telegram calls us straight, with
 * SECRET in X-Telegram-Bot-Api-Secret-Token. Until then it went through
 * izicrm.uz (its TelegramPostixSenderBotController), which sends the same
 * secret as X-Postix-Secret: still taken, so nothing is lost before the
 * webhook is set again, and TELEGRAM_SENDER_BOT_WEBHOOK can point it back.
 */
final class SenderBotService
{
    /** Where Telegram sends the bot's updates (SenderBotWebhookController). */
    public const WEBHOOK = 'https://postixai.uz/api/telegram/sender-bot/webhook';

    /** The webhook's secret: Telegram sends it back with every update (izicrm sent the same). */
    public const SECRET = 'c2283uJ2AdZxSQO-oD9XjDNesZ8CLkLnNUhg-K9xuws';

    /** The longest sleep between two looks at the posts, seconds. */
    private const NAP = 20;

    /** The person whose own dialog the update in hand is (owed an answer if none could go). */
    private ?int $person = null;

    public function __construct(
        private readonly SenderBotSettings $settings,
        private readonly SenderBotDialog $dialog,
        private readonly SenderBotDelivery $delivery,
        private readonly SenderBotAdminDialog $admin,
        private readonly SenderBotDrivers $drivers,
        private readonly SenderBotChat $chat,
        private readonly SenderBotTranscript $transcript,
        private readonly BotOwedReplies $owedReplies,
        private readonly BotBroadcasts $broadcasts,
    ) {}

    /**
     * The token typed in the panel: a bot of its own. Its webhook is pointed
     * at our server (webhook_error: why that failed, null when done); the bot
     * before it, if another, stops getting updates, and the groups are
     * checked for the new one (groups_missing: the switched-on groups it is
     * not in; null for the first bot).
     *
     * @return array{id: int, username: string, name: string, webhook_error: string|null, groups_missing: int|null}
     *
     * @throws DomainException taken
     * @throws BotApiError
     */
    public function connect(string $token): array
    {
        if (in_array($token, SenderBotSettings::takenTokens(), true)) {
            throw new DomainException('taken');
        }

        $api = new BotApi($token);
        $me = (array) $api->call('getMe');

        $bot = [
            'id' => (int) ($me['id'] ?? 0),
            'username' => (string) ($me['username'] ?? ''),
            'name' => trim((string) ($me['first_name'] ?? '')),
        ];

        /*
         * Another bot instead (the owner, 12-03: change the bot quickly): the
         * old one stops sending its updates, or they would be answered by
         * the new one, which those people never started.
         */
        $old = $this->settings->token();

        if ($old !== null && $old !== $token) {
            try {
                (new BotApi($old))->call('deleteWebhook');
            } catch (BotApiError) {
                /* Blocked or revoked: it sends nothing anyway. */
            }
        }

        $this->settings->saveToken($token, $bot);
        $bot['webhook_error'] = $this->setWebhook($api);
        $bot['groups_missing'] = null;

        /* Another bot: at once which of our groups it is not in yet (12-03: 14 of 15 were not). */
        if ($old !== null && $old !== $token) {
            $this->checkGroups();
            $bot['groups_missing'] = TelegramSenderBotGroup::query()
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('bot_status')->orWhereNotIn('bot_status', ['administrator', 'creator', 'member']))
                ->count();
        }

        /* The commands in the bot's menu. */
        try {
            $api->call('setMyCommands', ['commands' => [
                ['command' => 'start', 'description' => 'Menu / Menyu'],
                ['command' => 'help', 'description' => 'Помощь / Yordam'],
            ]]);
        } catch (BotApiError) {
            /* Only the menu button: the bot works without it. */
        }

        return $bot;
    }

    /** Where Telegram sends the bot's updates: our server, unless .env says another address. */
    public static function webhookUrl(): string
    {
        $url = config('services.telegram.sender_bot_webhook');

        return is_string($url) && $url !== '' ? $url : self::WEBHOOK;
    }

    /**
     * Points the bot's webhook at our server with the secret (no more
     * opening the setWebhook link by hand, the owner, 12-03). Null: done;
     * else Telegram's reason.
     */
    public function setWebhook(?BotApi $api = null): ?string
    {
        $api ??= $this->settings->api();

        if ($api === null) {
            return 'no bot';
        }

        try {
            $api->call('setWebhook', ['url' => self::webhookUrl(), 'secret_token' => self::SECRET]);
        } catch (BotApiError $e) {
            return $e->reason();
        }

        return null;
    }

    /**
     * The webhook as Telegram has it, for the panel; null without a bot.
     *
     * @return array{url: string, ours: bool, pending: int, error: string|null, error_at: string|null}|null
     *
     * @throws BotApiError
     */
    public function webhookInfo(): ?array
    {
        $api = $this->settings->api();

        if ($api === null) {
            return null;
        }

        $info = (array) $api->call('getWebhookInfo');
        $url = (string) ($info['url'] ?? '');
        $errorAt = (int) ($info['last_error_date'] ?? 0);

        return [
            'url' => $url,
            'ours' => $url === self::webhookUrl(),
            'pending' => (int) ($info['pending_update_count'] ?? 0),
            'error' => isset($info['last_error_message']) ? (string) $info['last_error_message'] : null,
            'error_at' => $errorAt > 0 ? date(DATE_ATOM, $errorAt) : null,
        ];
    }

    /**
     * Posts what is due for $seconds, sleeping until the next round. The
     * people's messages are not asked for here: they come by the webhook.
     *
     * @param callable(string): void $say
     *
     * @return array{copied: int}
     */
    public function run(int $seconds, callable $say): array
    {
        $totals = ['copied' => 0];
        $token = $this->settings->token();

        if ($token === null) {
            return $totals;
        }

        $api = new BotApi($token);
        $until = time() + $seconds;

        try {
            $this->retryOwed($api);
        } catch (\Throwable $e) {
            Log::error('Sender bot owed answers failed', ['error' => $e->getMessage()]);
        }

        do {
            if (! $this->settings->enabled() || $this->settings->token() !== $token) {
                break;
            }

            $totals['copied'] += $this->delivery->dispatch($api, $say);
            $this->settings->setState(['polled_at' => now()->toIso8601String(), 'ran_at' => now()->toIso8601String()]);

            /* The panel's mailing to the bot's people, between the posts (BotBroadcasts). */
            try {
                $this->broadcasts->run(BotPaymentSettings::SENDER, max(0, min(self::NAP, $until - time() - 2)));
            } catch (\Throwable $e) {
                Log::error('Sender bot mailing failed', ['error' => $e->getMessage()]);
            }

            $nap = min(self::NAP, $this->delivery->dueIn(self::NAP), $until - time() - 1);

            if ($nap >= 1) {
                sleep($nap);
            }
        } while (time() < $until - 1);

        return $totals;
    }

    /**
     * One update, as Telegram sent it to the webhook.
     *
     * @throws BotApiError
     */
    public function handleUpdate(array $update): void
    {
        $api = $this->settings->api();

        if ($api === null || ! $this->settings->enabled()) {
            return;
        }

        $this->person = null;
        $unreachable = BotApi::unreachable();
        $delivered = BotApi::delivered();

        try {
            $this->handle($api, $update);
        } finally {
            $this->owed(BotApi::unreachable() > $unreachable, BotApi::delivered() > $delivered);
        }

        $this->settings->setState(['polled_at' => now()->toIso8601String(), 'error' => null, 'error_at' => null]);
    }

    /**
     * Each minute while the bot is on: the answers owed since Telegram was
     * out of reach, once per person (BotOwedReplies; the owner, 12-21) -
     * what /start would say now, at the step they are at.
     */
    public function retryOwed(BotApi $api): int
    {
        return $this->owedReplies->retry(BotPaymentSettings::SENDER, function (TelegramBotOwedReply $owed) use ($api): bool {
            $user = TelegramSenderBotUser::query()->where('telegram_user_id', $owed->telegram_user_id)->first();

            if ($user === null || $user->status === TelegramSenderBotUser::STATUS_BLOCKED) {
                return true;
            }

            $unreachable = BotApi::unreachable();

            try {
                $this->dialog->resume($api, $user);
            } catch (BotApiError $e) {
                if (! ($e->transient && $e->getCode() === 0)) {
                    Log::info('Sender bot owed answer refused', ['user_id' => $user->telegram_user_id, 'error' => $e->reason()]);
                }
            }

            return BotApi::unreachable() === $unreachable;
        });
    }

    /** A person's own dialog got no answer at all (Telegram out of reach): one is owed; something went - none. */
    private function owed(bool $unreachable, bool $delivered): void
    {
        if ($this->person === null || $this->settings->isAdmin($this->person)) {
            return;
        }

        try {
            if ($unreachable && ! $delivered) {
                $this->owedReplies->owe(BotPaymentSettings::SENDER, $this->person, $this->person, null, 'Telegram out of reach');
            } elseif ($delivered) {
                $this->owedReplies->settle(BotPaymentSettings::SENDER, $this->person);
            }
        } catch (\Throwable $e) {
            Log::error('Sender bot owed answer not kept', ['user_id' => $this->person, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A group typed in the panel: @name, t.me link or chat id. The bot must
     * be in it to post; it is added either way and the page says so.
     *
     * @throws DomainException no_bot | not_found
     */
    public function addGroup(string $input): TelegramSenderBotGroup
    {
        $api = $this->settings->api() ?? throw new DomainException('no_bot');
        $chat = self::chatRef($input) ?? throw new DomainException('not_found');

        try {
            $info = (array) $api->call('getChat', ['chat_id' => $chat]);
        } catch (BotApiError $e) {
            throw new DomainException('not_found', previous: $e);
        }

        $group = TelegramSenderBotGroup::query()->firstOrNew(['chat_id' => (int) $info['id']]);
        $group->fill([
            'title' => mb_substr((string) ($info['title'] ?? ''), 0, 255) ?: null,
            'username' => isset($info['username']) ? (string) $info['username'] : null,
            'type' => (string) ($info['type'] ?? ''),
            'is_active' => true,
            'bot_status' => $this->standing($api, (int) $info['id']),
        ]);
        $group->invite_link = $this->inviteLink($api, $group, $info);
        $group->save();

        SenderBotHistory::add('group_added', TelegramSenderBotEvent::ACTOR_ADMIN, group: $group, data: ['title' => $group->label()]);

        return $group;
    }

    /**
     * Asks Telegram again where the bot stands in every group and what each
     * is called now.
     */
    public function checkGroups(): int
    {
        $api = $this->settings->api() ?? throw new DomainException('no_bot');
        $checked = 0;

        foreach (TelegramSenderBotGroup::query()->whereNotNull('chat_id')->get() as $group) {
            try {
                $info = (array) $api->call('getChat', ['chat_id' => $group->chat_id]);
                $group->fill([
                    'title' => mb_substr((string) ($info['title'] ?? $group->title), 0, 255) ?: $group->title,
                    'username' => isset($info['username']) ? (string) $info['username'] : null,
                    'bot_status' => $this->standing($api, $group->chat_id),
                    'last_error' => null,
                ]);
                $group->invite_link = $this->inviteLink($api, $group, $info);
            } catch (BotApiError $e) {
                $group->fill(['bot_status' => 'left', 'last_error' => mb_substr($e->reason(), 0, 500)]);
            }

            $group->save();
            $checked++;
        }

        return $checked;
    }

    private function handle(BotApi $api, array $update): void
    {
        if (isset($update['my_chat_member'])) {
            $this->membership((array) $update['my_chat_member']);

            return;
        }

        if (isset($update['callback_query'])) {
            $query = (array) $update['callback_query'];
            $data = (string) ($query['data'] ?? '');

            /* The person's dialog (page "Переписка"): which button they pressed. */
            $this->transcript->pressed($query);

            if (str_starts_with($data, 'chat:')) {
                $this->chatButton($api, $query);

                return;
            }

            if (str_starts_with($data, 'am:') || str_starts_with($data, 'a:')) {
                $this->admin->callback($api, $query);

                return;
            }

            $this->person = isset($query['from']['id']) ? (int) $query['from']['id'] : null;
            $this->dialog->callback($api, $query);

            return;
        }

        $message = (array) ($update['message'] ?? []);
        $chat = (array) ($message['chat'] ?? []);

        if (($chat['type'] ?? '') === 'private') {
            /* The person's dialog: their message first, then the bot's answer (a new one's: SenderBotDialog). */
            $this->transcript->incoming($message);

            match (true) {
                /* The admin's "Reply" to a person's message: the answer goes to them. */
                $this->chat->fromAdmin($api, $message) => null,
                $this->admin->wants($message) => $this->admin->message($api, $message),
                $this->drivers->wants($message) && ! $this->writingPost($message) => $this->drivers->handle($api, $message),
                default => (function () use ($api, $message): void {
                    $this->person = isset($message['from']['id']) ? (int) $message['from']['id'] : null;
                    $this->dialog->message($api, $message);
                })(),
            };

            return;
        }

        /* A group became a supergroup: its id changed. */
        if (isset($message['migrate_to_chat_id'], $chat['id'])) {
            TelegramSenderBotGroup::query()
                ->where('chat_id', (int) $chat['id'])
                ->update(['chat_id' => (int) $message['migrate_to_chat_id'], 'type' => 'supergroup']);
        }
    }

    /** "↩️ Ответить" / "⛔️ Заблокировать" under a person's message in the admin's chat. */
    private function chatButton(BotApi $api, array $query): void
    {
        $alert = null;

        try {
            $alert = $this->chat->callback($api, $query);
        } finally {
            try {
                $api->call('answerCallbackQuery', array_filter([
                    'callback_query_id' => (string) ($query['id'] ?? ''),
                    'text' => $alert,
                    'show_alert' => $alert !== null ? true : null,
                ], static fn ($v) => $v !== null));
            } catch (BotApiError) {
                /* An old button. */
            }
        }
    }

    /**
     * An operator in the middle of a post may forward a message to post it:
     * that is theirs, not a driver's.
     */
    private function writingPost(array $message): bool
    {
        if (preg_match('/^\/start\s+p\d+$/', trim((string) ($message['text'] ?? ''))) === 1) {
            return false;
        }

        $user = TelegramSenderBotUser::query()->where('telegram_user_id', (int) ($message['from']['id'] ?? 0))->first();

        return $user !== null
            && $user->status === TelegramSenderBotUser::STATUS_APPROVED
            && $user->step === SenderBotDialog::STEP_TEXT;
    }

    /**
     * The link people open a group by when it has no @name: the one Telegram
     * gives the bot (it is admin), or a link of its own the bot makes - never
     * the main link exported anew, which would cut off the old one. Kept as
     * it was when none can be had (the admin may have typed it).
     */
    private function inviteLink(BotApi $api, TelegramSenderBotGroup $group, array $info): ?string
    {
        if (isset($info['username'])) {
            return $group->invite_link;
        }

        if (is_string($info['invite_link'] ?? null) && $info['invite_link'] !== '') {
            return $info['invite_link'];
        }

        if ($group->invite_link !== null || ! in_array($group->bot_status, ['administrator', 'creator'], true)) {
            return $group->invite_link;
        }

        try {
            $link = (array) $api->call('createChatInviteLink', ['chat_id' => $group->chat_id, 'name' => 'Sender bot']);

            return is_string($link['invite_link'] ?? null) ? $link['invite_link'] : null;
        } catch (BotApiError) {
            return null;
        }
    }

    /**
     * The bot was added to a group, made admin, removed: the group is
     * listed (off until the admin turns it on) with where the bot stands.
     */
    private function membership(array $change): void
    {
        $chat = (array) ($change['chat'] ?? []);

        if (! isset($chat['id']) || ! in_array($chat['type'] ?? '', ['group', 'supergroup', 'channel'], true)) {
            return;
        }

        $group = TelegramSenderBotGroup::query()->firstOrNew(['chat_id' => (int) $chat['id']]);

        if (! $group->exists) {
            $group->is_active = false;
        }

        $before = $group->exists ? $group->botIsIn() : false;

        $group->fill([
            'title' => mb_substr((string) ($chat['title'] ?? ''), 0, 255) ?: $group->title,
            'username' => isset($chat['username']) ? (string) $chat['username'] : $group->username,
            'type' => (string) $chat['type'],
            'bot_status' => (string) ($change['new_chat_member']['status'] ?? $group->bot_status),
        ])->save();

        if ($before !== $group->botIsIn()) {
            SenderBotHistory::add($group->botIsIn() ? 'group_joined' : 'group_left', group: $group, data: ['title' => $group->label(), 'status' => $group->bot_status]);
        }
    }

    private function standing(BotApi $api, int $chatId): ?string
    {
        $botId = (int) ($this->settings->current()['bot']['id'] ?? 0);

        if ($botId === 0) {
            return null;
        }

        try {
            return (string) (((array) $api->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $botId]))['status'] ?? '') ?: null;
        } catch (BotApiError) {
            return 'left';
        }
    }

    /** @-name, t.me link or numeric id -> what getChat takes. */
    public static function chatRef(string $input): int|string|null
    {
        $input = trim($input);

        if (preg_match('/^-?\d{5,20}$/', $input) === 1) {
            return (int) $input;
        }

        if (preg_match('~^(?:https?://)?(?:t\.me|telegram\.me)/([A-Za-z][A-Za-z0-9_]{3,})/?$~', $input, $m) === 1) {
            return '@' . $m[1];
        }

        if (preg_match('/^@?([A-Za-z][A-Za-z0-9_]{3,})$/', $input, $m) === 1) {
            return '@' . $m[1];
        }

        return null;
    }
}
