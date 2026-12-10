<?php

declare(strict_types=1);

namespace App\Application\Telegram\Actions;

use App\Application\Telegram\Ai\AiAddress;
use App\Application\Telegram\Ai\AiDraft;
use App\Application\Telegram\Ai\AiReplier;
use App\Application\Telegram\Services\AutoReplyDelivery;
use App\Application\Telegram\Services\AutoReplyMatcher;
use App\Application\Telegram\Services\AutoReplyRules;
use App\Application\Telegram\Services\AutoReplyStore;
use App\Application\Telegram\Services\ClientCheckRules;
use App\Application\Telegram\Services\DutyOwners;
use App\Application\Telegram\Services\OwnMessages;
use App\Application\Telegram\Services\OwnerTakeover;
use App\Application\Telegram\Services\PenaltyAgent;
use App\Application\Telegram\Services\PenaltyOpening;
use App\Application\Telegram\Services\PersonalAnswers;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramClientCheck;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function Amp\delay;

/**
 * A new private message from an operator or a sales manager: "+", "ok",
 * "хоп".
 *
 * Read as one of the kinds of the auto replies file (AutoReplyMatcher) and,
 * when it is one, answered with that kind's answer - a text in the person's
 * language and tone, calling them as their card says ("Rahmat, Ali aka"),
 * or one of the kind's GIFs or voice messages. Strangers are not answered.
 *
 * Any message of theirs is noted on the card (last_private_message_at):
 * the nudge counts the penalties nobody answered since.
 *
 * A reaction on our message counts as a message of theirs (MessageReactions
 * reads it): it is a reply, so no nudge "why are you silent" follows it.
 *
 * A message soon after a penalty is that penalty's reply: kept on it for
 * the journal, matched or not, and answered once. Any other message is
 * answered too, unless the file says "only after a penalty", at most once
 * per cooldown.
 */
final class ProcessAutoReply
{
    private const TEXT_LIMIT = 2000;

    public function __construct(
        private readonly AutoReplyStore $store,
        private readonly AutoReplyMatcher $matcher,
        private readonly AutoReplyDelivery $delivery,
        private readonly PersonalAnswers $personal,
        private readonly PenaltyAgent $agent,
        private readonly AiReplier $replier,
    ) {
    }

