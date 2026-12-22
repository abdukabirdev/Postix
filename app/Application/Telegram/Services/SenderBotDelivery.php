<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Support\BotApi;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotSend;
use App\Models\Telegram\TelegramSenderBotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The posts whose time has come: the person's own message is copied
 * (copyMessage - text, formatting, photo, all as written, with no "forwarded
 * from") into every group of the post. When Telegram refuses to copy it
 * (deleted, "can't be copied"), the message is sent anew from what was kept
 * of it. Then the next round is set, or the post is done and the person
 * told, with the links to the copies.
 *
 * With the watermark on (SenderBotWatermark) the copy is sent anew from what
 * was kept, with the author and our channel added under the text and the
 * coloured buttons; when Telegram does not take that one, the plain copy.
 *
 * Also: the quiet hours put the rounds off, and the copies a person or the
 * admin asked to take back are deleted from the groups here.
 *
 * A cargo request from the channel goes while the CRM says it is actual
 * (SenderBotCrm, the owner, 12-10): asked before each round, it goes again
 * and again; once it is not, it stops and its copies stay.
 */
final class SenderBotDelivery
{
    /** Between two groups, seconds (the owner, 12-02: 1 s each). */
    private const PAUSE = 1.0;

    /**
     * Between two copies into the same group, seconds: Telegram lets a bot
     * write 20 messages a minute into one group. With many people posting
     * at once and few groups, the copies would hit that wall (429).
     */
    private const GROUP_GAP = 3.1;

    /** The longest Telegram may ask us to wait before one copy is tried again, seconds. */
    private const MAX_RETRY_AFTER = 60;

    /** Tries of one copy while Telegram says "wait" (429). */
    private const TRIES = 3;

    /**
     * No connection to Telegram at all: a copy, or the deletion of a
     * request's copies, is put off a minute, this many times at most (the
     * owner, 12-11).
     */
    private const NETWORK_TRIES = 3;

    /** Deleting copies in one look takes no more than this (one post at least), seconds: the due rounds wait meanwhile. */
    private const DELETE_BUDGET = 20;

    /** What Telegram says when the person's message itself cannot be copied. */
    private const NOT_COPYABLE = '/can.?t be copied|to copy not found|message not found|MESSAGE_ID_INVALID|protected/i';

    /**
     * What Telegram says about the group, not the message: sending the
     * plain copy after it would only fail the same way.
     */
    private const GROUP_REFUSES = '/chat not found|kicked|not a member|not enough rights|have no rights|CHAT_WRITE_FORBIDDEN|CHAT_RESTRICTED|need administrator|rights to send|TOPIC_CLOSED|bot was blocked|deactivated|upgraded to a supergroup/i';

    /** When this process last wrote into each group (chat id => microtime). */
    private array $lastAt = [];

    private float $groupGap;

    private float $pause;

    public function __construct(
        private readonly SenderBotDialog $dialog,
        private readonly SenderBotSettings $settings,
        private readonly SenderBotPosts $posts,
        private readonly SenderBotCards $cards,
        private readonly SenderBotWatermark $watermark,
        private readonly SenderBotCargo $cargo,
        private readonly SenderBotCrm $crm,
    ) {
        $this->groupGap = (float) config('services.telegram.sender_bot_group_gap', self::GROUP_GAP);
        $this->pause = (float) config('services.telegram.sender_bot_pause', self::PAUSE);
    }

    /**
     * Seconds until the nearest round, at most $cap (no post: $cap).
     */
    public function dueIn(int $cap): int
    {
        $times = array_filter([
            /* Copies to delete (a deletion put off for the network waits its minute). */
            TelegramSenderBotPost::query()->whereNotNull('delete_asked_at')->whereNull('copies_deleted_at')->min('delete_asked_at'),
            TelegramSenderBotSend::query()->whereNotNull('retry_at')->min('retry_at'),
            TelegramSenderBotPost::query()->where('status', TelegramSenderBotPost::STATUS_ACTIVE)->min('next_at'),
        ]);

        if ($times === []) {
            return $cap;
        }

        $next = min(array_map(static fn ($at) => Carbon::parse($at)->getTimestamp(), $times));

        return max(1, min($cap, $next - now()->getTimestamp()));
    }

    /**
     * @param callable(string): void $say
     *
     * @return int copies that got there
     */
    public function dispatch(BotApi $api, callable $say): int
    {
        /* Cargo requests the CRM no longer calls actual: their copies are deleted right below. */
        $this->crm->sweep($say);

        $this->deletions($api, $say);

        if (($expired = $this->cargo->expire()) > 0) {
            $say("{$expired} cargo request(s) paused for a day stopped");
        }

        /* Copies put off a minute because Telegram could not be reached. */
        $copied = $this->retries($api, $say);

        if ($this->holdForQuiet($say)) {
            return $copied;
        }

        $due = TelegramSenderBotPost::query()
            ->with('user')
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->where('next_at', '<=', now())
            ->orderBy('next_at')
            ->limit(20)
            ->get();

        foreach ($due as $post) {
            $copied += $this->round($api, $post, $say);
        }

        return $copied;
    }

    /**
     * In the quiet hours every round due before their end is put off till
     * then (the person sees the right time in the bot).
     */
    private function holdForQuiet(callable $say): bool
    {
        $until = $this->settings->quietUntil();

        if ($until === null) {
            return false;
        }

        $moved = TelegramSenderBotPost::query()
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->where('next_at', '<', $until)
            ->update(['next_at' => $until]);

        if ($moved > 0) {
            $say("quiet hours: {$moved} post(s) put off till " . $until->format('H:i'));
        }

        return true;
    }

    private function round(BotApi $api, TelegramSenderBotPost $post, callable $say): int
    {
        $endless = SenderBotCrm::endless($post);

        /* Before a cargo request goes, the CRM is asked: only an actual one goes. */
        if ($endless && ! $this->actualInCrm($post, $say)) {
            return 0;
        }

        if ($post->user !== null && ! $post->isRelay() && $this->posts->dayFull($post->user)) {
            $this->putOffTillTomorrow($api, $post, $say);

            return 0;
        }

        $round = $post->sent_times + 1;

        /* Taken by this process: a second one (or a stop pressed meanwhile) finds it changed. */
        $taken = TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->where('sent_times', $post->sent_times)
            ->update(['sent_times' => $round]);

        if ($taken === 0) {
            return 0;
        }

        $post->sent_times = $round;
        $groups = $this->posts->groups($post->chosenGroups());

        if ($groups->isEmpty()) {
            $this->finish($post, TelegramSenderBotPost::STATUS_FAILED, 'no_groups', $round - 1);
            SenderBotHistory::add('post_failed', post: $post, data: ['error' => 'no_groups']);

            if ($post->user !== null) {
                $this->dialog->tell($api, $post->user, 'failed_no_groups', ['id' => $post->id]);
            }

            $say("post #{$post->id}: no group is on");

            return 0;
        }

        $copied = 0;
        $errors = [];

        foreach ($groups as $i => $group) {
            if ($i > 0) {
                usleep((int) ($this->pause * 1_000_000));
            }

            $error = $this->copy($api, $post, $group, $round);

            if ($error === null) {
                $copied++;
            } else {
                $errors[] = $group->label() . ': ' . $error;
            }
        }

        $say(sprintf('post #%d round %d/%s: %d of %d groups', $post->id, $round, $endless ? 'until the CRM says no' : $post->times, $copied, $groups->count()));
        $this->crm->recordRound($post, $round, $groups->count(), $copied);
        SenderBotHistory::add('round', post: $post, data: array_filter([
            'round' => $round,
            'times' => $endless ? '∞' : $post->times,
            'ok' => $copied,
            'groups' => $groups->count(),
            'errors' => $errors === [] ? null : array_slice($errors, 0, 5),
        ], static fn ($v) => $v !== null));

        /* The very first round got nowhere: the message itself is the trouble (deleted, too big...). Not when the copies only wait for the network. */
        $waiting = TelegramSenderBotSend::query()->where('sender_bot_post_id', $post->id)->where('round', $round)->whereNotNull('retry_at')->count();

        if ($copied === 0 && $round === 1 && $waiting === 0) {
            $this->finish($post, TelegramSenderBotPost::STATUS_FAILED, $errors[0] ?? null, 0);
            SenderBotHistory::add('post_failed', post: $post, data: ['error' => $errors[0] ?? null]);

            if ($post->user !== null) {
                $this->dialog->tell($api, $post->user, 'failed', ['id' => $post->id, 'error' => $errors[0] ?? '']);
            }

            return 0;
        }

        $post->last_error = $errors === [] ? null : mb_substr(implode(' | ', $errors), 0, 500);

        if (! $endless && $round >= $post->times) {
            $this->finish($post, TelegramSenderBotPost::STATUS_DONE, $post->last_error, $round);
            SenderBotHistory::add('post_done', post: $post, data: ['times' => $post->times, 'groups' => $groups->count()]);
            $this->tellDone($api, $post, $groups->count());

            if ($post->isRelay()) {
                $this->cargo->finished($post);
            }

            return $copied;
        }

        /* A request under the CRM goes rarer the more it went. */
        $interval = $endless ? SenderBotCrm::pauseAfter($post, $round) : max(1, $post->interval_minutes);

        /* From the time the round was due, so the pauses do not creep; never in the past. */
        $next = ($post->next_at ?? now())->copy()->addMinutes($interval);

        if ($next->lte(now())) {
            $next = now()->addMinutes($interval);
        }

        $changes = ['next_at' => $next, 'last_error' => $post->last_error];

        /* Endless: `times` kept one ahead, so whatever counts the rounds left sees one more. */
        if ($endless && $round >= $post->times) {
            $changes['times'] = $round + 1;
        }

        /* Kept on the post: the cards and the panel show the pause it goes with now. */
        if ($endless && $post->interval_minutes !== $interval) {
            $changes['interval_minutes'] = $interval;
        }

        TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->update($changes);

        return $copied;
    }

    /**
     * A cargo request under the CRM, right before its round: actual - it
     * goes; not - it is stopped; the CRM fails - it goes as before the CRM
     * while it may (SenderBotCrm::goesWithoutCrm); otherwise the round
     * waits a few minutes.
     */
    private function actualInCrm(TelegramSenderBotPost $post, callable $say): bool
    {
        $verdict = $this->crm->beforeRound($post);

        if ($verdict === SenderBotCrm::ACTUAL) {
            return true;
        }

        if ($verdict === SenderBotCrm::OFF) {
            $this->crm->takeOut((string) $post->relay_ref, $say);

            return false;
        }

        if ($verdict === SenderBotCrm::DOWN && SenderBotCrm::goesWithoutCrm($post)) {
            Log::info('Sender bot: the CRM fails, a cargo round goes without it', ['post' => $post->id, 'ref' => $post->relay_ref, 'round' => $post->sent_times + 1]);
            $say(sprintf('post #%d: the CRM fails, %s goes as before the CRM (round %d)', $post->id, $post->relay_ref, $post->sent_times + 1));

            return true;
        }

        TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->where('sent_times', $post->sent_times)
            ->update(['next_at' => now()->addMinutes(SenderBotCrm::RETRY_MINUTES)]);

        $say(sprintf('post #%d: the CRM did not say if %s is actual, tried again in %d min', $post->id, $post->relay_ref, SenderBotCrm::RETRY_MINUTES));

        return false;
    }

    /**
     * The person sent their rounds of the day (SenderBotPosts::roundsToday):
     * the rest of this post goes tomorrow (the quiet hours may put it off
     * further), and the person is told.
     */
    private function putOffTillTomorrow(BotApi $api, TelegramSenderBotPost $post, callable $say): void
    {
        $tomorrow = SenderBotPosts::dayStart()->addDay();

        $moved = TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->where('status', TelegramSenderBotPost::STATUS_ACTIVE)
            ->where('sent_times', $post->sent_times)
            ->update(['next_at' => $tomorrow]);

        if ($moved === 0) {
            return;
        }

        $max = $this->posts->limitsOf($post->user)['per_day'];

        SenderBotHistory::add('post_day_full', post: $post, data: ['max' => $max, 'left' => $post->times - $post->sent_times]);
        $this->dialog->tell($api, $post->user, 'day_full', [
            'id' => $post->id,
            'max' => $max,
            'left' => $post->times - $post->sent_times,
            'time' => $tomorrow->format('d.m H:i'),
        ]);
        $say("post #{$post->id}: the person's {$max} rounds of today are out, the rest goes tomorrow");
    }

    /**
     * The post is done: the person gets the links to the copies of the last
     * round, with Repeat and Delete from the groups under them.
     */
    private function tellDone(BotApi $api, TelegramSenderBotPost $post, int $groups): void
    {
        $user = $post->user;

        if ($user === null) {
            return;
        }

        $locale = $user->locale();
        $post = $post->fresh(['user']) ?? $post;
        $links = $this->cards->copyLinks($post);

        $text = __('sender_bot.done', ['id' => $post->id, 'times' => $post->times, 'groups' => $groups], $locale);

        if ($links !== '') {
            $text = SenderBotCards::e($text) . "\n\n" . __('sender_bot.done_links', [], $locale) . "\n" . $links;
        } else {
            $text = SenderBotCards::e($text);
        }

        $rows = [[['text' => __('sender_bot.btn_again', [], $locale), 'callback_data' => 'p:again:' . $post->id]]];

        if ($post->deletableCopies()->exists()) {
            $rows[0][] = ['text' => __('sender_bot.btn_delete', [], $locale), 'callback_data' => 'p:del:' . $post->id];
        }

        $this->quietly(fn () => $api->call('sendMessage', [
            'chat_id' => $user->telegram_user_id,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $rows],
        ]));
    }

    /**
     * @param TelegramSenderBotSend|null $again the copy put off for the network, tried now
     *
     * @return string|null why the copy did not get there
     */
    private function copy(BotApi $api, TelegramSenderBotPost $post, TelegramSenderBotGroup $group, int $round, ?TelegramSenderBotSend $again = null): ?string
    {
        $this->waitForGroup($group->chat_id);

        [$messageId, $error] = $this->send($api, $post, $group);

        /* The group became a supergroup: its new id, and the copy once more. */
        if ($error?->migrateTo !== null) {
            Log::info('Sender bot: a group became a supergroup', ['group' => $group->id, 'from' => $group->chat_id, 'to' => $error->migrateTo]);
            $group->forceFill(['chat_id' => $error->migrateTo, 'type' => 'supergroup'])->save();
            [$messageId, $error] = $this->send($api, $post, $group);
        }

        $this->lastAt[$group->chat_id] = microtime(true);

        if ($error !== null && ($error->getCode() === 403 || str_contains(mb_strtolower($error->getMessage()), 'chat not found'))) {
            $group->bot_status = str_contains(mb_strtolower($error->getMessage()), 'kicked') ? 'kicked' : 'left';
        }

        $reason = $error?->reason();

        /* No connection to Telegram at all: this copy is tried again in a minute, up to 3 times (the owner, 12-11). */
        $tries = $again?->tries ?? 0;
        $later = $error !== null && self::notConnected($error) && $tries < self::NETWORK_TRIES;

        $values = [
            'message_id' => $messageId ?: null,
            'error' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'retry_at' => $later ? now()->addMinute() : null,
            'tries' => $later ? $tries + 1 : $tries,
        ];

        if ($again !== null) {
            $again->forceFill($values)->save();
        } else {
            TelegramSenderBotSend::query()->create([
                'sender_bot_post_id' => $post->id,
                'sender_bot_group_id' => $group->id,
                'round' => $round,
                ...$values,
            ]);
        }

        $group->forceFill($reason === null
            ? ['last_sent_at' => now(), 'last_error' => null]
            : ['last_error' => mb_substr($reason, 0, 500)])->save();

        return $reason;
    }

    /**
     * Holds the copy until the group's last one is GROUP_GAP old (this
     * process only: there is never a second one, the command holds a lock).
     */
    private function waitForGroup(int $chatId): void
    {
        $wait = $this->groupGap - (microtime(true) - ($this->lastAt[$chatId] ?? 0.0));

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
    }

    /**
     * The copy itself: with the watermark when it is on, else (or when
     * Telegram refuses the watermarked one for the message's sake) the
     * person's own message copied.
     *
     * @return array{0: int|null, 1: BotApiError|null}
     */
    private function send(BotApi $api, TelegramSenderBotPost $post, TelegramSenderBotGroup $group): array
    {
        /* Every link to our site says which post and which group it was opened from: the panel counts the visits. */
        /* A channel request queued while the manager's name was a link: the name goes plain (the owner, 12-03). */
        /* Since 12-07 no link at all in a request's text, the queued ones too: buttons only. */
        $tag = static fn (?array $value): ?array => SenderBotLinks::tag(
            $post->isRelay() ? SenderBotRelay::withoutLinks(SenderBotRelay::unlinkName($value, $post->author_name)) : $value,
            $post->id,
            $group->id,
        );
        $button = $tag($this->watermark->markup($post));
        $marked = $tag($this->watermark->payload($post));
        $plain = is_array($post->payload) ? $tag($post->payload) : null;
        $messageId = null;
        $error = null;

        if ($marked !== null) {
            [$messageId, $error] = $this->attempt(fn () => self::sendPayload($api, $group->chat_id, $marked, $button));

            /*
             * Telegram did not take the watermark (the mention, a link...):
             * the plain copy below. Not when it refuses the group itself.
             */
            if ($error !== null && $error->getCode() === 400 && preg_match(self::GROUP_REFUSES, $error->getMessage()) !== 1) {
                Log::info('Sender bot: a copy with the watermark was refused, sent plain', ['post' => $post->id, 'error' => $error->getMessage()]);
                $button = $tag($this->watermark->contactButton($post));
                $marked = null;
            }
        }

        /* A request from the channel: the bot is not in the channel, it can only send the kept text. */
        if ($marked === null && $post->isRelay() && $plain !== null) {
            return $this->attempt(fn () => self::sendPayload($api, $group->chat_id, $plain, $button));
        }

        if ($marked === null) {
            [$messageId, $error] = $this->attempt(fn () => $api->call('copyMessage', array_filter([
                'chat_id' => $group->chat_id,
                'from_chat_id' => $post->source_chat_id,
                'message_id' => $post->source_message_id,
                'reply_markup' => $button,
            ], static fn ($v) => $v !== null)));

            /* The person's own message would not copy: sent anew from what was kept of it. */
            if ($error !== null && $plain !== null && preg_match(self::NOT_COPYABLE, $error->getMessage()) === 1) {
                [$messageId, $retry] = $this->attempt(fn () => self::sendPayload($api, $group->chat_id, $plain, $button));
                $error = $retry;
            }
        }

        return [$messageId, $error];
    }

    /**
     * One call, tried again while Telegram asks to wait a little.
     *
     * @return array{0: int|null, 1: BotApiError|null} the message id, or why not
     */
    private function attempt(callable $call): array
    {
        for ($try = 1; ; $try++) {
            try {
                return [(int) (((array) $call())['message_id'] ?? 0) ?: null, null];
            } catch (BotApiError $e) {
                if ($try < self::TRIES && $e->getCode() === 429 && $e->retryAfter <= self::MAX_RETRY_AFTER) {
                    sleep(max(1, $e->retryAfter));

                    continue;
                }

                return [null, $e];
            }
        }
    }

    /**
     * No connection to Telegram at all (cURL 6/7; prod 12-11: "Connection
     * refused" for whole minutes): nothing went, so trying again cannot
     * post twice - unlike a timeout, after which the message may be there.
     */
    private static function notConnected(BotApiError $e): bool
    {
        return $e->transient && $e->getCode() === 0 && preg_match('/cURL error (6|7):/', $e->getMessage()) === 1;
    }

    /**
     * The message sent anew from what was kept of it: the text with its
     * formatting, or the file with its caption.
     */
    public static function sendPayload(BotApi $api, int $chatId, array $payload, ?array $markup = null): mixed
    {
        $kind = (string) ($payload['kind'] ?? 'text');

        if ($kind === 'text') {
            return $api->call('sendMessage', array_filter([
                'chat_id' => $chatId,
                'text' => (string) ($payload['text'] ?? ''),
                'entities' => $payload['entities'] ?? null,
                /* No link cards under a post, the text alone (the owner, 12-02). */
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $markup,
            ], static fn ($v) => $v !== null && $v !== []));
        }

        $method = [
            'photo' => 'sendPhoto',
            'video' => 'sendVideo',
            'document' => 'sendDocument',
            'animation' => 'sendAnimation',
            'audio' => 'sendAudio',
            'voice' => 'sendVoice',
        ][$kind] ?? throw new BotApiError('Bad Request: nothing kept to send', 400);

        return $api->call($method, array_filter([
            'chat_id' => $chatId,
            $kind => (string) ($payload['file_id'] ?? ''),
            'caption' => $payload['caption'] ?? null,
            'caption_entities' => $payload['caption_entities'] ?? null,
            'reply_markup' => $markup,
        ], static fn ($v) => $v !== null && $v !== [] && $v !== ''));
    }

    /**
     * The copies someone asked to take back: deleted from the groups (the
     * ones Telegram lets a bot delete), and the author told.
     */
    private function deletions(BotApi $api, callable $say): void
    {
        $asked = TelegramSenderBotPost::query()
            ->with('user')
            ->whereNotNull('delete_asked_at')
            ->where('delete_asked_at', '<=', now())
            ->whereNull('copies_deleted_at')
            ->orderBy('delete_asked_at')
            ->limit(5)
            ->get();

        $started = microtime(true);

        foreach ($asked as $i => $post) {
            /* Many cargo requests taken out at once: the due rounds go in between (prod 12-11: they were 5 min late). */
            if ($i > 0 && microtime(true) - $started > self::DELETE_BUDGET) {
                break;
            }

            $deleted = 0;
            $failed = 0;

            /* A cargo request has many copies (every hour while it is actual): by the hundred. */
            if ($post->isRelay()) {
                $network = $this->deleteInBulk($api, $post);

                /* Telegram could not be reached: the rest are tried again in a minute, up to 3 times (the owner, 12-11). */
                if ($network > 0 && $post->delete_tries < self::NETWORK_TRIES) {
                    TelegramSenderBotPost::query()->whereKey($post->id)->update([
                        'delete_asked_at' => now()->addMinute(),
                        'delete_tries' => $post->delete_tries + 1,
                    ]);
                    $say("post #{$post->id}: {$network} copies not deleted, no connection to Telegram - again in a minute");

                    continue;
                }

                /* What all the tries came to. */
                $deleted = $post->sends()->whereNotNull('deleted_at')->count();
                $failed = $post->sends()->whereNotNull('message_id')->whereNull('deleted_at')->count();
            }

            foreach ($post->isRelay() ? [] : $post->deletableCopies()->with('group')->orderBy('id')->get() as $i => $send) {
                if ($i > 0) {
                    usleep((int) ($this->pause * 1_000_000));
                }

                try {
                    $api->call('deleteMessage', ['chat_id' => $send->group?->chat_id ?? 0, 'message_id' => $send->message_id]);
                    $gone = true;
                } catch (BotApiError $e) {
                    /* Already deleted by someone: gone all the same. */
                    $gone = str_contains(mb_strtolower($e->getMessage()), 'not found');
                }

                if ($gone) {
                    $send->forceFill(['deleted_at' => now()])->save();
                    $deleted++;
                } else {
                    $failed++;
                }
            }

            TelegramSenderBotPost::query()->whereKey($post->id)->update(['copies_deleted_at' => now()]);

            $actor = $post->delete_asked_by === TelegramSenderBotEvent::ACTOR_ADMIN ? TelegramSenderBotEvent::ACTOR_ADMIN : TelegramSenderBotEvent::ACTOR_USER;
            SenderBotHistory::add('copies_deleted', $actor, post: $post, data: ['deleted' => $deleted, 'failed' => $failed]);
            $say("post #{$post->id}: {$deleted} copies deleted, {$failed} not");

            if ($post->user instanceof TelegramSenderBotUser) {
                $this->dialog->tell($api, $post->user, $actor === TelegramSenderBotEvent::ACTOR_ADMIN && ! $this->settings->isAdmin($post->user->telegram_user_id) ? 'deleted_by_admin' : 'deleted_done', [
                    'id' => $post->id,
                    'deleted' => $deleted,
                    'failed' => $failed,
                ]);
            }
        }
    }

    /**
     * Every copy of a cargo request still in the groups, deleted by up to
     * 100 a call (deleteMessages) for each group. The ones Telegram lets a
     * bot delete (younger than 48 h): one by one when the lot is refused;
     * the older ones are tried once, in the lot.
     *
     * @return int copies left because Telegram could not be reached
     */
    private function deleteInBulk(BotApi $api, TelegramSenderBotPost $post): int
    {
        $since = now()->subHours(TelegramSenderBotPost::DELETE_HOURS);
        $network = 0;
        $calls = 0;

        $copies = $post->sends()
            ->with('group')
            ->whereNotNull('message_id')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        foreach ($copies->groupBy('sender_bot_group_id') as $sends) {
            $chatId = (int) ($sends->first()->group?->chat_id ?? 0);
            [$fresh, $old] = $sends->partition(fn (TelegramSenderBotSend $send) => $send->created_at === null || $send->created_at->gte($since));

            foreach ([[$fresh, true], [$old, false]] as [$part, $oneByOne]) {
                foreach ($part->chunk(100) as $chunk) {
                    if ($calls++ > 0) {
                        usleep((int) ($this->pause * 1_000_000));
                    }

                    $error = $this->deleteLot($api, $chatId, $chunk->pluck('message_id')->values()->all());

                    if ($error === null) {
                        TelegramSenderBotSend::query()->whereKey($chunk->pluck('id')->all())->update(['deleted_at' => now()]);

                        continue;
                    }

                    if (self::notConnected($error)) {
                        $network += $chunk->count();

                        continue;
                    }

                    /* The group or the network, not the messages: one by one would fail the same way. */
                    if (! $oneByOne || $error->transient || preg_match(self::GROUP_REFUSES, $error->getMessage()) === 1) {
                        Log::info('Sender bot: copies of a cargo request were not deleted', [
                            'post' => $post->id,
                            'ref' => $post->relay_ref,
                            'group' => $sends->first()->group?->label(),
                            'copies' => $chunk->count(),
                            'older_than_48h' => ! $oneByOne,
                            'error' => $error->getMessage(),
                        ]);

                        continue;
                    }

                    foreach ($chunk as $send) {
                        usleep((int) ($this->pause * 1_000_000));

                        try {
                            $api->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $send->message_id]);
                            $gone = true;
                        } catch (BotApiError $e) {
                            $gone = str_contains(mb_strtolower($e->getMessage()), 'not found');
                        }

                        if ($gone) {
                            $send->forceFill(['deleted_at' => now()])->save();
                        }
                    }
                }
            }
        }

        return $network;
    }

    /**
     * One deleteMessages, tried again while Telegram asks to wait (429).
     *
     * @param list<int> $messageIds
     *
     * @return BotApiError|null why the lot was not deleted
     */
    private function deleteLot(BotApi $api, int $chatId, array $messageIds): ?BotApiError
    {
        for ($try = 1; ; $try++) {
            try {
                $api->call('deleteMessages', ['chat_id' => $chatId, 'message_ids' => $messageIds]);

                return null;
            } catch (BotApiError $e) {
                if ($try < self::TRIES && $e->getCode() === 429 && $e->retryAfter <= self::MAX_RETRY_AFTER) {
                    sleep(max(1, $e->retryAfter));

                    continue;
                }

                return $e;
            }
        }
    }

    /**
     * The copies put off a minute because Telegram could not be reached:
     * each tried again into its group (not when its post was stopped,
     * paused or is being taken back, or the group is off meanwhile).
     *
     * @return int copies that got there
     */
    private function retries(BotApi $api, callable $say): int
    {
        $due = TelegramSenderBotSend::query()
            ->with(['post', 'group'])
            ->whereNotNull('retry_at')
            ->where('retry_at', '<=', now())
            ->orderBy('retry_at')
            ->limit(50)
            ->get();

        $copied = 0;

        foreach ($due as $i => $send) {
            $post = $send->post;
            $group = $send->group;

            if ($post === null || $group === null || ! $group->is_active || $post->delete_asked_at !== null
                || ! in_array($post->status, [TelegramSenderBotPost::STATUS_ACTIVE, TelegramSenderBotPost::STATUS_DONE], true)) {
                $send->forceFill(['retry_at' => null])->save();

                continue;
            }

            if ($i > 0) {
                usleep((int) ($this->pause * 1_000_000));
            }

            $error = $this->copy($api, $post, $group, $send->round, $send);

            if ($error === null) {
                $copied++;
                $this->crm->copyRetried($post, $send->round);
            }

            $say(sprintf('post #%d round %d into "%s", try %d after no connection: %s', $post->id, $send->round, $group->label(), $send->tries + 1, $error ?? 'went'));
        }

        return $copied;
    }

    private function finish(TelegramSenderBotPost $post, string $status, ?string $error, int $sent): void
    {
        TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->update([
                'status' => $status,
                'sent_times' => $sent,
                'last_error' => $error !== null ? mb_substr($error, 0, 500) : null,
                'next_at' => null,
                'finished_at' => now(),
            ]);
    }

    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            Log::info('Sender bot: a call that may fail did', ['error' => $e->getMessage()]);
        }
    }
}
