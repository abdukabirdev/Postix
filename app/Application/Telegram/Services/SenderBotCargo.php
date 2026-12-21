<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use App\Application\Telegram\Support\BotApi;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotRelayAuthor;
use App\Models\Telegram\TelegramSenderBotUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The sender bot and our people (the owner, 12-02):
 *
 * - one of ours (operation_users by Telegram id or @username, or a manager
 *   whose cargo requests come from the channel) who presses Start is let in
 *   at once, the admin is only told;
 * - "📦 Мои грузы": their cargo requests from the channel, each with
 *   Pause / Now / Stop and "4 times in 4 hours" (send it again, or more);
 *   "stop them all" and "do not post my cargo" (a new one waits paused
 *   until they start it);
 * - a new cargo request of theirs and a finished one come to them in the
 *   bot with the same buttons, so they can stop it before it goes on.
 *
 * Whose request it is: the manager of the request (author_telegram_id,
 * author_operation_user_id, the @username of author_url) against the
 * person in the bot (their Telegram id, operation_user_id, @username).
 */
final class SenderBotCargo
{
    /** Cargo requests shown in "My cargo" at once. */
    public const LIST = 10;

    /** A finished request is still shown (to send it again) for this, hours. */
    public const SHOW_HOURS = 24;

    /** A request left paused this long is stopped, hours. */
    public const PAUSED_HOURS = 24;

    public function __construct(
        private readonly SenderBotSettings $settings,
        private readonly SenderBotPosts $posts,
        private readonly SenderBotCards $cards,
    ) {}

    /** Our person behind this Telegram user: by the id, else by the @username. */
    public function operatorOf(int $telegramId, ?string $username): ?OperationUser
    {
        $found = OperationUser::query()->where('telegram_id', $telegramId)->first();

        if ($found !== null) {
            return $found;
        }

        $username = mb_strtolower(ltrim(trim((string) $username), '@'));

        if ($username === '') {
            return null;
        }

        return OperationUser::query()
            ->whereRaw('LOWER(telegram_username) IN (?, ?)', [$username, '@' . $username])
            ->orderBy('id')
            ->first();
    }