    /**
     * The answer sent, or null when none was.
     */
    public function execute(
        SimpleEventHandler $telegram,
        int $senderId,
        int $messageId,
        string $text,
        ?string $listenerKey = null,
        ?bool $reaction = null,
    ): ?string {
        $text = trim($text);

        if ($senderId <= 0 || $text === '') {
            return null;
        }

        $rules = $this->store->current();

        if (! $rules->enabled) {
            return null;
        }

        $person = $this->person($telegram, $senderId);

        if ($person === null) {
            return $this->skipped($reaction, 'not_a_known_person', $senderId);
        }

        /*
         * Written to the wrong account: a person is answered by the account
         * that delivers their role's penalties (DutyOwners), no other.
         */
        if (app(DutyOwners::class)->penaltyOwner($person->roleOrDefault()) !== $listenerKey) {
            return $this->skipped($reaction, 'other_account_writes_to_them', $senderId);
        }

        $person->update(['last_private_message_at' => now()]);

        $check = TelegramClientCheck::query()
            ->where('operation_user_id', $person->id)
            ->whereNotNull('forwarded_at')
            ->where('forwarded_at', '>=', now()->subMinutes($rules->penaltyWindowMinutes))
            ->orderByDesc('forwarded_at')
            ->orderByDesc('id')
            ->first();

        /*
         * A penalty still waiting for its answer: this message is its
         * reply. Answered already, the chat goes on as any other.
         */
        $open = $check !== null && $check->reply_answered_at === null;

        /*
         * "Доброе утро. Готово": the greeting is answered on its own, the
         * rest is read as any message. Once a day per person.
         */
        $greeting = $reaction === null && $rules->greetings['enabled']
            ? $this->matcher->greeting($rules->greetings['list'], $rules->greetings['fillers'], $text)
            : null;

        /*
         * A reaction instead of a message ($text is its emoji): an "ok"
         * one (👍, 🤝, a custom emoji) is thanked as a "+" is - by the kind
         * that has 👍 among its keywords - any other is an answer too, with
         * nothing written back.
         */
        $kind = $reaction === false
            ? null
            : ($this->matcher->match($rules, $greeting['rest'] ?? $text)
                ?? ($reaction === true ? $this->matcher->match($rules, '👍') : null));

        /*
         * A question, a complaint, a "but" or a request to hand the request
         * over is for the person in charge, whatever "ok" word is in it:
         * "нарх берилган, нега штраф келяпти" is not thanked, "мошина
         * чикмади, уткизиб бер" is not answered "понял" (2026-11-13, from the
         * real chats). Only a greeting alone is still greeted back.
         */
        $needsPerson = $kind !== null && $reaction === null && $this->needsPerson($text);

        if ($needsPerson) {
            $kind = null;
        }

        $greet = $greeting !== null
            && ($kind !== null || $greeting['alone'])
            && ! Cache::has($this->greetedKey($person));

        if ($open) {
            $check->update([
                'reply_text' => mb_substr($text, 0, self::TEXT_LIMIT),
                'replied_at' => now(),
                'reply_kind' => $kind !== null ? $rules->name($kind) : null,
            ]);
        }

        Log::info(
            'Auto reply: private message',
            [
                'operation_user_id' => $person->id,
                'check_id' => $open ? $check->id : null,
                'kind' => $kind !== null ? $rules->name($kind) : null,
            ],
        );

        /*
         * The owner is talking with them himself (OwnerTakeover): nothing
         * automatic answers there. The penalty has the reply on it already.
         */
        if (app(OwnerTakeover::class)->active($person)) {
            return $this->skipped($reaction, 'owner_is_writing', $senderId);
        }

        /*
         * The AI reads the message and decides - reply, react or leave it
         * unread for Shohruh (AiReplier). A reaction of theirs, a muted
         * card or "only after a penalty" stay with the free rules. In
         * shadow mode, and when the AI fails, the free rules answer as
         * before, and the journal keeps both.
         */
        $draft = $reaction === null
            && $person->allows('auto_replies_enabled')
            && ($open || ! $rules->onlyAfterPenalty)
            ? $this->replier->decide(
                $telegram,
                $senderId,
                $person,
                $text,
                $open ? $check : null,
                Cache::has($this->greetedKey($person)),
                $open && ! $this->agent->mayAnswer($check, $person),
            )
            : null;

        if ($draft !== null && $draft->usable()) {
            return $this->answerByAi($telegram, $draft, $person, $senderId, $messageId, $open ? $check : null, $greeting !== null);
        }

        $answer = $this->freeAnswer($telegram, $senderId, $messageId, $text, $reaction, $rules, $person, $check, $open, $greeting, $kind, $needsPerson, $greet);

        $draft?->free($answer);

        return $answer;
    }

    /**
     * The free rules' answer: the kind's phrase, GIF or voice, the
     * greeting back, or nothing.
     *
     * @param array{index: int, alone: bool, rest: string}|null $greeting
     */
    private function freeAnswer(
        SimpleEventHandler $telegram,
        int $senderId,
        int $messageId,
        string $text,
        ?bool $reaction,
        AutoReplyRules $rules,
        OperationUser $person,
        ?TelegramClientCheck $check,
        bool $open,
        ?array $greeting,
        ?int $kind,
        bool $needsPerson,
        bool $greet,
    ): ?string {
        /*
         * Something long is a conversation, not an "ok": left to the person
         * in charge, whatever kind a word in it happens to match. The
         * penalty has the reply on it already.
         */
        if (count(AutoReplyMatcher::words($text)) > (int) config('auto_replies.silent_over_words', 15)) {
            return null;
        }

        /*
         * Muted on the card - the private chat or the auto replies alone:
         * nothing is written to them, an answer neither.
         */
        if ($needsPerson && ! $greet) {
            return $this->skipped($reaction, 'needs_a_person', $senderId);
        }

        if (($kind === null && ! $greet) || ! $person->allows('auto_replies_enabled')) {
            return $this->skipped($reaction, $kind === null && ! $greet ? 'not_an_ok_reaction' : 'muted_on_the_card', $senderId);
        }

        /*
         * "ok" to the threat of the top level ("boshqaga beraymi?") is not
         * an agreement to thank for: the penalty keeps the reply, nothing is
         * sent.
         */
        if ($open && ! $this->agent->mayAnswer($check, $person)) {
            return $this->skipped($reaction, 'penalty_level_does_not_thank', $senderId);
        }

        if (! $open && ($rules->onlyAfterPenalty || Cache::has($this->cooldownKey($person)))) {
            return $this->skipped($reaction, $rules->onlyAfterPenalty ? 'only_after_penalty' : 'cooldown', $senderId);
        }

        $language = $person->messageLanguage();
        $tone = AiAddress::respectful($person) ? ClientCheckRules::TONE_RESPECTFUL : ClientCheckRules::TONE_PLAIN;

        /*
         * With the person's own answers to this kind (PersonalAnswers).
         */
        $choices = $kind !== null
            ? $this->personal->merge(
                $rules->choices($kind, $language, $tone),
                $person,
                PersonalAnswers::replySlot($rules->replies[$kind]['id']),
            )
            : ['language' => $language, 'items' => []];

        /*
         * Under an "ok" reaction the answers also come in emoji and short
         * words (auto_replies.reactions.answers): a 🤝 is answered with a
         * 🙏 as readily as with a sentence. Not where the card allows only
         * its own answers - then there are none of the shared ones to add to.
         */
        if ($reaction === true && $choices['items'] !== []) {
            $choices['items'] = [...$choices['items'], ...$this->reactionAnswers($choices['language'] ?? $language)];
        }

        $hello = $greet ? $this->hello($rules, (int) $greeting['index'], $language, $tone, $person) : null;

        if ($choices['items'] === [] && $hello === null) {
            return $this->skipped($reaction, 'no_answers_for_this_person', $senderId);
        }

        /*
         * Not every "+" is thanked, not every greeting greeted back
         * (auto_replies.send_chance). A greeting let pass is not answered
         * later that day either.
         */
        if ($hello !== null && ! AutoReplyRules::speaks('greeting')) {
            $hello = null;

            Cache::put($this->greetedKey($person), true, now()->endOfDay());
        }

        if ($choices['items'] !== [] && ! AutoReplyRules::speaks($reaction === null ? 'reply' : 'reaction')) {
            $choices['items'] = [];
        }

        if ($choices['items'] === [] && $hello === null) {
            return $this->skipped($reaction, 'let_pass_by_chance', $senderId);
        }

        /*
         * One answer on its way per person: a second "+" written during
         * the wait gets none of its own.
         */
        if (! Cache::add($this->pendingKey($person), true, now()->addMinutes(2))) {
            return $this->skipped($reaction, 'another_answer_on_its_way', $senderId);
        }

        /*
         * Picked here rather than by the delivery: the wait shows what is
         * coming - "typing…" for a text, "recording…" for a voice.
         */
        $item = $choices['items'] !== [] ? $choices['items'][array_rand($choices['items'])] : null;

        try {
            $sent = [];

            if ($hello !== null) {
                $this->wait($telegram, $senderId, $hello['items'][0]['type'], person: $person);

                $sent[] = $this->delivery->send(
                    $telegram,
                    $senderId,
                    $hello,
                    $check ?? new TelegramClientCheck(),
                    $person,
                    replyTo: $messageId,
                );

                Cache::put($this->greetedKey($person), true, now()->endOfDay());
            }

            if ($item !== null) {
                /*
                 * After a greeting the thanks follows sooner, as its own
                 * message rather than a second reply to theirs.
                 */
                $this->wait($telegram, $senderId, $item['type'], $hello !== null ? 'greeting_pause' : 'reply_delay', $person);

                /*
                 * Without a penalty, {request} reads "—".
                 */
                $sent[] = $this->delivery->send(
                    $telegram,
                    $senderId,
                    [...$choices, 'items' => [$item]],
                    $check ?? new TelegramClientCheck(),
                    $person,
                    replyTo: $hello === null && $reaction === null ? $messageId : null,
                );
            }

            $answer = implode("\n", $sent);
        } catch (Throwable $e) {
            /*
             * Left unanswered: their next message gets another go.
             */
            Log::warning(
                'Auto reply was not sent',
                [
                    'operation_user_id' => $person->id,
                    'error' => $e->getMessage(),
                ],
            );

            return null;
        } finally {
            Cache::forget($this->pendingKey($person));
        }

        if ($rules->cooldownMinutes > 0) {
            Cache::put($this->cooldownKey($person), true, now()->addMinutes($rules->cooldownMinutes));
        }

        if ($open) {
            $check->update([
                'reply_answer' => $answer,
                'reply_answered_at' => now(),
            ]);
        }

        return $answer;
    }