    /** A manager of the channel's requests behind this Telegram user, if any. */
    public function relayAuthorOf(int $telegramId, ?string $username): ?TelegramSenderBotRelayAuthor
    {
        $username = mb_strtolower(ltrim(trim((string) $username), '@'));

        return TelegramSenderBotRelayAuthor::query()
            ->where(function (Builder $q) use ($telegramId, $username) {
                $q->where('telegram_user_id', $telegramId);

                if ($username !== '') {
                    $q->orWhereRaw('LOWER(username) = ?', [$username]);
                }
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * Ties the person to our base, and lets one of ours in: a new or
     * waiting one is approved without the admin (one the admin turned away
     * or blocked stays so).
     *
     * @return bool let in just now
     */
    public function sync(TelegramSenderBotUser $user): bool
    {
        $operator = $this->operatorOf((int) $user->telegram_user_id, $user->username);

        if ($operator !== null && $user->operation_user_id !== $operator->id) {
            $user->operation_user_id = $operator->id;
        }

        /* Put on the payment by hand in the panel (12-21): pays like anyone, one of ours too. */
        $waiting = ! $user->on_payment && in_array($user->status, [TelegramSenderBotUser::STATUS_NEW, TelegramSenderBotUser::STATUS_PENDING], true);
        $author = $waiting && $operator === null ? $this->relayAuthorOf((int) $user->telegram_user_id, $user->username) : null;
        $letIn = $waiting && ($operator !== null || $author !== null);

        if ($letIn) {
            $user->fill([
                'status' => TelegramSenderBotUser::STATUS_APPROVED,
                'decided_at' => now(),
                'requested_at' => $user->requested_at ?? now(),
                'language' => $user->language ?? ($operator?->messageLanguage() ?? 'ru'),
                'step' => null,
                'draft' => null,
            ]);
        }

        if ($user->isDirty()) {
            $user->save();
        }

        if ($letIn) {
            SenderBotHistory::add('approved_auto', TelegramSenderBotEvent::ACTOR_SYSTEM, $user, data: array_filter([
                'base' => $operator?->name ?? $author?->name ?? $author?->phone,
                'kind' => $operator !== null ? 'operator' : 'author',
            ], static fn ($v) => $v !== null));
        }

        return $letIn;
    }

    /** Our person in the bot, or one with cargo requests of their own: "My cargo" is for them. */
    public function hasCargo(TelegramSenderBotUser $user): bool
    {
        return $user->operation_user_id !== null || $this->query($user)->exists();
    }

    /**
     * The person's own cargo requests from the channel.
     *
     * @return Builder<TelegramSenderBotPost>
     */
    public function query(TelegramSenderBotUser $user): Builder
    {
        $username = mb_strtolower(ltrim(trim((string) $user->username), '@'));

        return TelegramSenderBotPost::query()
            ->whereNotNull('relay_ref')
            ->where(function (Builder $q) use ($user, $username) {
                $q->where('author_telegram_id', (int) $user->telegram_user_id);

                if ($user->operation_user_id !== null) {
                    $q->orWhere('author_operation_user_id', $user->operation_user_id);
                }

                if ($username !== '') {
                    $q->orWhereRaw('LOWER(author_url) = ?', ['https://t.me/' . $username]);
                }
            });
    }

    public function owns(TelegramSenderBotUser $user, TelegramSenderBotPost $post): bool
    {
        return $post->isRelay() && $this->query($user)->whereKey($post->id)->exists();
    }

    /**
     * The people in the bot a cargo request belongs to (let in ones).
     *
     * @return Collection<int, TelegramSenderBotUser>
     */
    public function ownersOf(?int $telegramId, ?int $operationUserId, ?string $url): Collection
    {
        $username = $url !== null && preg_match('~^https://t\.me/([A-Za-z0-9_]+)$~', $url, $m) === 1 ? mb_strtolower($m[1]) : '';

        if ($telegramId === null && $operationUserId === null && $username === '') {
            return new Collection();
        }

        return TelegramSenderBotUser::query()
            ->where('status', TelegramSenderBotUser::STATUS_APPROVED)
            ->where(function (Builder $q) use ($telegramId, $operationUserId, $username) {
                $q->whereRaw('1 = 0');

                if ($telegramId !== null) {
                    $q->orWhere('telegram_user_id', $telegramId);
                }

                if ($operationUserId !== null) {
                    $q->orWhere('operation_user_id', $operationUserId);
                }

                if ($username !== '') {
                    $q->orWhereRaw('LOWER(username) = ?', [$username]);
                }
            })
            ->get();
    }

    /**
     * @return Collection<int, TelegramSenderBotUser>
     */
    public function ownersOfPost(TelegramSenderBotPost $post): Collection
    {
        return $this->ownersOf($post->author_telegram_id, $post->author_operation_user_id, $post->author_url);
    }

    /**
     * "4 times in the next 4 hours": the request goes now and then the
     * rest of the times the set pause apart - more rounds for a running
     * one, a finished one opened again.
     */
    public function quick(TelegramSenderBotPost $post, string $actor = TelegramSenderBotEvent::ACTOR_USER): bool
    {
        ['quick_times' => $times, 'quick_interval' => $interval] = SenderBotRelay::options();

        if (! $post->isRelay() || $post->status === TelegramSenderBotPost::STATUS_FAILED) {
            return false;
        }

        $done = TelegramSenderBotPost::query()
            ->whereKey($post->id)
            ->where('status', '!=', TelegramSenderBotPost::STATUS_FAILED)
            ->update([
                'status' => TelegramSenderBotPost::STATUS_ACTIVE,
                'times' => DB::raw('sent_times + ' . $times),
                'interval_minutes' => $interval,
                'next_at' => now(),
                'paused_at' => null,
                'finished_at' => null,
                'stopped_by' => null,
            ]);

        if ($done > 0) {
            SenderBotHistory::add('cargo_quick', $actor, post: $post, data: ['times' => $times, 'interval' => $interval]);
        }

        return $done > 0;
    }

    /**
     * Every running or paused cargo request of the person stopped.
     *
     * @return int how many
     */
    public function stopAll(TelegramSenderBotUser $user): int
    {
        $stopped = 0;

        foreach ($this->query($user)->whereIn('status', TelegramSenderBotPost::OPEN)->get() as $post) {
            $stopped += $this->posts->stop($post, TelegramSenderBotEvent::ACTOR_USER) ? 1 : 0;
        }

        if ($stopped > 0) {
            SenderBotHistory::add('cargo_stopped_all', TelegramSenderBotEvent::ACTOR_USER, $user, data: ['count' => $stopped]);
        }

        return $stopped;
    }

    /** "Do not post my cargo": a new request of theirs waits paused until they start it. */
    public function setOff(TelegramSenderBotUser $user, bool $off): void
    {
        $user->forceFill(['cargo_off' => $off])->save();

        SenderBotHistory::add($off ? 'cargo_off' : 'cargo_on', TelegramSenderBotEvent::ACTOR_USER, $user);
    }

    /**
     * Requests left paused for a day are stopped: old cargo is not sent
     * any more.
     *
     * @return int how many
     */
    public function expire(): int
    {
        $stopped = 0;

        $old = TelegramSenderBotPost::query()
            ->whereNotNull('relay_ref')
            ->where('status', TelegramSenderBotPost::STATUS_PAUSED)
            ->where('paused_at', '<', now()->subHours(self::PAUSED_HOURS))
            ->limit(50)
            ->get();

        foreach ($old as $post) {
            $stopped += $this->posts->stop($post, TelegramSenderBotEvent::ACTOR_SYSTEM) ? 1 : 0;
        }

        return $stopped;
    }

    /**
     * "My cargo": the head with "stop all" and the switch, then a card for
     * each request (running, paused, or finished within a day).
     */
    public function show(BotApi $api, TelegramSenderBotUser $user): void
    {
        $locale = $user->locale();
        $posts = $this->query($user)
            ->where(fn (Builder $q) => $q->whereIn('status', TelegramSenderBotPost::OPEN)
                ->orWhere('finished_at', '>=', now()->subHours(self::SHOW_HOURS)))
            ->orderByDesc('id')
            ->limit(self::LIST)
            ->get()
            ->reverse();

        $api->call('sendMessage', ['chat_id' => $user->telegram_user_id, ...$this->head($user)]);

        foreach ($posts as $post) {
            $api->call('sendMessage', ['chat_id' => $user->telegram_user_id, ...$this->cards->post($post, $locale, 'c')]);
        }
    }

    /**
     * The head of "My cargo": how many go, the switch, the buttons.
     *
     * @return array{text: string, parse_mode: string, reply_markup: array}
     */
    public function head(TelegramSenderBotUser $user): array
    {
        $locale = $user->locale();
        $tr = fn (string $key, array $replace = []) => __('sender_bot.' . $key, $replace, $locale);
        $options = SenderBotRelay::options();
        $open = $this->query($user)->whereIn('status', TelegramSenderBotPost::OPEN)->count();
        $shown = $this->query($user)
            ->where(fn (Builder $q) => $q->whereIn('status', TelegramSenderBotPost::OPEN)
                ->orWhere('finished_at', '>=', now()->subHours(self::SHOW_HOURS)))
            ->count();

        $lines = [$tr('cargo_title')];
        $lines[] = $shown === 0 ? $tr('cargo_none') : $tr('cargo_open', ['count' => $open]);
        $lines[] = '';
        $lines[] = match (true) {
            (bool) $user->cargo_off => $tr('cargo_auto_off'),
            app(CrmApiClient::class)->configured() => $tr('cargo_auto_on_crm', ['interval' => SenderBotDialog::interval($options['interval'], $locale)]),
            default => $tr('cargo_auto_on', ['times' => $options['times'], 'interval' => SenderBotDialog::interval($options['interval'], $locale)]),
        };

        $rows = [];

        if ($open > 0) {
            $rows[] = [['text' => $tr('btn_cargo_stop_all', ['count' => $open]), 'callback_data' => 'cg:stopall']];
        }

        $rows[] = [$user->cargo_off
            ? ['text' => $tr('btn_cargo_auto_on'), 'callback_data' => 'cg:auto:on']
            : ['text' => $tr('btn_cargo_auto_off'), 'callback_data' => 'cg:auto:off']];

        return [
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
            'reply_markup' => ['inline_keyboard' => $rows],
        ];
    }

    /**
     * A new cargo request from the channel: its manager in the bot gets its
     * card - it goes (and they may stop it), or it waits (their cargo is off).
     */
    public function announce(TelegramSenderBotPost $post): void
    {
        $this->tellOwners($post, $post->status === TelegramSenderBotPost::STATUS_PAUSED ? 'cargo_new_held' : 'cargo_new');
    }

    /** A cargo request went all its times: its manager may send it more. */
    public function finished(TelegramSenderBotPost $post): void
    {
        $this->tellOwners($post, 'cargo_done');
    }

    /** A request the CRM says is not actual any more: stopped, its copies left (SenderBotCrm). */
    public function removed(TelegramSenderBotPost $post, string $status): void
    {
        $this->tellOwners($post, 'cargo_crm_off', ['status' => SenderBotCards::e($status)]);
    }

    /** The "4 times in 4 hours" button's words. */
    public static function quickLabel(string $locale): string
    {
        ['quick_times' => $times, 'quick_interval' => $interval] = SenderBotRelay::options();

        return __('sender_bot.btn_cargo_quick', [
            'times' => $times,
            'span' => SenderBotDialog::interval($times * $interval, $locale),
        ], $locale);
    }

    /**
     * @param array<string, string> $replace more words of $key, HTML-escaped
     */
    private function tellOwners(TelegramSenderBotPost $post, string $key, array $replace = []): void
    {
        if (! SenderBotRelay::options()['notify_authors'] || ! $post->isRelay()) {
            return;
        }

        $api = $this->settings->api();

        if ($api === null) {
            return;
        }

        foreach ($this->ownersOfPost($post) as $owner) {
            try {
                $locale = $owner->locale();
                $card = $this->cards->post($post->fresh() ?? $post, $locale, 'c');
                $card['text'] = __('sender_bot.' . $key, ['ref' => SenderBotCards::e((string) $post->relay_ref), ...$replace], $locale) . "\n\n" . $card['text'];

                $api->call('sendMessage', ['chat_id' => $owner->telegram_user_id, ...$card]);
            } catch (Throwable $e) {
                Log::info('Sender bot: a manager was not told of their cargo', ['post' => $post->id, 'user' => $owner->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