    /**
     * The AI's decision carried out: its words under their message, its
     * reaction on it, or nothing at all - the message stays unread for
     * Shohruh (nothing here ever marks a chat read).
     */
    private function answerByAi(
        SimpleEventHandler $telegram,
        AiDraft $draft,
        OperationUser $person,
        int $senderId,
        int $messageId,
        ?TelegramClientCheck $penalty,
        bool $theyGreeted,
    ): ?string {
        $action = (string) ($draft->data['action'] ?? 'leave');

        $penalty?->update(['reply_kind' => 'ИИ: ' . $action]);

        Log::info('Auto reply: the AI decided', [
            'operation_user_id' => $person->id,
            'action' => $action,
            'reason' => $draft->data['reason'] ?? null,
        ]);

        if ($action === 'leave') {
            $draft->used();

            return null;
        }

        if (! Cache::add($this->pendingKey($person), true, now()->addMinutes(2))) {
            return $this->skipped(null, 'another_answer_on_its_way', $senderId);
        }

        $answer = (string) $draft->text;

        try {
            if ($action === 'react') {
                /* A moment, as a person takes - no "typing…" for a reaction. */
                $this->read($person);
                $min = max(0.0, (float) config('auto_replies.reply_delay.min', 0));
                $max = max($min, (float) config('auto_replies.reply_delay.max', $min));

                if ($max > 0) {
                    delay($min + (mt_rand() / mt_getrandmax()) * ($max - $min));
                }

                $telegram->messages->sendReaction([
                    'peer' => $senderId,
                    'msg_id' => $messageId,
                    'reaction' => [['_' => 'reactionEmoji', 'emoticon' => $answer]],
                ]);
            } else {
                $this->wait($telegram, $senderId, 'text', person: $person);

                OwnMessages::mark($senderId);

                $telegram->messages->sendMessage([
                    'peer' => $senderId,
                    'message' => $answer,
                    'no_webpage' => true,
                    'reply_to' => [
                        '_' => 'inputReplyToMessage',
                        'reply_to_msg_id' => $messageId,
                    ],
                ]);
            }
        } catch (Throwable $e) {
            /*
             * Left unanswered: their next message gets another go.
             */
            Log::warning('Auto reply of the AI was not sent', [
                'operation_user_id' => $person->id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            Cache::forget($this->pendingKey($person));
        }

        $draft->used();

        /*
         * Their greeting is answered (or liked): not greeted again today,
         * by the opening neither.
         */
        if ($theyGreeted) {
            Cache::put($this->greetedKey($person), true, now()->endOfDay());
        }

        $penalty?->update([
            'reply_answer' => $answer,
            'reply_answered_at' => now(),
        ]);

        return $answer;
    }

    /**
     * By Telegram id; someone stored by username only is found by it once
     * and gets the id written down, so the next message skips the lookup.
     */
    private function person(SimpleEventHandler $telegram, int $senderId): ?OperationUser
    {
        $person = OperationUser::query()->where('telegram_id', $senderId)->first();

        if ($person !== null) {
            return $person;
        }

        try {
            $info = $telegram->getInfo($senderId);
        } catch (Throwable) {
            return null;
        }

        $username = is_array($info) ? ($info['User']['username'] ?? null) : null;

        if (! is_string($username) || $username === '') {
            return null;
        }

        $person = OperationUser::query()
            ->whereNull('telegram_id')
            ->whereRaw('LOWER(telegram_username) = ?', [mb_strtolower($username)])
            ->first();

        $person?->update(['telegram_id' => $senderId]);

        return $person;
    }

    /**
     * The emoji and short thanks an "ok" reaction is answered with besides
     * the kind's own answers.
     *
     * @return list<array{type: 'text', text: string}>
     */
    private function reactionAnswers(string $language): array
    {
        $texts = (array) config("auto_replies.reactions.answers.{$language}", []);

        return array_map(static fn (string $text): array => ['type' => 'text', 'text' => $text], array_values($texts));
    }

    /**
     * A question mark, or a word of auto_replies.needs_a_person ("нега",
     * "штраф", "лекин", "утказиб бер") in the message.
     */
    private function needsPerson(string $text): bool
    {
        if (str_contains($text, '?') || str_contains($text, '؟')) {
            return true;
        }

        return $this->matcher->mentions(
            array_values(array_map('strval', (array) config('auto_replies.needs_a_person', []))),
            $text,
        );
    }

    /**
     * A reaction that was not thanked says why in the log: with no word
     * back, that is the only way to tell a quiet chance from a broken chain.
     */
    private function skipped(?bool $reaction, string $why, int $senderId): null
    {
        if ($reaction !== null) {
            Log::info('Auto reply: reaction not answered', ['why' => $why, 'sender_id' => $senderId]);
        }

        return null;
    }

    private function cooldownKey(OperationUser $person): string
    {
        return 'auto-replies:cooldown:' . $person->id;
    }

    private function pendingKey(OperationUser $person): string
    {
        return 'auto-replies:pending:' . $person->id;
    }

    /**
     * Shared with PenaltyOpening: greeted by us or by them, once a day.
     */
    private function greetedKey(OperationUser $person): string
    {
        return PenaltyOpening::greetedKey($person);
    }

    /**
     * The greeting's answer in the person's language and tone, as the
     * delivery takes it - one of the shared texts, GIFs and voices or of
     * the person's own answers to it (a voice saying "Доброе утро, Ali
     * aka", say); null when there is none.
     *
     * @return array{language: string, items: list<array<string, mixed>>}|null
     */
    private function hello(AutoReplyRules $rules, int $index, string $language, string $tone, OperationUser $person): ?array
    {
        $choices = $this->personal->merge(
            $rules->greetingChoices($index, $language, $tone),
            $person,
            PersonalAnswers::greetingSlot($rules->greetings['list'][$index]['id']),
        );

        if ($choices['items'] === []) {
            return null;
        }

        return [...$choices, 'items' => [$choices['items'][array_rand($choices['items'])]]];
    }

    /**
     * The message read before an answer (auto_replies.reply_read), nothing
     * shown meanwhile. Shohruh writing there himself in that time takes the
     * chat over: the answer does not go (thrown - the callers drop it).
     */
    private function read(?OperationUser $person): void
    {
        $min = max(0.0, (float) config('auto_replies.reply_read.min', 0));
        $max = max($min, (float) config('auto_replies.reply_read.max', $min));

        if ($max <= 0) {
            return;
        }

        delay($min + (mt_rand() / mt_getrandmax()) * ($max - $min));

        if ($person !== null && app(OwnerTakeover::class)->active($person->fresh() ?? $person)) {
            throw new RuntimeException('Шохрух написал сам, пока ждали');
        }
    }

    /**
     * A few seconds (auto_replies.reply_delay, or $delay) with "typing…"
     * on, as a person would take. The delay only suspends this message's
     * fiber: the listener goes on with the others meanwhile.
     */
    private function wait(SimpleEventHandler $telegram, int $peer, string $type, string $delay = 'reply_delay', ?OperationUser $person = null): void
    {
        if ($delay === 'reply_delay') {
            $this->read($person);
        }

        $min = max(0.0, (float) config("auto_replies.{$delay}.min", 0));
        $max = max($min, (float) config("auto_replies.{$delay}.max", $min));

        if ($max <= 0) {
            return;
        }

        try {
            $telegram->messages->setTyping([
                'peer' => $peer,
                'action' => ['_' => match ($type) {
                    AutoReplyRules::MEDIA_VOICE => 'sendMessageRecordAudioAction',
                    AutoReplyRules::MEDIA_GIF => 'sendMessageChooseStickerAction',
                    default => 'sendMessageTypingAction',
                }],
            ]);
        } catch (Throwable) {
            /*
             * Only a nicety: the answer goes without it.
             */
        }

        delay($min + (mt_rand() / mt_getrandmax()) * ($max - $min));
    }
}
