<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Actions\NudgeSilentClientChecks;
use App\Application\Telegram\Actions\PingSilentByName;
use App\Application\Telegram\Ai\AiAddress;
use App\Application\Telegram\Ai\AiModel;
use App\Application\Telegram\Ai\AiReply;
use App\Application\Telegram\Ai\AiSettings;
use App\Application\Telegram\Services\OwnMessages;
use App\Application\Telegram\Services\OwnerTakeover;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramOwnerMessage;
use App\Application\Telegram\Actions\ProcessAutoReply;
use App\Application\Telegram\Actions\ProcessClientCheckMessage;
use App\Application\Telegram\Actions\ProcessRequestCancellation;
use App\Application\Telegram\Actions\ProcessUntrackedOrders;
use App\Application\Telegram\Services\RequestCancellationAsker;
use App\Application\Telegram\Services\RequestCancellationParser;
use App\Application\Telegram\Services\UntrackedOrdersParser;
use App\Application\Telegram\Services\UntrackedOrdersReminder;
use App\Models\Telegram\TelegramRequestCancellation;
use App\Models\Telegram\TelegramUntrackedReminder;
use App\Application\Telegram\Services\AutoReplyMatcher;
use App\Application\Telegram\Services\AutoReplyRules;
use App\Application\Telegram\Services\AutoReplyStore;
use App\Application\Telegram\Services\ClientCheckEscalation;
use App\Application\Telegram\Services\ClientCheckRules;
use App\Application\Telegram\Services\ClientCheckRulesStore;
use App\Application\Telegram\Services\ClientCheckSender;
use App\Application\Telegram\Services\CrmApiClient;
use App\Application\Telegram\Services\MessageReactions;
use App\Application\Telegram\Services\PersonalAnswers;
use App\Application\Telegram\Services\TelegramMessageTypeDetector;
use App\Application\Telegram\Services\TelegramPenaltyMessageParser;
use App\Enums\Drivers\TelegramDriverMessageType;
use App\Enums\Telegram\TelegramClientCheckStatus;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramClientCheck;
use App\Models\Telegram\TelegramSetting;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\Telegram\Mp4InfoTest;

/**
 * Records the penalties and messages a client check produces.
 */
final class FakeClientCheckMessages
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    /** @var list<string|int> */
    public array $forwardFailsFor = [];

    public bool $commentFails = false;

    /** @var list<array<string, mixed>> the account's saved GIFs */
    public array $savedGifs = [];

    /** Telegram refuses the GIF of its own. */
    public bool $documentFails = false;

    public function getSavedGifs(array $params): array
    {
        return ['_' => 'messages.savedGifs', 'gifs' => $this->savedGifs];
    }

    public function saveGif(array $params): bool
    {
        $this->calls[] = ['save_gif', $params];

        return true;
    }

    public function sendMedia(array $params): array
    {
        if ($this->documentFails && $params['media']['_'] === 'inputMediaDocument') {
            throw new RuntimeException('MEDIA_EMPTY');
        }

        $this->calls[] = ['media', $params];

        return ['id' => count($this->calls)];
    }

    /** Telegram's read mark of the chat: our last message read or not. */
    public bool $read = true;

    public bool $readFails = false;

    public function getPeerDialogs(array $params): array
    {
        if ($this->readFails) {
            throw new RuntimeException('PEER_ID_INVALID');
        }

        return ['dialogs' => [['top_message' => 10, 'read_outbox_max_id' => $this->read ? 10 : 9]]];
    }

    /** @var list<array<string, mixed>> the private chat's messages, newest first */
    public array $history = [];

    public function getHistory(array $params): array
    {
        $this->calls[] = ['history', $params];

        return ['messages' => $this->history];
    }

    public function sendReaction(array $params): array
    {
        $this->calls[] = ['reaction', $params];

        return ['_' => 'updates'];
    }

    public function setTyping(array $params): bool
    {
        $this->calls[] = ['typing', $params];

        return true;
    }

    public function sendMessage(array $params): array
    {
        /* The penalty itself, in our words ("… по запросу #…"): kept as "forward" to tell it from the comments. */
        if (str_contains((string) ($params['message'] ?? ''), 'по запросу #')) {
            if (in_array($params['peer'], $this->forwardFailsFor, true)) {
                throw new RuntimeException('USERNAME_INVALID: ' . $params['peer']);
            }

            $this->calls[] = ['forward', $params];

            /* As Telegram answers in a private chat: the new message's id. */
            return ['_' => 'updateShortSentMessage', 'id' => 900 + count($this->calls)];
        }

        if ($this->commentFails) {
            throw new RuntimeException('FLOOD_WAIT_30');
        }

        $this->calls[] = ['send', $params];

        return ['id' => count($this->calls)];
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_map(static fn (array $c) => $c[0], $this->calls);
    }

    /** @return list<array<string, mixed>> */
    public function sent(): array
    {
        return array_values(array_map(
            static fn (array $c) => $c[1],
            array_filter($this->calls, static fn (array $c) => $c[0] === 'send'),
        ));
    }
}

final class FakeClientCheckHandler extends SimpleEventHandler
{
}

/**
 * Claude for the penalty and reply tests: answers from a queue (the last
 * one again when it runs out), the questions kept.
 */
final class FakeTalkAiModel implements AiModel
{
    /** @var list<array<string, mixed>> */
    public array $answers = [['text' => 'Нарх қачон бўлади?']];

    /** @var list<string> */
    public array $questions = [];

    public function complete(array $system, string $user, array $schema): AiReply
    {
        $this->questions[] = $user;

        $data = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return new AiReply($data, 'end_turn', 500, 20, 0, 0);
    }
}

class ClientCheckTest extends TestCase
{
    private const BOT_CHAT_ID = 7_000_000_001;

    private const OPERATION = <<<'TXT'
        🆘 Повторное отправление штрафа №3 по запросу #TLS04834
        Статус: В поиске перевозчика
        Время на статус: 2 ч
        В статусе с: 02.10.2026 11:16
        Стоит в статусе: 5 ч 8 мин
        Тип транспорта: Тентованный прицеп
        Кубатура: 96 м³
        Ответственный (Operation): PULATOV AFZAL AHMADJON O'G'LI

        PULATOV AFZAL AHMADJON O'G'LI : 331 / 54

        Открыть запрос (https://crm.zanjeer.uz/queries/queries?filter[search]=TLS04834)
        TXT;

    private const SALES = <<<'TXT'
        🆘 Повторное отправление штрафа №7 по запросу #LOG00663
        Статус: Ставка перевозчика предложена
        Время на статус: 1 ч
        В статусе с: 02.10.2026 09:08
        Стоит в статусе: 7 ч 16 мин
        Тип транспорта: Тентованный прицеп
        Кубатура: 100 м³
        Ответственный (Sales): BELYAKOVA ANNA VLADIMIROVNA

        SHUKURXONOV ISLOMXON NE'MATULLAXON O'G'LI: 331 / 749

        Открыть запрос (https://crm.zanjeer.uz/queries/queries?filter[search]=LOG00663)
        TXT;

    private const NOBODY = <<<'TXT'
        ⚠️ Штраф по запросу #EGS19815
        Статус: Актуальный
        Время на статус: 3 ч
        В статусе с: 02.10.2026 12:18
        Стоит в статусе: 4 ч 1 мин
        Тип транспорта: Тентованный прицеп
        Кубатура: 88 м³
        Ответственный (Operation): —

        Групп / сообщений в Telegram: 0 / 0

        Открыть запрос (https://crm.zanjeer.uz/queries/queries?filter[search]=EGS19815)
        TXT;

    private FakeClientCheckMessages $messages;

    private SimpleEventHandler $telegram;

    private int $messageId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        /* These tests read the Uzbek phrases as written; the Cyrillic output has its own (UzbekScriptTest). */
        config()->set('auto_replies.uz_script', 'latin');

        /* The chains of phrases are tested as they are; the limit has its own tests (PersonQuiet). */
        config()->set('client_checks.phrase_gap_minutes', 0);

        /* The same for the silence after unanswered penalties (PenaltyStreak): its own tests below. */
        config()->set('client_checks.streak.quiet_after', 0);
        config()->set('client_checks.streak.reprimand_after', 0);

        $this->createTables();

        $this->messages = new FakeClientCheckMessages();

        $handler = (new ReflectionClass(FakeClientCheckHandler::class))
            ->newInstanceWithoutConstructor();

        $handler->messages = $this->messages;

        $this->telegram = $handler;

        /*
         * 1st, 2nd, 3rd and 4+ penalty. Gaps on purpose, to see the
         * fallbacks: no respectful text from the 2nd on, no Russian on
         * the 3rd and 4th.
         */
        /*
         * The config's own per-role ladders would win over this shared
         * list; the tests read theirs from the list below.
         */
        config()->set('client_checks.roles', null);

        config()->set('client_checks.levels', [
            ['from' => 1, 'phrases' => [
                'uz' => ['plain' => ['U1 {name} #{request} {status_limit}'], 'respectful' => ['U1R {name}']],
                'ru' => ['plain' => ['R1 {name} #{request} {status_limit}'], 'respectful' => ['R1R {name}']],
            ]],
            ['from' => 2, 'phrases' => [
                'uz' => ['plain' => ['U2 №{repeat_number}']],
                'ru' => ['plain' => ['R2 №{repeat_number}']],
            ]],
            ['from' => 3, 'phrases' => [
                'uz' => ['plain' => ['U3a №{repeat_number}', 'U3b №{repeat_number}']],
            ]],
            ['from' => 4, 'phrases' => [
                'uz' => ['plain' => ['U4+ №{repeat_number}']],
            ]],
        ]);

        /*
         * The auto replies file: a fresh one per test, and one kind apart
         * from the config's own.
         */
        /*
         * The few seconds a person would take: none here, but the one
         * test that looks at the wait.
         */
        config()->set('auto_replies.reply_delay', ['min' => 0, 'max' => 0]);
        config()->set('auto_replies.reply_read', ['min' => 0, 'max' => 0]);
        config()->set('auto_replies.greeting_pause', ['min' => 0, 'max' => 0]);

        config()->set('auto_replies.path', storage_path('framework/testing/auto-replies-' . bin2hex(random_bytes(4)) . '.json'));
        config()->set('auto_replies.defaults', [
            'enabled' => true,
            'only_after_penalty' => false,
            'penalty_window_minutes' => 60,
            'cooldown_minutes' => 10,
            'max_words' => 5,
            'replies' => [
                ['name' => 'Agreed', 'keywords' => ['+', 'ok', 'хоп', "bo'ldi", '👍', 'hop aka'], 'answers' => [
                    'uz' => ['plain' => ['Rahmat, {address}'], 'respectful' => ['Rahmat, {address}!']],
                    'ru' => ['plain' => ['Спасибо, {address}'], 'respectful' => ['Спасибо большое, {address}!']],
                ]],
            ],
            'silence' => [
                'enabled' => true,
                'after_penalties' => 3,
                'answers' => ['uz' => ['plain' => ['Javob kutyapman, {address}'], 'respectful' => ['Iltimos, {address}']]],
            ],
            'greetings' => [
                'enabled' => true,
                'fillers' => ['aka', '🙂'],
                'list' => [
                    ['keywords' => ['доброе утро', 'xayrli tong'], 'answers' => [
                        'uz' => ['plain' => ['Xayrli tong, {address}!']],
                        'ru' => ['plain' => ['Доброе утро, {address}!']],
                    ]],
                    ['keywords' => ['assalomu alaykum'], 'answers' => ['uz' => ['plain' => ['Va alaykum assalom, {address}!']]]],
                    ['keywords' => ['salom'], 'answers' => ['uz' => ['plain' => ['Salom, {address}!']]]],
                ],
            ],
        ]);

        /*
         * No CRM unless a test says so: credentials in .env must not
         * send the tests to the real one.
         */
        config()->set('services.crm', ['api_url' => null, 'email' => null, 'password' => null]);
        Http::preventStrayRequests();

        Carbon::setTestNow('2026-10-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        app(AutoReplyStore::class)->reset();

        parent::tearDown();
    }

    private function createTables(): void
    {
        Schema::dropIfExists('telegram_settings');
        Schema::dropIfExists('telegram_untracked_reminders');
        Schema::dropIfExists('telegram_request_cancellations');
        Schema::dropIfExists('telegram_client_checks');
        Schema::dropIfExists('operation_users');
        Schema::dropIfExists('telegram_alerts');
        Schema::dropIfExists('telegram_listeners');

        (require base_path('database/migrations/2026_10_19_110000_create_telegram_alerts_table.php'))->up();

        Schema::create('telegram_listeners', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->unsignedBigInteger('telegram_account_id')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->json('duties')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::create('operation_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->index();
            $table->string('role', 16)->default('operation');
            $table->string('language', 5)->nullable();
            $table->boolean('respectful')->default(false);
            $table->boolean('older')->default(false);
            $table->boolean('younger')->default(false);
            $table->json('address')->nullable();
            $table->json('personal_answers')->nullable();
            $table->string('telegram_username')->nullable();
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('dm_enabled')->default(true);
            $table->boolean('penalties_enabled')->default(true);
            $table->boolean('penalty_comments_enabled')->default(true);
            $table->boolean('greet_first_enabled')->default(true);
            $table->boolean('nudge_enabled')->default(true);
            $table->boolean('auto_replies_enabled')->default(true);
            $table->timestamp('dm_last_sent_at')->nullable();
            $table->text('dm_last_error')->nullable();
            $table->timestamp('last_private_message_at')->nullable();
            $table->timestamp('owner_wrote_at')->nullable();
            $table->timestamp('quiet_until')->nullable();
            $table->text('ai_profile')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('telegram_ai_calls');

        Schema::create('telegram_owner_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->string('listener_key')->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->bigInteger('reply_to_message_id')->nullable();
            $table->string('kind')->default('text');
            $table->string('direction')->default('out');
            $table->string('source')->default('auto');
            $table->text('text')->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->string('file')->nullable();
            $table->string('link')->nullable();
            $table->text('transcript')->nullable();
            $table->timestamp('transcribed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_ai_calls', function (Blueprint $table): void {
            $table->id();
            $table->string('area', 32);
            $table->string('kind', 32)->nullable();
            $table->string('mode', 16);
            $table->string('status', 16);
            $table->boolean('used')->default(false);
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('request')->nullable();
            $table->json('answer')->nullable();
            $table->text('free_text')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
        });

        Schema::create('telegram_client_checks', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('telegram_chat_id');
            $table->bigInteger('telegram_message_id');
            $table->text('message_text')->nullable();
            $table->json('telegram_raw')->nullable();
            $table->json('parsed')->nullable();
            $table->string('request_number', 32)->nullable();
            $table->unsignedSmallInteger('repeat_number')->default(1);
            $table->string('crm_status')->nullable();
            $table->timestamp('status_since')->nullable();
            $table->string('responsible_role', 16)->nullable();
            $table->string('responsible_name')->nullable();
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->unsignedTinyInteger('level')->default(0);
            $table->json('metrics')->nullable();
            $table->unsignedTinyInteger('comment_level')->nullable();
            $table->unsignedSmallInteger('phrase_index')->nullable();
            $table->text('comment')->nullable();
            $table->unsignedSmallInteger('batch_count')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('reason', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->string('peer')->nullable();
            $table->unsignedBigInteger('dm_message_id')->nullable();
            $table->timestamp('forwarded_at')->nullable();
            $table->timestamp('opening_sent_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('reply_text')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->string('reply_kind', 60)->nullable();
            $table->text('reply_answer')->nullable();
            $table->timestamp('reply_answered_at')->nullable();
            $table->timestamp('nudged_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->text('nudge_text')->nullable();
            $table->timestamp('pinged_at')->nullable();
            $table->string('ping_text', 255)->nullable();
            $table->timestamps();
            $table->unique(['telegram_chat_id', 'telegram_message_id']);
        });

        (require base_path('database/migrations/2026_11_11_100100_create_telegram_request_cancellations_table.php'))->up();
        (require base_path('database/migrations/2026_11_14_100000_create_telegram_untracked_reminders_table.php'))->up();
    }

    private function person(string $name = "PULATOV AFZAL AHMADJON O'G'LI", array $attributes = []): OperationUser
    {
        return OperationUser::query()->create([
            'name' => $name,
            'name_normalized' => OperationUser::normalizeName($name),
            'telegram_username' => 'afzal',
            'telegram_id' => 555,
            'dm_enabled' => true,
            ...$attributes,
        ]);
    }

    /**
     * A penalty for $request with repeat №$repeat, responsible: PULATOV.
     */
    private function penalty(int $repeat = 1, string $request = 'TLS04834', ?string $text = null): ?TelegramClientCheck
    {
        $text ??= str_replace(
            ['№3', 'TLS04834'],
            ['№' . $repeat, $request],
            self::OPERATION,
        );

        return app(ProcessClientCheckMessage::class)->execute(
            telegram: $this->telegram,
            chatId: self::BOT_CHAT_ID,
            messageId: ++$this->messageId,
            text: $text,
        );
    }

    private function flushAfterQuiet(): void
    {
        Carbon::setTestNow(now()->addSeconds(30));

        app(ClientCheckSender::class)->flush($this->telegram);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow('2026-10-02 ' . $time);
    }

    /*
     * ------------------------------------------------------------------
     * Recognising and reading the message
     * ------------------------------------------------------------------
     */

    public function test_both_penalty_kinds_are_detected_and_driver_types_are_not_affected(): void
    {
        $detector = app(TelegramMessageTypeDetector::class);

        $this->assertSame(TelegramDriverMessageType::PENALTY, $detector->detect(self::OPERATION));
        $this->assertSame(TelegramDriverMessageType::PENALTY, $detector->detect(self::NOBODY));
        $this->assertSame(TelegramDriverMessageType::CREATED_DRIVER, $detector->detect("👤 Создан новый водитель\nПользователь: X"));
        $this->assertSame(TelegramDriverMessageType::UNKNOWN, $detector->detect('Просто текст про штраф по запросу'));
    }

    public function test_operation_penalty_is_parsed(): void
    {
        $parsed = app(TelegramPenaltyMessageParser::class)->parse(self::OPERATION);

        $this->assertSame('TLS04834', $parsed['request_number']);
        $this->assertSame(3, $parsed['repeat_number']);
        $this->assertSame('В поиске перевозчика', $parsed['crm_status']);
        $this->assertSame('2026-10-02 11:16:00', $parsed['status_since']);
        $this->assertSame('5 ч 8 мин', $parsed['time_in_status']);
        $this->assertSame('96 м³', $parsed['volume']);
        $this->assertSame(OperationUser::ROLE_OPERATION, $parsed['responsible_role']);
        $this->assertSame("PULATOV AFZAL AHMADJON O'G'LI", $parsed['responsible_name']);
        $this->assertSame("PULATOV AFZAL AHMADJON O'G'LI", $parsed['posted_by_name']);
        $this->assertSame(331, $parsed['telegram_groups']);
        $this->assertSame(54, $parsed['telegram_messages']);
        $this->assertSame('https://crm.zanjeer.uz/queries/queries?filter[search]=TLS04834', $parsed['crm_url']);
    }

    public function test_sales_penalty_names_the_sales_manager_not_the_poster(): void
    {
        $parsed = app(TelegramPenaltyMessageParser::class)->parse(self::SALES);

        $this->assertSame(OperationUser::ROLE_SALES, $parsed['responsible_role']);
        $this->assertSame('BELYAKOVA ANNA VLADIMIROVNA', $parsed['responsible_name']);
        $this->assertSame("SHUKURXONOV ISLOMXON NE'MATULLAXON O'G'LI", $parsed['posted_by_name']);
        $this->assertSame(7, $parsed['repeat_number']);
    }

    public function test_first_penalty_without_anybody_responsible(): void
    {
        $parsed = app(TelegramPenaltyMessageParser::class)->parse(self::NOBODY);

        $this->assertSame('EGS19815', $parsed['request_number']);
        $this->assertSame(1, $parsed['repeat_number']);
        $this->assertNull($parsed['responsible_name']);
        $this->assertNull($parsed['posted_by_name']);
        $this->assertSame(0, $parsed['telegram_groups']);
    }

    /*
     * ------------------------------------------------------------------
     * Who gets it
     * ------------------------------------------------------------------
     */

    public function test_existing_person_is_found_by_name(): void
    {
        $person = $this->person();

        $check = $this->penalty();

        $this->assertSame($person->id, $check->operation_user_id);
        $this->assertSame(1, OperationUser::query()->count());
    }

    public function test_unknown_sales_manager_is_created_as_sales_and_skipped_until_linked(): void
    {
        $check = $this->penalty(text: self::SALES);

        $person = OperationUser::query()->findOrFail($check->operation_user_id);

        $this->assertSame('BELYAKOVA ANNA VLADIMIROVNA', $person->name);
        $this->assertSame(OperationUser::ROLE_SALES, $person->role);
        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_RESPONSIBLE_UNREACHABLE, $check->reason);
        $this->assertSame(3, $check->level);
        $this->assertSame([], $this->messages->calls);
    }

    public function test_penalty_without_anybody_responsible_is_kept_and_not_sent(): void
    {
        $check = $this->penalty(text: self::NOBODY);

        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_RESPONSIBLE_MISSING, $check->reason);
        $this->assertSame('EGS19815', $check->request_number);
        $this->assertSame(0, OperationUser::query()->count());
        $this->assertSame([], $this->messages->calls);
    }

    /*
     * ------------------------------------------------------------------
     * Delivery
     * ------------------------------------------------------------------
     */

    public function test_forwarded_at_once_commented_after_the_batch(): void
    {
        $this->person();

        $check = $this->penalty(repeat: 1);

        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status);

        [, $penalty] = $this->messages->calls[0];
        $this->assertSame('@afzal', $penalty['peer']);
        $this->assertSame('html', $penalty['parse_mode']);
        $this->assertStringStartsWith('🆘 Повторное напоминание №1 по запросу #TLS04834', $penalty['message']);

        /* the burst may not be over yet */
        app(ClientCheckSender::class)->flush($this->telegram);
        $this->assertSame(['forward'], $this->messages->kinds());

        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'send'], $this->messages->kinds());
        /* An operator: Uzbek, and the bot's "2 ч" in Uzbek too. */
        $this->assertSame(
            'U1 PULATOV AFZAL AHMADJON O&#039;G&#039;LI #TLS04834 2 soat',
            $this->messages->sent()[0]['message'],
        );
        $this->assertSame('@afzal', $this->messages->sent()[0]['peer']);
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->refresh()->status);
    }

    /**
     * Several penalties of one person in a burst, different requests too:
     * every one is forwarded, one comment follows - the strongest one's.
     */
    public function test_a_burst_gets_one_comment_the_strongest(): void
    {
        $this->person();

        $first = $this->penalty(repeat: 1, request: 'EGS1');
        Carbon::setTestNow(now()->addSecond());
        $strongest = $this->penalty(repeat: 5, request: 'EGS2');
        Carbon::setTestNow(now()->addSecond());
        $again = $this->penalty(repeat: 2, request: 'EGS1');

        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'forward', 'forward', 'send'], $this->messages->kinds());
        $this->assertSame('U4+ №5', $this->messages->sent()[0]['message']);

        $this->assertSame('U4+ №5', $strongest->refresh()->comment);
        $this->assertSame(3, $strongest->batch_count);
        $this->assertNull($first->refresh()->comment);
        $this->assertNull($again->refresh()->comment);
        $this->assertSame(
            3,
            TelegramClientCheck::query()->where('status', TelegramClientCheckStatus::Sent)->count(),
        );
    }

    /**
     * The case from 2026-10-06: two requests on the top level, the same
     * text twice in a row. Now one comment, the latest one's.
     */
    public function test_on_the_same_level_the_latest_speaks(): void
    {
        $this->person();

        $this->penalty(repeat: 4, request: 'EGS19496');
        Carbon::setTestNow(now()->addSecond());
        $latest = $this->penalty(repeat: 4, request: 'EGS19709');

        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'forward', 'send'], $this->messages->kinds());
        $this->assertSame('U4+ №4', $latest->refresh()->comment);
    }

    /**
     * A penalty on a "forward only" level does not silence another
     * request's comment in the same burst.
     */
    public function test_a_forward_only_level_does_not_silence_the_burst(): void
    {
        $this->person();

        $this->saveRules([], ['roles' => [
            'operation' => ['levels' => [
                ['mode' => 'all', 'phrases' => ['uz' => ['plain' => ['ONE #{request}']]]],
                ['from' => 2, 'mode' => 'forward', 'phrases' => []],
            ]],
            'sales' => ['levels' => [['phrases' => ['ru' => ['plain' => ['x']]]]]],
        ]]);

        $this->penalty(repeat: 1, request: 'R1');
        $this->penalty(repeat: 7, request: 'R7');

        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'forward', 'send'], $this->messages->kinds());
        $this->assertSame('ONE #R1', $this->messages->sent()[0]['message']);
    }

    /*
    |--------------------------------------------------------------------------
    | Language and respect
    |--------------------------------------------------------------------------
    */

    public function test_sales_are_written_to_in_russian(): void
    {
        $this->person('BELYAKOVA ANNA VLADIMIROVNA', [
            'telegram_username' => 'anna',
            'telegram_id' => 777,
            'role' => OperationUser::ROLE_SALES,
        ]);

        $check = $this->penalty(text: str_replace('№7', '№1', self::SALES));
        $this->flushAfterQuiet();

        /* A woman with no mark is on «вы» (owner, 2026-12-09). */
        $this->assertSame('R1R BELYAKOVA ANNA VLADIMIROVNA', $this->messages->sent()[0]['message']);
        $this->assertSame(['language' => 'ru', 'tone' => 'respectful', 'phrase_level' => 0], $check->refresh()->metrics);
    }

    public function test_a_language_picked_on_the_card_beats_the_role(): void
    {
        $this->person(attributes: ['language' => OperationUser::LANGUAGE_RU]);

        $this->penalty();
        $this->flushAfterQuiet();

        $this->assertStringStartsWith('R1 PULATOV', $this->messages->sent()[0]['message']);
    }

    public function test_older_people_get_the_respectful_text(): void
    {
        $this->person(attributes: ['respectful' => true]);

        $this->penalty(repeat: 1, request: 'A1');
        $this->flushAfterQuiet();

        /* From the 2nd on there is no respectful text: the plain one stands in. */
        $this->penalty(repeat: 2, request: 'A2');
        $this->flushAfterQuiet();

        $this->assertSame(
            ['U1R PULATOV AFZAL AHMADJON O&#039;G&#039;LI', 'U2 №2'],
            array_column($this->messages->sent(), 'message'),
        );
    }

    public function test_a_missing_language_borrows_its_own_lower_level_first(): void
    {
        $rules = app(ClientCheckRulesStore::class)->current();

        /* No Russian on the 4th: the 2nd's Russian, not the 4th's Uzbek. */
        $variant = $rules->variant('operation', 3, 'ru', 'plain');
        $this->assertSame(['R2 №{repeat_number}'], $variant['phrases']);
        $this->assertSame(['language' => 'ru', 'tone' => 'plain', 'level' => 1], array_diff_key($variant, ['phrases' => 1]));

        $this->assertSame([0, 1, 2, 3, 3], array_map(fn (int $n) => $rules->levelFor('operation', $n), [1, 2, 3, 4, 9]));
    }

    public function test_the_bot_durations_come_out_in_uzbek(): void
    {
        $this->assertSame('2 soat 3 daqiqa', ClientCheckEscalation::duration('2 ч 3 мин', 'uz'));
        $this->assertSame('1 kun 5 soat', ClientCheckEscalation::duration('1 д 5 ч', 'uz'));
        $this->assertSame('2 ч 3 мин', ClientCheckEscalation::duration('2 ч 3 мин', 'ru'));
        $this->assertSame('—', ClientCheckEscalation::duration(null, 'uz'));
    }

    public function test_different_people_get_separate_comments(): void
    {
        $this->person();
        $this->person('BELYAKOVA ANNA VLADIMIROVNA', [
            'telegram_username' => 'anna',
            'telegram_id' => 777,
            'role' => OperationUser::ROLE_SALES,
        ]);

        $this->penalty();
        $this->penalty(text: self::SALES);

        $this->flushAfterQuiet();

        $peers = array_map(static fn (array $m) => $m['peer'], $this->messages->sent());
        sort($peers);

        $this->assertSame(['@afzal', '@anna'], $peers);
    }

    public function test_falls_back_to_the_telegram_id(): void
    {
        $this->person();

        $this->messages->forwardFailsFor = ['@afzal'];

        $check = $this->penalty();
        $this->flushAfterQuiet();

        $this->assertSame('555', $check->refresh()->peer);
        $this->assertSame(555, $this->messages->sent()[0]['peer']);
    }

    public function test_a_failed_comment_is_retried_without_forwarding_again(): void
    {
        $this->person();

        $this->messages->commentFails = true;

        $check = $this->penalty();
        $this->flushAfterQuiet();

        $this->assertSame(TelegramClientCheckStatus::Failed, $check->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_COMMENT_FAILED, $check->reason);

        $this->messages->commentFails = false;

        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'send'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->refresh()->status);
    }

    /**
     * The people pages read how the last private message went from the
     * person's row, for penalties the same as for report copies.
     */
    public function test_the_delivery_is_recorded_on_the_person(): void
    {
        $person = $this->person();

        $this->messages->forwardFailsFor = ['@afzal', 555];
        $this->penalty();

        $person->refresh();
        $this->assertNull($person->dm_last_sent_at);
        $this->assertStringContainsString('USERNAME_INVALID', (string) $person->dm_last_error);

        $this->messages->forwardFailsFor = [];
        $this->penalty(request: 'TLS00001');

        $person->refresh();
        $this->assertNotNull($person->dm_last_sent_at);
        $this->assertNull($person->dm_last_error);
    }

    /*
    |--------------------------------------------------------------------------
    | Switches
    |--------------------------------------------------------------------------
    */

    public function test_switched_off_penalties_send_nothing_but_are_still_counted(): void
    {
        $this->person();

        TelegramSetting::set(TelegramSetting::CLIENT_CHECKS_ENABLED, false);

        $check = $this->penalty(repeat: 7);
        $this->flushAfterQuiet();

        $this->assertSame([], $this->messages->calls);

        $check->refresh();
        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_DISABLED, $check->reason);
        $this->assertSame(3, $check->level);
        $this->assertNotNull($check->operation_user_id);

        /* Back on: the next one goes out, the old one does not. */
        TelegramSetting::set(TelegramSetting::CLIENT_CHECKS_ENABLED, true);

        $this->penalty(request: 'TLS00002');
        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'send'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->refresh()->status);
    }

    public function test_switching_off_calls_off_a_comment_still_waiting(): void
    {
        $this->person();

        $check = $this->penalty();
        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status);

        TelegramSetting::set(TelegramSetting::CLIENT_CHECKS_ENABLED, false);
        $this->flushAfterQuiet();

        $this->assertSame(['forward'], $this->messages->kinds());

        $check->refresh();
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_DISABLED, $check->reason);
    }

    public function test_without_comments_only_the_forward_goes_out(): void
    {
        $this->person();

        TelegramSetting::set(TelegramSetting::CLIENT_CHECK_COMMENTS_ENABLED, false);

        $check = $this->penalty();
        $this->flushAfterQuiet();
        $this->flushAfterQuiet();

        $this->assertSame(['forward'], $this->messages->kinds());

        $check->refresh();
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_COMMENT_DISABLED, $check->reason);
        $this->assertNull($check->comment);
    }

    /*
    |--------------------------------------------------------------------------
    | Rules saved from the panel
    |--------------------------------------------------------------------------
    */

    private function saveRules(array $levels, array $extra = []): void
    {
        app(ClientCheckRulesStore::class)->save(ClientCheckRules::fromArray([
            'levels' => $levels,
            'batch_quiet_seconds' => 20,
            'max_attempts' => 3,
            'retry_minutes' => 30,
            ...$extra,
        ]));
    }

    public function test_rules_saved_in_the_panel_replace_the_config(): void
    {
        $this->person();

        $this->saveRules([
            ['name' => 'Calm', 'phrases' => ['uz' => ['plain' => ['DB0 {name}']]]],
            ['name' => 'Loud', 'from' => 2, 'phrases' => ['uz' => ['plain' => ['DB1 №{repeat_number}']]]],
        ]);

        $check = $this->penalty(repeat: 9);
        $this->flushAfterQuiet();

        /* Two levels only: №9 is level 1, whatever the config says. */
        $this->assertSame(1, $check->refresh()->level);
        $this->assertSame('DB1 №9', $this->messages->sent()[0]['message']);
    }

    public function test_a_level_removed_after_the_penalty_borrows_the_top_one(): void
    {
        $this->person();

        $check = $this->penalty(repeat: 7);
        $this->assertSame(3, $check->refresh()->level);

        $this->saveRules([
            ['phrases' => ['uz' => ['plain' => ['ONLY {request}']]]],
        ]);

        $this->flushAfterQuiet();

        $this->assertSame('ONLY TLS04834', $this->messages->sent()[0]['message']);
        $this->assertSame(0, $check->refresh()->comment_level);
    }

    /**
     * Rules saved before languages existed: one list of Russian phrases
     * per level, and repeat_from.
     */
    public function test_rules_saved_before_languages_still_read(): void
    {
        $rules = ClientCheckRules::fromArray([
            'levels' => [
                ['phrases' => ['old a']],
                ['repeat_from' => 3, 'phrases' => ['old b']],
            ],
        ]);

        /* ...and, from before the roles were split, both roles get them. */
        foreach (['operation', 'sales'] as $role) {
            $this->assertSame(3, $rules->levels($role)[1]['from']);
            $this->assertSame(['old b'], $rules->levels($role)[1]['phrases']['ru']['plain']);
            $this->assertSame([], $rules->levels($role)[1]['phrases']['uz']['plain']);
            $this->assertSame('all', $rules->levels($role)[1]['mode']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Operators and sales apart
    |--------------------------------------------------------------------------
    */

    private function anna(): OperationUser
    {
        return $this->person('BELYAKOVA ANNA VLADIMIROVNA', [
            'telegram_username' => 'anna',
            'telegram_id' => 777,
            'role' => OperationUser::ROLE_SALES,
        ]);
    }

    public function test_each_role_has_its_own_texts(): void
    {
        $this->person();
        $this->anna();

        $this->saveRules([], ['roles' => [
            'operation' => ['levels' => [['phrases' => ['uz' => ['plain' => ['OPER {request}']]]]]],
            'sales' => ['levels' => [['phrases' => ['ru' => ['plain' => ['SALES {request}']]]]]],
        ]]);

        $this->penalty(request: 'TLS1');
        $this->penalty(text: str_replace('№7', '№1', self::SALES));
        $this->flushAfterQuiet();

        $comments = array_column($this->messages->sent(), 'message');
        sort($comments);

        $this->assertSame(['OPER TLS1', 'SALES LOG00663'], $comments);
    }

    public function test_a_role_switched_off_gets_nothing_the_other_still_does(): void
    {
        $this->person();
        $this->anna();

        TelegramSetting::set(TelegramSetting::CLIENT_CHECKS_SALES_ENABLED, false);

        $sales = $this->penalty(text: self::SALES);
        $operation = $this->penalty();
        $this->flushAfterQuiet();

        $this->assertSame(TelegramClientCheckStatus::Skipped, $sales->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_ROLE_DISABLED, $sales->reason);
        $this->assertSame(TelegramClientCheckStatus::Sent, $operation->refresh()->status);
        $this->assertSame(['@afzal', '@afzal'], array_map(
            static fn (array $call) => $call[1]['peer'],
            $this->messages->calls,
        ));
    }

    public function test_a_level_can_send_nothing_or_only_the_forward(): void
    {
        $this->person();

        $this->saveRules([], ['roles' => [
            'operation' => ['levels' => [
                ['mode' => 'all', 'phrases' => ['uz' => ['plain' => ['ONE']]]],
                ['from' => 2, 'mode' => 'forward', 'phrases' => []],
                ['from' => 3, 'mode' => 'off', 'phrases' => []],
            ]],
            'sales' => ['levels' => [['phrases' => ['ru' => ['plain' => ['x']]]]]],
        ]]);

        $second = $this->penalty(repeat: 2, request: 'R2');
        $third = $this->penalty(repeat: 5, request: 'R5');
        $this->flushAfterQuiet();

        /* №2: forwarded, no comment after it. */
        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Sent, $second->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_FORWARD_ONLY, $second->reason);
        $this->assertNull($second->comment);

        /* №5: nothing at all, kept and counted. */
        $this->assertSame(TelegramClientCheckStatus::Skipped, $third->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_LEVEL_OFF, $third->reason);
        $this->assertSame(2, $third->level);
    }

    /*
    |--------------------------------------------------------------------------
    | Working hours
    |--------------------------------------------------------------------------
    */

    public function test_penalties_outside_working_hours_are_ignored(): void
    {
        $this->person();

        foreach (['08:59:59' => 'outside', '09:00:00' => 'in', '17:59:59' => 'in', '18:00:00' => 'outside', '23:30:00' => 'outside'] as $time => $expected) {
            Carbon::setTestNow('2026-10-02 ' . $time);

            $check = $this->penalty(request: 'H' . str_replace(':', '', $time));

            if ($expected === 'outside') {
                $this->assertSame(TelegramClientCheckStatus::Skipped, $check->refresh()->status, $time);
                $this->assertSame(TelegramClientCheck::REASON_OUTSIDE_HOURS, $check->reason, $time);
            } else {
                $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status, $time);
            }
        }

        /* Two of five went out. */
        $this->assertSame(2, count(array_filter($this->messages->kinds(), fn ($k) => $k === 'forward')));
    }

    public function test_a_failed_forward_is_not_retried_after_hours(): void
    {
        $this->person();

        Carbon::setTestNow('2026-10-02 17:59:00');
        $this->messages->forwardFailsFor = ['@afzal', 555];
        $check = $this->penalty();

        Carbon::setTestNow('2026-10-02 18:01:00');
        $this->messages->forwardFailsFor = [];
        app(ClientCheckSender::class)->flush($this->telegram);

        $this->assertSame([], $this->messages->calls);
        $this->assertSame(TelegramClientCheckStatus::Failed, $check->refresh()->status);
    }

    public function test_working_hours_read_as_saved(): void
    {
        $at = static fn (string $t) => Carbon::parse('2026-10-02 ' . $t, 'Asia/Tashkent');

        /* Saved before hours existed: the default 09:00-18:00. */
        $old = ClientCheckRules::fromArray(['levels' => []]);
        $this->assertSame(['09:00', '18:00'], [$old->workFrom, $old->workTo]);
        $this->assertFalse($old->withinWorkingHours($at('18:00')));

        /* Saved empty: every hour counts. */
        $always = ClientCheckRules::fromArray(['working_hours' => ['from' => null, 'to' => null]]);
        $this->assertTrue($always->withinWorkingHours($at('03:00')));

        /* A night window. */
        $night = ClientCheckRules::fromArray(['working_hours' => ['from' => '22:00', 'to' => '6:00']]);
        $this->assertSame('06:00', $night->workTo);
        $this->assertTrue($night->withinWorkingHours($at('23:15')));
        $this->assertTrue($night->withinWorkingHours($at('05:59')));
        $this->assertFalse($night->withinWorkingHours($at('12:00')));
    }

    /**
     * The office: Mon-Fri 09-18, Saturday 10-16, Sunday off.
     */
    public function test_saturday_has_its_own_hours_and_sunday_is_off(): void
    {
        /* 2026-11-21 is a Saturday, 2026-11-22 a Sunday. */
        $at = static fn (string $t) => Carbon::parse($t, 'Asia/Tashkent');

        /* Saved before the weekend had hours: the office's. */
        $old = ClientCheckRules::fromArray(['working_hours' => ['from' => '09:00', 'to' => '18:00']]);
        $this->assertFalse($old->withinWorkingHours($at('2026-11-21 09:30')));
        $this->assertTrue($old->withinWorkingHours($at('2026-11-21 10:00')));
        $this->assertTrue($old->withinWorkingHours($at('2026-11-21 15:59')));
        $this->assertFalse($old->withinWorkingHours($at('2026-11-21 16:00')));
        $this->assertFalse($old->withinWorkingHours($at('2026-11-22 12:00')));
        $this->assertTrue($old->isDayOff($at('2026-11-22 12:00')));
        $this->assertTrue($old->withinWorkingHours($at('2026-11-23 09:00')));

        /* "No limit" on weekdays does not open Sunday. */
        $always = ClientCheckRules::fromArray(['working_hours' => ['from' => null, 'to' => null]]);
        $this->assertTrue($always->withinWorkingHours($at('2026-11-20 03:00')));
        $this->assertFalse($always->withinWorkingHours($at('2026-11-22 12:00')));

        /* Both days as saved: Saturday off, Sunday open. */
        $saved = ClientCheckRules::fromArray(['working_hours' => [
            'from' => '09:00', 'to' => '18:00',
            'saturday' => null,
            'sunday' => ['from' => '11:00', 'to' => '13:00'],
        ]]);
        $this->assertFalse($saved->withinWorkingHours($at('2026-11-21 12:00')));
        $this->assertTrue($saved->withinWorkingHours($at('2026-11-22 12:00')));
        $this->assertSame(['from' => '11:00', 'to' => '13:00'], $saved->toArray()['working_hours']['sunday']);
    }

    public function test_no_penalty_goes_out_on_sunday(): void
    {
        $this->person();

        Carbon::setTestNow('2026-11-22 12:00:00');
        $check = $this->penalty(request: 'SUN1');

        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_OUTSIDE_HOURS, $check->reason);
        $this->assertSame([], $this->messages->calls);
    }

    /**
     * The shipped defaults: sales get one respectful text on every penalty.
     */
    public function test_sales_get_their_own_respectful_text_by_default(): void
    {
        config()->set('client_checks', require config_path('client_checks.php'));

        $this->anna();

        $this->penalty(text: self::SALES);
        $this->flushAfterQuiet();

        $rules = app(ClientCheckRulesStore::class)->current();

        /* One of several; {address} is left out, she has none. */
        $this->assertContains(
            $this->messages->sent()[0]['message'],
            array_map(
                static fn (string $phrase): string => (string) preg_replace('/,?\h*\{address\}/u', '', $phrase),
                $rules->levels('sales')[0]['phrases']['ru']['respectful'],
            ),
        );
        $this->assertContains('Обновите, пожалуйста, статус', $rules->levels('sales')[0]['phrases']['ru']['respectful']);
        $this->assertSame(
            $rules->levels('sales')[0]['phrases']['ru']['respectful'],
            $rules->levels('sales')[0]['phrases']['ru']['plain'],
        );
    }

    public function test_failed_forwards_stop_after_the_limit(): void
    {
        $this->person();

        $this->messages->forwardFailsFor = ['@afzal', 555];

        $check = $this->penalty();

        foreach (range(1, 4) as $ignored) {
            $this->flushAfterQuiet();
        }

        $this->assertSame(3, $check->refresh()->attempts);
        $this->assertSame(TelegramClientCheck::REASON_FORWARD_FAILED, $check->reason);
        $this->assertSame([], $this->messages->calls);
    }

    public function test_the_same_message_is_handled_once(): void
    {
        $this->person();

        $make = fn () => app(ProcessClientCheckMessage::class)->execute(
            telegram: $this->telegram,
            chatId: self::BOT_CHAT_ID,
            messageId: 42,
            text: self::OPERATION,
        );

        $this->assertNotNull($make());
        $this->assertNull($make());
        $this->assertSame(1, TelegramClientCheck::query()->count());
    }

    /*
     * ------------------------------------------------------------------
     * Level
     * ------------------------------------------------------------------
     */

    public function test_level_follows_the_repeat_number(): void
    {
        $this->person();

        $levels = [];

        foreach ([1, 2, 3, 4, 7] as $i => $repeat) {
            $levels[] = $this->penalty(repeat: $repeat, request: 'R' . $i)->level;
        }

        /* 4 and everything after it is the last level. */
        $this->assertSame([0, 1, 2, 3, 3], $levels);
    }

    public function test_the_same_phrase_is_not_given_twice_in_a_row(): void
    {
        $this->person();

        $indexes = [];

        foreach (range(0, 3) as $i) {
            Carbon::setTestNow(Carbon::parse('2026-09-28 09:00:00')->addDays($i));
            $this->penalty(repeat: 3, request: 'R' . $i);
            $this->flushAfterQuiet();

            $indexes[] = TelegramClientCheck::query()->latest('id')->value('phrase_index');
        }

        for ($i = 1; $i < count($indexes); $i++) {
            $this->assertNotSame($indexes[$i - 1], $indexes[$i]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Auto replies: what the person writes in private
    |--------------------------------------------------------------------------
    */

    private function reply(string $text, int $from = 555): ?string
    {
        return app(ProcessAutoReply::class)->execute(
            telegram: $this->telegram,
            senderId: $from,
            messageId: ++$this->messageId,
            text: $text,
        );
    }

    /** A reaction under our message: its emoji, and whether it means "ok". */
    private function reacted(string $emoji, bool $agrees, int $from = 555): ?string
    {
        return app(ProcessAutoReply::class)->execute(
            telegram: $this->telegram,
            senderId: $from,
            messageId: ++$this->messageId,
            text: $emoji,
            reaction: $agrees,
        );
    }

    /** A penalty forwarded and commented, the messages cleared. */
    private function penaltySent(int $repeat = 1): TelegramClientCheck
    {
        $check = $this->penalty(repeat: $repeat);
        $this->flushAfterQuiet();
        $this->messages->calls = [];

        return $check;
    }

    /**
     * @param array<string, mixed> $override
     */
    private function saveAutoReplies(array $override): void
    {
        $store = app(AutoReplyStore::class);

        $store->save(AutoReplyRules::fromArray([...$store->defaults()->toArray(), ...$override]));
    }

    public function test_a_plus_after_a_penalty_is_thanked_by_how_the_person_is_called(): void
    {
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $check = $this->penaltySent();

        $this->assertSame('Rahmat, Afzal aka', $this->reply('+'));

        $this->assertSame(['send'], $this->messages->kinds());
        $sent = $this->messages->sent()[0];
        $this->assertSame(555, $sent['peer']);
        $this->assertSame('Rahmat, Afzal aka', $sent['message']);
        /* in answer to their message */
        $this->assertSame($this->messageId, $sent['reply_to']['reply_to_msg_id']);

        /* kept on the penalty for the journal */
        $check->refresh();
        $this->assertSame('+', $check->reply_text);
        $this->assertSame('Agreed', $check->reply_kind);
        $this->assertSame('Rahmat, Afzal aka', $check->reply_answer);
        $this->assertNotNull($check->reply_answered_at);
    }

    public function test_ok_to_the_top_level_threat_is_not_thanked(): void
    {
        $this->person();
        $check = $this->penaltySent(repeat: 4);

        $this->assertNull($this->reply('Ok rahmat'));
        $this->assertSame([], $this->messages->kinds());

        /* still kept on the penalty for the journal */
        $check->refresh();
        $this->assertSame('Ok rahmat', $check->reply_text);
        $this->assertNull($check->reply_answer);
    }

    public function test_ok_to_a_lower_level_is_still_thanked(): void
    {
        $this->person();
        $this->penaltySent(repeat: 1);

        $this->assertNotNull($this->reply('ok'));
    }

    public function test_without_an_address_it_is_left_out_with_its_comma(): void
    {
        $this->person();
        $this->penaltySent();

        $this->assertSame('Rahmat', $this->reply('ok'));
    }

    public function test_the_answer_comes_in_the_person_language_and_tone(): void
    {
        $this->anna()->update(['respectful' => true, 'address' => ['ru' => 'Анна Владимировна']]);

        $this->assertSame('Спасибо большое, Анна Владимировна!', $this->reply('Ок👍🏻', from: 777));
    }

    /**
     * Not only after a penalty: any private message of an operator or a
     * sales manager is answered.
     */
    public function test_any_message_of_a_known_person_is_answered(): void
    {
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        $this->assertSame('Rahmat, Afzal aka', $this->reply('hop aka'));

        /* Strangers are not. */
        $this->assertNull($this->reply('+', from: 999));

        $this->assertSame(['send'], $this->messages->kinds());
    }

    /**
     * An answer in a second gives the bot away: "typing…", a pause, then
     * the answer.
     */
    public function test_the_answer_waits_a_moment_typing(): void
    {
        config()->set('auto_replies.reply_delay', ['min' => 0.2, 'max' => 0.3]);

        $this->person();

        $started = microtime(true);

        $this->assertSame('Rahmat', $this->reply('+'));

        $this->assertGreaterThanOrEqual(0.2, microtime(true) - $started);
        $this->assertSame(['typing', 'send'], $this->messages->kinds());
        $this->assertSame('sendMessageTypingAction', $this->messages->calls[0][1]['action']['_']);
    }

    /**
     * Read first, with nothing shown, then "typing…": a 5 s answer gave the
     * bot away (2026-11-24).
     */
    public function test_the_message_is_read_before_typing(): void
    {
        config()->set('auto_replies.reply_read', ['min' => 0.3, 'max' => 0.3]);
        config()->set('auto_replies.reply_delay', ['min' => 0.1, 'max' => 0.1]);

        $this->person();

        $started = microtime(true);

        $this->assertSame('Rahmat', $this->reply('+'));

        $this->assertGreaterThanOrEqual(0.4, microtime(true) - $started);
        $this->assertSame(['typing', 'send'], $this->messages->kinds());
    }

    /**
     * "Доброе утро. Готово": greeted back first, in a reply to theirs, then
     * thanked in a message of its own.
     */
    public function test_a_greeting_is_answered_on_its_own(): void
    {
        $this->person(attributes: ['language' => 'ru', 'address' => ['ru' => 'Анна']]);
        $check = $this->penaltySent();

        $this->assertSame("Доброе утро, Анна!\nСпасибо, Анна", $this->reply('Доброе утро. +'));

        $sent = $this->messages->sent();
        $this->assertSame(['Доброе утро, Анна!', 'Спасибо, Анна'], array_column($sent, 'message'));
        $this->assertSame($this->messageId, $sent[0]['reply_to']['reply_to_msg_id']);
        $this->assertArrayNotHasKey('reply_to', $sent[1]);

        $check->refresh();
        $this->assertSame('Agreed', $check->reply_kind);
        $this->assertSame("Доброе утро, Анна!\nСпасибо, Анна", $check->reply_answer);
    }

    public function test_a_greeting_alone_is_greeted_back_once_a_day(): void
    {
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        $this->assertSame('Va alaykum assalom, Afzal aka!', $this->reply('Assalomu alaykum aka 🙂'));

        /* Greeted already today: another greeting alone gets nothing, an "ok" only its thanks. */
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertNull($this->reply('Salom'));
        $this->assertSame('Rahmat, Afzal aka', $this->reply('Salom, ok'));

        /* The next day, greeted again. */
        Carbon::setTestNow(now()->addDay());
        $this->assertSame('Xayrli tong, Afzal aka!', $this->reply('Xayrli tong'));
    }

    private function openingOn(): void
    {
        /* The tests' day (2026-10-02) is a Friday: these read the usual opening; the Friday one has its own test. */
        config()->set('auto_replies.friday_opening', []);

        $this->saveAutoReplies(['opening' => [
            'enabled' => true,
            'answers' => [
                'uz' => ['plain' => ['Assalomu alaykum, {address}!']],
                'ru' => ['plain' => ['Здравствуйте, {address}!']],
            ],
        ]]);
    }

    public function test_the_day_first_penalty_is_greeted_first(): void
    {
        $this->openingOn();
        $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);

        $check = $this->penalty(repeat: 1);

        $this->assertSame(['send', 'forward'], $this->messages->kinds());
        $this->assertSame('Assalomu alaykum, Afzal aka!', $this->messages->sent()[0]['message']);
        $this->assertSame('@afzal', $this->messages->sent()[0]['peer']);
        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status);

        /* Not before the next one the same day. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addHour());
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->assertSame(['forward'], $this->messages->kinds());

        /* The next day, again. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->assertSame(['send', 'forward'], $this->messages->kinds());
    }

    public function test_an_emptied_cache_does_not_make_a_second_greeting_the_same_day(): void
    {
        $this->openingOn();
        $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);

        $this->penalty(repeat: 1);
        $this->assertSame(['send', 'forward'], $this->messages->kinds());

        /* A deploy runs cache:clear: the "greeted today" mark is gone. */
        Cache::flush();

        $this->messages->calls = [];
        Carbon::setTestNow(now()->addMinutes(30));
        $this->penalty(repeat: 2, request: 'TLS00009');

        $this->assertSame(['forward'], $this->messages->kinds(), 'the penalties already sent today say it is not the first');
    }

    /**
     * 2026-11-13: a day that started without the greeting (by chance) got
     * "Здравствуйте" at 12:10 or 13:05, once a deploy emptied the cache.
     */
    public function test_an_emptied_cache_does_not_greet_in_the_middle_of_a_quiet_day(): void
    {
        $this->openingOn();
        $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);

        config()->set('auto_replies.send_chance.opening', 0);
        $this->penalty(repeat: 1);
        $this->assertSame(['forward'], $this->messages->kinds());

        Cache::flush();
        config()->set('auto_replies.send_chance.opening', 100);

        $this->messages->calls = [];
        Carbon::setTestNow(now()->addHours(3));
        $this->penalty(repeat: 1, request: 'TLS00009');
        $this->assertSame(['forward'], $this->messages->kinds(), 'a penalty already went today: not the first one');

        /* The next day, greeted again. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->penalty(repeat: 1, request: 'TLS00010');
        $this->assertSame(['send', 'forward'], $this->messages->kinds());
    }

    public function test_their_answer_to_our_greeting_is_not_greeted_back(): void
    {
        $this->openingOn();
        $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);

        $this->penalty(repeat: 1);
        $this->messages->calls = [];

        $this->assertNull($this->reply('Va alaykum assalom aka'));
        $this->assertNull($this->reply('Assalomu alaykum'));
        $this->assertSame([], $this->messages->sent());
    }

    public function test_someone_who_greeted_us_first_today_is_not_greeted(): void
    {
        $this->openingOn();
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        $this->reply('Assalomu alaykum');
        $this->messages->calls = [];

        $this->penalty(repeat: 1);
        $this->assertSame(['forward'], $this->messages->kinds());
    }

    /**
     * 2026-11-13: she greeted at 14:39:25, the penalty came while the
     * answer waited its pause, and our "Ассалому алайкум" went first.
     */
    public function test_someone_who_wrote_today_is_not_greeted_before_the_penalty(): void
    {
        $this->openingOn();
        $person = $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);
        $person->update(['last_private_message_at' => now()->subSeconds(40)]);

        $this->penalty(repeat: 1);
        $this->assertSame(['forward'], $this->messages->kinds());

        /* Written yesterday: today's first penalty is greeted. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->penalty(repeat: 1, request: 'TLS00011');
        $this->assertSame(['send', 'forward'], $this->messages->kinds());
    }

    public function test_without_the_opening_the_penalty_goes_alone(): void
    {
        $this->person();

        $this->penalty(repeat: 1);

        $this->assertSame(['forward'], $this->messages->kinds());
    }

    public function test_a_refused_greeting_does_not_hold_the_penalty_up(): void
    {
        $this->openingOn();
        $this->person(attributes: ['older' => true]);
        $this->messages->commentFails = true;

        $check = $this->penalty(repeat: 1);

        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status);

        /*
         * The next penalty does not greet after it: "Здравствуйте" after a
         * penalty already sent reads oddly (2026-11-13). The next day does.
         */
        $this->messages->commentFails = false;
        $this->messages->calls = [];
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->assertSame(['forward'], $this->messages->kinds());

        $this->messages->calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->assertSame(['send', 'forward'], $this->messages->kinds());
    }

    /*
     * ------------------------------------------------------------------
     * The person's own switches for their private chat
     * ------------------------------------------------------------------
     */

    public function test_penalties_switched_off_on_the_card_are_not_sent(): void
    {
        $this->person(attributes: ['penalties_enabled' => false]);

        $check = $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $this->assertSame([], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Skipped, $check->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_PERSON_PENALTIES_OFF, $check->reason);
    }

    public function test_comments_switched_off_on_the_card_leave_the_forward_alone(): void
    {
        $this->person(attributes: ['penalty_comments_enabled' => false]);

        $check = $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->refresh()->status);
        $this->assertSame(TelegramClientCheck::REASON_PERSON_COMMENTS_OFF, $check->reason);
    }

    public function test_greeting_first_switched_off_on_the_card(): void
    {
        $this->openingOn();
        $this->person(attributes: ['greet_first_enabled' => false]);

        $this->penalty(repeat: 1);

        $this->assertSame(['forward'], $this->messages->kinds());
    }

    public function test_auto_replies_switched_off_on_the_card(): void
    {
        $this->person(attributes: ['auto_replies_enabled' => false]);
        $check = $this->penaltySent();

        $this->assertNull($this->reply('+'));
        $this->assertSame([], $this->messages->kinds());

        /* Still kept on the penalty for the journal. */
        $this->assertSame('+', $check->refresh()->reply_text);
    }

    public function test_the_nudge_switched_off_on_the_card(): void
    {
        $this->person(attributes: ['nudge_enabled' => false]);

        $this->ignoredPenalties(2);
        $this->penaltySent(repeat: 3);
        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();

        $this->assertSame([], $this->messages->kinds());
    }

    /*
     * ------------------------------------------------------------------
     * "Это тоже": the same level again soon
     * ------------------------------------------------------------------
     */

    private function followUpOn(): void
    {
        $this->saveAutoReplies(['follow_up' => [
            'enabled' => true,
            'window_minutes' => 60,
            'answers' => ['uz' => ['plain' => ['Bu ham', 'Bunisi ham']], 'ru' => ['plain' => ['Это тоже']]],
            'answers_many' => ['uz' => ['plain' => ['Bular ham']]],
        ]]);
    }

    /** @return list<string> the comments sent, oldest first */
    private function comments(): array
    {
        return array_column($this->messages->sent(), 'message');
    }

    public function test_the_same_level_again_soon_is_this_one_too(): void
    {
        $this->followUpOn();
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        Carbon::setTestNow(now()->addMinutes(10));
        $second = $this->penalty(repeat: 1, request: 'TLS00001');
        $this->flushAfterQuiet();

        Carbon::setTestNow(now()->addMinutes(10));
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->flushAfterQuiet();

        $comments = $this->comments();
        $this->assertCount(3, $comments);
        $this->assertStringStartsWith('U1 ', $comments[0]);
        $this->assertContains($comments[1], ['Bu ham', 'Bunisi ham']);
        /* Not the same follow-up twice in a row. */
        $this->assertContains($comments[2], ['Bu ham', 'Bunisi ham']);
        $this->assertNotSame($comments[1], $comments[2]);

        $second->refresh();
        $this->assertSame($comments[1], $second->comment);
        $this->assertTrue($second->metrics['follow_up']);
        $this->assertSame(TelegramClientCheckStatus::Sent, $second->status);
    }

    public function test_a_burst_after_it_is_these_too(): void
    {
        config(['auto_replies.burst_pause' => ['min' => 0, 'max' => 0]]);
        $this->followUpOn();
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        Carbon::setTestNow(now()->addMinutes(10));
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->penalty(repeat: 1, request: 'TLS00003');
        $this->flushAfterQuiet();

        /*
         * Each penalty of the second wave is followed at once, one by one:
         * "this too", "and this", and the last of three or more closes it
         * with "these all".
         */
        $comments = $this->comments();
        $this->assertCount(4, $comments);
        $this->assertContains($comments[1], ['Bu ham', 'Bunisi ham']);
        $this->assertContains($comments[2], ['Bu ham', 'Bunisi ham']);
        $this->assertSame('Bular ham', $comments[3]);

        /* The comment follows its penalty rather than all of them. */
        $this->assertSame(
            ['send', 'forward', 'send', 'forward', 'send', 'forward', 'send'],
            array_slice($this->messages->kinds(), -7),
        );
    }

    public function test_one_phrase_in_ten_minutes_the_burst_goes_without_words(): void
    {
        config(['auto_replies.burst_pause' => ['min' => 0, 'max' => 0]]);
        config()->set('client_checks.phrase_gap_minutes', 10);
        $this->followUpOn();
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        Carbon::setTestNow(now()->addMinutes(5));
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->penalty(repeat: 1, request: 'TLS00003');
        $this->flushAfterQuiet();

        /* Shadiyeva got five "и эти тоже" at 14:10 (2026-11-23): now the first phrase only. */
        $this->assertCount(1, $this->comments());
        $this->assertSame(3, TelegramClientCheck::query()->where('reason', TelegramClientCheck::REASON_PHRASE_GAP)->count());
        $this->assertSame(4, TelegramClientCheck::query()->where('status', TelegramClientCheckStatus::Sent)->count());

        /* Ten minutes on, words again. */
        Carbon::setTestNow(now()->addMinutes(11));
        $this->penalty(repeat: 1, request: 'TLS00004');
        $this->flushAfterQuiet();

        $this->assertCount(2, $this->comments());
    }

    public function test_a_person_who_said_they_are_ill_gets_only_the_penalties(): void
    {
        $person = $this->person();
        $person->forceFill(['quiet_until' => now()->endOfDay()])->save();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $this->assertSame([], $this->comments());
        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheck::REASON_PERSON_RESTING, TelegramClientCheck::query()->value('reason'));

        /* The next day, words again. */
        Carbon::setTestNow(now()->addDay()->setTime(10, 0));
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->flushAfterQuiet();

        $this->assertCount(1, $this->comments());
    }

    public function test_another_level_or_a_while_later_gets_the_full_phrase(): void
    {
        $this->followUpOn();
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        /* Level 2 says something else. */
        Carbon::setTestNow(now()->addMinutes(10));
        $this->penalty(repeat: 2, request: 'TLS00001');
        $this->flushAfterQuiet();

        /* Level 1 again: the last thing said was level 2's. */
        Carbon::setTestNow(now()->addMinutes(10));
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->flushAfterQuiet();

        /* Level 1 once more, but over the window later. */
        Carbon::setTestNow(now()->addMinutes(61));
        $this->penalty(repeat: 1, request: 'TLS00003');
        $this->flushAfterQuiet();

        $comments = $this->comments();
        $this->assertStringStartsWith('U1 ', $comments[0]);
        $this->assertSame('U2 №2', $comments[1]);
        $this->assertStringStartsWith('U1 ', $comments[2]);
        $this->assertStringStartsWith('U1 ', $comments[3]);
    }

    public function test_without_the_follow_up_the_phrase_goes_again(): void
    {
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();
        Carbon::setTestNow(now()->addMinutes(10));
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->flushAfterQuiet();

        $this->assertStringStartsWith('U1 ', $this->comments()[1]);
    }

    /*
     * ------------------------------------------------------------------
     * Not every time: auto_replies.send_chance
     * ------------------------------------------------------------------
     */

    public function test_an_ok_reaction_is_thanked_and_is_the_penalty_reply(): void
    {
        config([
            'auto_replies.send_chance.reaction' => 100,
            'auto_replies.reactions.answers' => ['uz' => ['🙏'], 'ru' => ['🙏']],
        ]);
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $check = $this->penaltySent();

        /* The kind's answer or one of the reaction answers (emoji and short words). */
        $this->assertContains($this->reacted('🤝', true), ['Rahmat, Afzal aka', '🙏']);

        /* Thanked on its own, not as a reply under the reaction's message. */
        $this->assertSame(['send'], $this->messages->kinds());
        $this->assertArrayNotHasKey('reply_to', $this->messages->sent()[0]);
        $check->refresh();
        $this->assertSame('🤝', $check->reply_text);
        $this->assertNotNull($check->reply_answered_at);
    }

    public function test_an_ok_reaction_is_thanked_only_now_and_then(): void
    {
        config(['auto_replies.send_chance.reaction' => 0]);
        $this->person();
        $check = $this->penaltySent();

        $this->assertNull($this->reacted('👍', true));
        $this->assertSame([], $this->messages->kinds());
        $this->assertSame('👍', $check->refresh()->reply_text);
        $this->assertNotNull(OperationUser::query()->first()->last_private_message_at);
    }

    public function test_another_reaction_is_a_reply_but_is_not_thanked(): void
    {
        config(['auto_replies.send_chance.reaction' => 100]);
        $this->person();
        $check = $this->penaltySent();

        $this->assertNull($this->reacted('👎', false));
        $this->assertSame([], $this->messages->kinds());
        $this->assertSame('👎', $check->refresh()->reply_text);
    }

    public function test_a_reaction_spares_the_nudge(): void
    {
        config(['auto_replies.send_chance.reaction' => 0]);
        $this->person();
        $this->ignoredPenalties(2);
        $third = $this->penaltySent(repeat: 3);

        $this->reacted('🤝', true);
        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();

        $this->assertSame([], $this->messages->kinds());
        $this->assertNull($third->refresh()->nudged_at);
    }

    public function test_a_reaction_of_a_stranger_is_not_taken(): void
    {
        config(['auto_replies.send_chance.reaction' => 100]);
        $this->person();

        $this->assertNull($this->reacted('👍', true, from: 999));
        $this->assertSame([], $this->messages->kinds());
    }

    public function test_the_reaction_update_is_read_once(): void
    {
        $reacted = fn (array $reaction): array => [
            '_' => 'updateMessageReactions',
            'peer' => ['_' => 'peerUser', 'user_id' => 555],
            'msg_id' => 77,
            'reactions' => ['_' => 'messageReactions', 'recent_reactions' => [
                ['_' => 'messagePeerReaction', 'peer_id' => ['_' => 'peerUser', 'user_id' => 555], 'date' => time(), 'reaction' => $reaction],
                ['_' => 'messagePeerReaction', 'my' => true, 'peer_id' => ['_' => 'peerUser', 'user_id' => 1], 'date' => time(), 'reaction' => ['_' => 'reactionEmoji', 'emoticon' => '❤']],
            ]],
        ];

        $reactions = app(MessageReactions::class);
        $heart = ['_' => 'reactionEmoji', 'emoticon' => "❤\u{FE0F}"];

        $this->assertSame(
            ['sender' => 555, 'message' => 77, 'text' => "❤\u{FE0F}", 'agrees' => true],
            $reactions->incoming($reacted($heart)),
        );
        $this->assertNull($reactions->incoming($reacted($heart)));
        $this->assertSame(
            ['sender' => 555, 'message' => 77, 'text' => '👎', 'agrees' => false],
            $reactions->incoming($reacted(['_' => 'reactionEmoji', 'emoticon' => '👎'])),
        );
        $this->assertSame(
            ['sender' => 555, 'message' => 77, 'text' => '[эмодзи]', 'agrees' => true],
            $reactions->incoming($reacted(['_' => 'reactionCustomEmoji', 'document_id' => 1])),
        );
    }

    public function test_the_reaction_update_with_bare_ids_is_read_too(): void
    {
        $update = [
            '_' => 'updateMessageReactions',
            'peer' => 555,
            'msg_id' => 78,
            'reactions' => ['_' => 'messageReactions', 'recent_reactions' => [
                ['_' => 'messagePeerReaction', 'peer_id' => 555, 'date' => time(), 'reaction' => ['_' => 'reactionEmoji', 'emoticon' => '🤝']],
            ]],
        ];

        $reactions = app(MessageReactions::class);

        $this->assertSame(
            ['sender' => 555, 'message' => 78, 'text' => '🤝', 'agrees' => true],
            $reactions->incoming($update),
        );

        /* A group is no one's private answer. */
        $this->assertNull($reactions->incoming([...$update, 'peer' => -100123, 'msg_id' => 79]));
    }

    public function test_a_plus_is_let_pass_when_the_reply_chance_says_so(): void
    {
        config(['auto_replies.send_chance.reply' => 0]);
        $this->person();
        $check = $this->penaltySent();

        $this->assertNull($this->reply('+'));
        $this->assertSame([], $this->messages->kinds());
        $this->assertSame('+', $check->refresh()->reply_text);
        $this->assertNull($check->reply_answered_at);
    }

    public function test_a_greeting_let_pass_is_not_greeted_back_later_that_day(): void
    {
        config(['auto_replies.send_chance.greeting' => 0]);
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        $this->assertNull($this->reply('Assalomu alaykum aka'));

        config(['auto_replies.send_chance.greeting' => 100]);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertNull($this->reply('Salom'));
        $this->assertSame([], $this->messages->kinds());
    }

    public function test_a_day_without_our_greeting_stays_without_it(): void
    {
        config(['auto_replies.send_chance.opening' => 0]);
        $this->openingOn();
        $this->person(attributes: ['older' => true, 'address' => ['uz' => 'Afzal aka']]);

        $this->penalty(repeat: 1);
        $this->assertSame(['forward'], $this->messages->kinds());

        /* Decided for the day: the next penalty does not greet either. */
        config(['auto_replies.send_chance.opening' => 100]);
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addMinutes(30));
        $this->penalty(repeat: 1, request: 'TLS00001');
        $this->assertSame(['forward'], $this->messages->kinds());

        /* Their own greeting is still greeted back. */
        $this->messages->calls = [];
        $this->assertSame('Va alaykum assalom, Afzal aka!', $this->reply('Assalomu alaykum'));

        /* The next day, greeted first again. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addDay());
        $this->penalty(repeat: 1, request: 'TLS00002');
        $this->assertSame(['send', 'forward'], $this->messages->kinds());
    }

    public function test_this_one_too_is_sometimes_the_bare_forward(): void
    {
        config(['auto_replies.send_chance.follow_up' => 0]);
        $this->followUpOn();
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        Carbon::setTestNow(now()->addMinutes(10));
        $second = $this->penalty(repeat: 1, request: 'TLS00001');
        $this->flushAfterQuiet();

        $this->assertCount(1, $this->comments());
        $this->assertStringStartsWith('U1 ', $this->comments()[0]);

        $second->refresh();
        $this->assertSame(TelegramClientCheckStatus::Sent, $second->status);
        $this->assertSame(TelegramClientCheck::REASON_QUIET, $second->reason);
        $this->assertNull($second->comment);
    }

    public function test_a_greeting_before_a_question_is_not_answered(): void
    {
        $this->person();

        $this->assertNull($this->reply('Salom, mashina hali topilmadi'));
        $this->assertSame([], $this->messages->kinds());
    }

    public function test_the_cooldown_keeps_ok_ok_ok_to_one_thanks(): void
    {
        $this->person();

        $this->reply('+');
        $this->reply('ok');
        $this->assertSame(['send'], $this->messages->kinds());

        Carbon::setTestNow(now()->addMinutes(11));
        $this->reply('ok');
        $this->assertSame(['send', 'send'], $this->messages->kinds());
    }

    public function test_a_penalty_reply_is_answered_once_even_inside_the_cooldown(): void
    {
        $this->person();

        /* A "thanks" just now, then a penalty: its reply is still answered. */
        $this->reply('+');
        $check = $this->penaltySent();

        $this->reply('+');
        $this->assertSame(['send'], $this->messages->kinds());
        $this->assertNotNull($check->refresh()->reply_answered_at);

        /* Answered: the next "ok" falls under the cooldown. */
        $this->reply('ok');
        $this->assertSame(['send'], $this->messages->kinds());
        $this->assertSame('+', $check->refresh()->reply_text);
    }

    public function test_only_after_a_penalty_when_the_file_says_so(): void
    {
        $this->saveAutoReplies(['only_after_penalty' => true]);
        $this->person();

        $this->assertNull($this->reply('+'));

        $this->penaltySent();
        $this->assertSame('Rahmat', $this->reply('+'));

        /* Too late after it. */
        $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertNull($this->reply('+'));
    }

    public function test_anything_else_is_kept_on_the_penalty_but_not_answered(): void
    {
        $this->person();
        $check = $this->penaltySent();

        $this->assertNull($this->reply('Mashina hali topilmadi'));
        $check->refresh();
        $this->assertSame('Mashina hali topilmadi', $check->reply_text);
        $this->assertNull($check->reply_kind);
        $this->assertNull($check->reply_answer);

        /* A long message is a conversation, even with an "ok" in it. */
        $this->assertNull($this->reply('ok lekin mashina hali ham topilmadi'));

        $this->assertSame('Rahmat', $this->reply('Bo‘ldi'));
        $this->assertSame('Agreed', $check->refresh()->reply_kind);
    }

    public function test_a_question_a_complaint_or_a_but_is_left_to_a_person(): void
    {
        config()->set('auto_replies.needs_a_person', (require config_path('auto_replies.php'))['needs_a_person']);

        $this->person();
        $check = $this->penaltySent();

        foreach (['ok?', '+ нега штраф', 'ok, лекин', 'ok, уткизиб беринг', 'Хорошо. Но это не верная ставка'] as $text) {
            $this->assertNull($this->reply($text), $text);
        }

        $this->assertSame([], $this->messages->kinds());

        /* Kept on the penalty as its reply (the latest one), with no kind and no answer. */
        $check->refresh();
        $this->assertSame('Хорошо. Но это не верная ставка', $check->reply_text);
        $this->assertNull($check->reply_kind);
        $this->assertNull($check->reply_answered_at);

        /* A plain "ok" after them is still thanked. */
        $this->assertSame('Rahmat', $this->reply('ok'));

        /* A greeting alone is still greeted back, a greeting with a question is not answered. */
        $this->assertNull($this->reply('Salom, nega?'));
    }

    public function test_switched_off_or_muted_nothing_is_answered(): void
    {
        $person = $this->person();

        $this->saveAutoReplies(['enabled' => false]);
        $this->assertNull($this->reply('+'));

        $this->saveAutoReplies(['enabled' => true]);
        $person->update(['dm_enabled' => false]);
        $this->assertNull($this->reply('+'));

        $this->assertSame([], $this->messages->kinds());
    }

    public function test_a_failed_answer_is_tried_again_on_the_next_message(): void
    {
        $this->person();

        $this->messages->commentFails = true;
        $this->assertNull($this->reply('+'));

        $this->messages->commentFails = false;
        $this->assertSame('Rahmat', $this->reply('ok'));
    }

    public function test_the_file_is_what_the_listener_reads(): void
    {
        $this->person();

        $this->saveAutoReplies(['replies' => [
            ['name' => 'Done', 'keywords' => ['qildim'], 'answers' => ['uz' => ['plain' => ['Zo\'r, {request}']]]],
        ]]);

        $file = json_decode((string) file_get_contents(config('auto_replies.path')), true);
        $this->assertSame(['qildim'], $file['replies'][0]['keywords']);

        /* "+" is the defaults' keyword, not the file's. */
        $this->assertNull($this->reply('+'));

        /* Without a penalty, {request} reads "—". */
        $this->assertSame('Zo\'r, —', $this->reply('Qildim'));

        /* Edited by hand, it applies to the next message. */
        Carbon::setTestNow(now()->addHour());
        $file['replies'][0]['answers']['uz']['plain'] = ['Barakalla'];
        file_put_contents(config('auto_replies.path'), json_encode($file));
        $this->assertSame('Barakalla', $this->reply('qildim'));

        /* Broken by hand: nothing is answered, rather than the defaults. */
        Carbon::setTestNow(now()->addHour());
        file_put_contents(config('auto_replies.path'), '{"replies": [');
        $this->assertNotNull(app(AutoReplyStore::class)->error());
        $this->assertNull($this->reply('+'));
    }

    public function test_replies_are_matched_loosely(): void
    {
        $rules = app(AutoReplyStore::class)->current();
        $matcher = new AutoReplyMatcher();

        foreach (['+', '++', '+1', 'OK', 'okkk', 'Ok👍🏻', '👍', 'Хоп', 'ok!', "bo'ldi", 'bo‘ldi', 'boʻldi', 'Hop aka'] as $text) {
            $this->assertSame(0, $matcher->match($rules, $text), $text);
        }

        foreach (['', 'hop', 'okay then', 'nima?', 'kok', 'ok bir ikki uch tort besh'] as $text) {
            $this->assertNull($matcher->match($rules, $text), $text);
        }

        $this->assertSame(['ok', '👍'], AutoReplyMatcher::words('Ok👍🏻!'));
    }

    public function test_the_address_goes_into_penalty_comments_too(): void
    {
        $this->saveRules([['phrases' => ['uz' => ['plain' => ['{address}, narx bering']]]]]);

        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $this->penalty();
        $this->flushAfterQuiet();

        $this->assertSame('Afzal aka, narx bering', $this->messages->sent()[0]['message']);
    }

    public function test_an_address_in_one_language_serves_the_other(): void
    {
        $person = $this->person(attributes: ['address' => ['ru' => 'Афзал']]);

        $this->assertSame('Афзал', $person->addressFor('uz'));
        $this->assertNull($this->person('SOMEONE ELSE', ['telegram_username' => 'x', 'telegram_id' => 1])->addressFor('uz'));
    }

    /**
     * Real answers to "обновите статус" / "Narx berib yubor" (2026-10-06),
     * against the one kind config/auto_replies.php ships with: anything
     * that is an "ok", a "done" or a "will do" is thanked.
     */
    public function test_the_shipped_kinds_read_real_answers(): void
    {
        $rules = AutoReplyRules::fromArray((require config_path('auto_replies.php'))['defaults']);
        $matcher = new AutoReplyMatcher();

        $cases = [
            'обновила' => 'Благодарность',
            'Обновила' => 'Благодарность',
            'Done ✅' => 'Благодарность',
            'Ассалому алайкум Ёпаман акажон узим' => 'Благодарность',
            "Assalomu aleykum xo'p bo'ladi" => 'Благодарность',
            '+' => 'Благодарность',
            'обрабатываю' => 'Благодарность',
            /* For a person to read: no answer. */
            'хали клент билан гаплашолмадим телефонни кутармади .' => null,
            'Ещё ждем ответ от клиента' => null,
            'Aka narx berdimku' => null,
            'буни системада бошка нарх беришди' => null,
            '66 берганди' => null,
            '66 млн перечисления хисобини олинг' => null,
            /* A bare «да» is a yes (2026-11-13), a «да» inside a sentence is not. */
            'Да' => 'Короткое «да»',
            'да но он думает' => null,
        ];

        foreach ($cases as $text => $kind) {
            $index = $matcher->match($rules, $text);

            $this->assertSame($kind, $index !== null ? $rules->name($index) : null, $text);
        }
    }

    /**
     * Greetings as they are really typed (2026-10-13).
     */
    public function test_the_shipped_greetings_read_real_ones(): void
    {
        $rules = AutoReplyRules::fromArray((require config_path('auto_replies.php'))['defaults']);
        $matcher = new AutoReplyMatcher();
        $list = $rules->greetings['list'];

        foreach (['Ассалому алекейкум', 'Ассалому алейкум', 'Assalomu aleykum aka', 'Ассалом', 'Салом алейкум'] as $text) {
            $found = $matcher->greeting($list, $rules->greetings['fillers'], $text);

            $this->assertNotNull($found, $text);
            $this->assertSame('Ассалому алайкум', $list[$found['index']]['name'], $text);
            $this->assertTrue($found['alone'], $text);
        }
    }

    public function test_the_shipped_texts_are_added_to_the_ones_saved_in_the_panel(): void
    {
        config()->set('auto_replies.defaults', (require config_path('auto_replies.php'))['defaults']);
        config()->set('client_checks', require config_path('client_checks.php'));

        $store = app(AutoReplyStore::class);
        $saved = $store->defaults()->toArray();
        $saved['replies'][0]['answers'] = ['ru' => ['plain' => ['Моё спасибо', 'Сэнк ю!']]];
        $saved['replies'][0]['keywords'] = ['+'];
        $store->save(AutoReplyRules::fromArray($saved));

        $penalties = app(ClientCheckRulesStore::class);
        $rules = $penalties->defaults()->toArray();
        $rules['roles']['sales']['levels'][0]['phrases']['ru']['plain'] = ['Моя фраза'];
        $penalties->save(ClientCheckRules::fromArray($rules));

        $this->artisan('telegram:merge-defaults')->assertSuccessful();

        $reply = $store->current()->replies[0];
        $this->assertSame(['Моё спасибо', 'Спасибо, {address}'], array_slice($reply['answers']['ru']['plain'], 0, 2));
        /* No longer shipped (auto_replies.retired): taken out of the saved copy. */
        $this->assertNotContains('Сэнк ю!', $reply['answers']['ru']['plain']);
        $this->assertContains('обрабатываю', $reply['keywords']);

        $sales = $penalties->current()->ladders['sales'][0]['phrases']['ru']['plain'];
        $this->assertSame('Моя фраза', $sales[0]);
        $this->assertContains('обновите статус', $sales);

        /* Run again: nothing twice. */
        $this->artisan('telegram:merge-defaults')->expectsOutput('Added: 0')->assertSuccessful();
    }

    /**
     * "Juma ayyomi muborak bo'lsin" (2026-11-13: one operator wrote it three
     * Fridays in a row and got nothing back but a penalty).
     */
    public function test_a_friday_greeting_is_read_and_wins_over_the_assalom_in_it(): void
    {
        $rules = AutoReplyRules::fromArray((require config_path('auto_replies.php'))['defaults']);
        $matcher = new AutoReplyMatcher();
        $list = $rules->greetings['list'];

        foreach (['Juma ayyom muborak', 'Assalomu alaykum yaxshimisiz aka, Juma ayyomi muborak boʻlsin.', 'Ассалому алайкум, жума муборак!', 'Хайрли жума', 'Assalomu alekum yaxshimisiz aka, Ayyom muborak bulsin.'] as $text) {
            $found = $matcher->greeting($list, $rules->greetings['fillers'], $text);

            $this->assertNotNull($found, $text);
            $this->assertSame('Жума муборак', $list[$found['index']]['name'], $text);
            $this->assertTrue($found['alone'], $text);
        }

        /* "Assalomu alaykum yaxshimisiz aka" is a greeting alone now, greeted back as the owner does. */
        $found = $matcher->greeting($list, $rules->greetings['fillers'], 'Assalomu alaykum yaxshimisiz aka');
        $this->assertSame('Ассалому алайкум', $list[$found['index']]['name']);
        $this->assertTrue($found['alone']);

        /* The shipped greetings keep the ids they had by place: personal answers point at them. */
        $this->assertSame(['gfriday', 'g0', 'g1', 'g2', 'g3', 'g4'], array_column($list, 'id'));
        $this->assertSame(['Жума муборак', 'Утро', 'День', 'Вечер', 'Ассалому алайкум', 'Салом'], array_column($list, 'name'));
    }

    public function test_the_opening_is_a_friday_one_on_fridays_only(): void
    {
        config()->set('auto_replies.friday_opening', (require config_path('auto_replies.php'))['friday_opening']);

        $usual = ['language' => 'uz', 'items' => [['type' => 'text', 'text' => 'Assalomu alaykum']]];

        /* 2026-10-08 is a Thursday. */
        Carbon::setTestNow('2026-10-08 10:00:00');
        $this->assertSame($usual, \App\Application\Telegram\Services\PenaltyOpening::friday($usual, 'uz', 'plain'));

        Carbon::setTestNow('2026-10-09 10:00:00');
        $friday = \App\Application\Telegram\Services\PenaltyOpening::friday($usual, 'uz', 'respectful');
        $this->assertSame('uz', $friday['language']);
        $this->assertContains('Жумангиз муборак булсин!', array_column($friday['items'], 'text'));

        $ru = \App\Application\Telegram\Services\PenaltyOpening::friday($usual, 'ru', 'plain');
        $this->assertSame('ru', $ru['language']);
        $this->assertContains('Здравствуйте! Жума муборак!', array_column($ru['items'], 'text'));

        /* Only the operators who are men (2026-11-13): not the sales, not a woman operator. */
        $this->assertSame($usual, \App\Application\Telegram\Services\PenaltyOpening::friday($usual, 'uz', 'plain', false));

        $who = fn (string $name, string $role = 'operation'): bool => \App\Application\Telegram\Services\PenaltyOpening::wishesFriday(new OperationUser(['name' => $name, 'role' => $role]));
        $this->assertTrue($who("HUSANOV ZUBAYR BOBIR O'G'LI"));
        $this->assertTrue($who('FAYZIYEV ASLIDDIN MUHIDDINOVICH'));
        $this->assertTrue($who('UMAROV MUHIDDIN'));
        $this->assertFalse($who('SHARIFJONOVA HILOLA BAHODIR QIZI'));
        $this->assertFalse($who('KARSHIBAYEVA AZIZA ABDULLAYEVNA'));
        $this->assertFalse($who('JULIJA ROMANOVA'));
        $this->assertFalse($who('KIRTORUN NATALIA'));
        $this->assertFalse($who("ABDUMALIKOV AZAMAT ABDULAZIZ O'G'LI", 'sales'));

        /* None written: the usual opening. */
        config()->set('auto_replies.friday_opening', []);
        $this->assertSame($usual, \App\Application\Telegram\Services\PenaltyOpening::friday($usual, 'uz', 'plain'));
    }

    public function test_a_missing_shipped_greeting_goes_in_at_its_place_and_takes_no_ones_id(): void
    {
        config()->set('auto_replies.defaults', (require config_path('auto_replies.php'))['defaults']);
        config()->set('client_checks', require config_path('client_checks.php'));

        /* A copy saved before the Friday greeting: "Утро" is g0 there, and a personal answer points at it. */
        $store = app(AutoReplyStore::class);
        $saved = $store->defaults()->toArray();
        $saved['greetings']['list'] = array_values(array_filter($saved['greetings']['list'], fn (array $g): bool => $g['name'] !== 'Жума муборак'));
        $saved['greetings']['list'][0]['id'] = 'g0';
        $store->save(AutoReplyRules::fromArray($saved));

        $this->assertSame('Утро', $store->current()->greetings['list'][0]['name']);

        $this->artisan('telegram:merge-defaults')->assertSuccessful();

        $list = $store->current()->greetings['list'];
        $this->assertSame(['Жума муборак', 'Утро'], array_slice(array_column($list, 'name'), 0, 2));
        $this->assertSame('gfriday', $list[0]['id']);
        $this->assertSame('g0', $list[1]['id']);

        /* Not twice. */
        $this->artisan('telegram:merge-defaults')->assertSuccessful();
        $this->assertSame(1, count(array_keys(array_column($store->current()->greetings['list'], 'name'), 'Жума муборак', true)));
    }

    public function test_a_kind_missing_from_the_saved_copy_is_added_and_retired_penalty_texts_are_taken_out(): void
    {
        config()->set('auto_replies.defaults', (require config_path('auto_replies.php'))['defaults']);
        config()->set('client_checks', require config_path('client_checks.php'));

        $store = app(AutoReplyStore::class);
        $saved = $store->defaults()->toArray();
        $saved['replies'] = [$saved['replies'][0]];
        $store->save(AutoReplyRules::fromArray($saved));

        $penalties = app(ClientCheckRulesStore::class);
        $rules = $penalties->defaults()->toArray();
        $rules['roles']['operation']['levels'][3]['phrases']['uz']['plain'] = ['Моя фраза', 'Нима килай, бошкага олайми?', 'Хеч булмаса «+» ёзиб куй, {address}'];
        $penalties->save(ClientCheckRules::fromArray($rules));

        /* The "at least write +" nudges of an older copy, however they were copied (2026-11-13). */
        $saved = $store->current()->toArray();
        $saved['silence']['answers']['ru']['plain'][] = 'Хотя бы «+» напишите';
        $saved['silence']['answers']['uz']['plain'][] = 'Хеч булмаса + ёзиб куйинг';
        $store->save(AutoReplyRules::fromArray($saved));

        $this->assertCount(1, $store->current()->replies);

        $this->artisan('telegram:merge-defaults')->assertSuccessful();

        $this->assertSame(
            ['Благодарность', 'Короткое «да»', 'Объяснение'],
            array_column($store->current()->replies, 'name'),
        );

        $level = $penalties->current()->ladders['operation'][3]['phrases']['uz']['plain'];
        $this->assertContains('Моя фраза', $level);
        $this->assertNotContains('Нима килай, бошкага олайми?', $level);
        $this->assertNotContains('Булмаса айт, бошкага утказаман', $level);
        $this->assertContains('Бошкага берайми?', $level);

        /* No "+" asked for anywhere: penalties, nudges. */
        foreach ($penalties->current()->ladders as $levels) {
            foreach ($levels as $step) {
                foreach ($step['phrases'] as $tones) {
                    foreach ($tones as $texts) {
                        foreach ($texts as $text) {
                            $this->assertStringNotContainsString('+', $text);
                        }
                    }
                }
            }
        }
        foreach ($store->current()->silence['answers'] as $tones) {
            foreach ($tones as $texts) {
                foreach ($texts as $text) {
                    $this->assertStringNotContainsString('+', $text);
                }
            }
        }

        /* Run again: nothing twice. */
        $this->artisan('telegram:merge-defaults')->expectsOutput('Added: 0')->assertSuccessful();
        $this->assertCount(3, $store->current()->replies);
    }

    public function test_the_answers_real_operators_give_are_read(): void
    {
        $rules = AutoReplyRules::fromArray((require config_path('auto_replies.php'))['defaults']);
        $matcher = new AutoReplyMatcher();
        $name = fn (string $text): ?string => ($i = $matcher->match($rules, $text)) === null ? null : $rules->replies[$i]['name'];

        foreach (['Нарх бердим', 'бунга нарх берилган', 'Караяпмиз ака', 'Кидираябман', 'тамом', 'Сделано', 'принято', 'Narx berildi', '🫡', '🤝'] as $text) {
            $this->assertSame('Благодарность', $name($text), $text);
        }

        foreach (['да', 'Ха', 'DA'] as $text) {
            $this->assertSame('Короткое «да»', $name($text), $text);
        }

        /* Only alone: a "да" inside an explanation is no "yes". */
        $this->assertNull($name('да но клиент ещё думает над ценой'));

        foreach (['Груза нет', 'Анна не берет трубку', 'Мошина йук', 'клиент не берет трубку'] as $text) {
            $this->assertSame('Объяснение', $name($text), $text);
        }
    }

    public function test_a_star_takes_any_ending_and_a_kind_may_allow_longer_messages(): void
    {
        $rules = AutoReplyRules::fromArray([
            'max_words' => 3,
            'replies' => [
                ['name' => 'Client', 'max_words' => 8, 'keywords' => ['клиент*'], 'answers' => ['uz' => ['plain' => ['x']]]],
                ['name' => 'Ok', 'keywords' => ['ok'], 'answers' => ['uz' => ['plain' => ['x']]]],
            ],
        ]);
        $matcher = new AutoReplyMatcher();

        $this->assertSame(0, $matcher->match($rules, 'клиент трубку не берет пока что'));
        $this->assertSame(0, $matcher->match($rules, 'Ждём клиента'));
        /* the start of a word, not the middle */
        $this->assertNull($matcher->match($rules, 'суперклиент'));
        /* "ok" keeps the file's 3 words */
        $this->assertSame(1, $matcher->match($rules, 'ok aka'));
        $this->assertNull($matcher->match($rules, 'ok aka hozir qilaman'));
        /* ё/е and Uzbek Cyrillic marks do not count */
        $this->assertSame(['еще', 'кутаман'], AutoReplyMatcher::words('Ещё қутаман'));
    }

    /*
    |--------------------------------------------------------------------------
    | The nudge when nobody answers
    |--------------------------------------------------------------------------
    */

    private function nudge(): void
    {
        Cache::flush();
        app(NudgeSilentClientChecks::class)->execute($this->telegram);
    }

    /**
     * $count penalties to the same person, each forwarded and commented a
     * few minutes apart; the messages cleared.
     */
    private function ignoredPenalties(int $count): TelegramClientCheck
    {
        for ($i = 1; $i <= $count; $i++) {
            $check = $this->penaltySent(repeat: $i);
            Carbon::setTestNow(now()->addMinutes(3));
        }

        return $check;
    }

    /*
    |--------------------------------------------------------------------------
    | The call by name: "Зуба" when a penalty stays unanswered
    |--------------------------------------------------------------------------
    */

    private function ping(): void
    {
        app(\App\Application\Telegram\Actions\PingSilentByName::class)->execute($this->telegram);
    }

    public function test_an_unanswered_penalty_gets_the_name_alone_once(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);

        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $check = $this->penaltySent();

        /* Not yet: under 20 minutes. */
        Carbon::setTestNow(now()->addMinutes(19));
        $this->ping();
        $this->assertSame([], $this->messages->kinds());

        Carbon::setTestNow(now()->addMinutes(2));
        $this->ping();
        $this->ping();

        $this->assertSame(['send'], $this->messages->kinds());
        $this->assertContains($this->messages->sent()[0]['message'], ['Afzal aka', 'Afzal aka?']);

        $check->refresh();
        $this->assertNotNull($check->pinged_at);
        $this->assertContains($check->ping_text, ['Afzal aka', 'Afzal aka?']);
    }

    public function test_the_own_call_of_the_card_comes_before_the_address(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);

        $this->person(attributes: [
            'address' => ['uz' => 'Afzal aka'],
            'personal_answers' => ['ping' => ['only' => false, 'items' => [['type' => 'text', 'text' => 'Пулатов']]]],
        ]);
        $this->penaltySent();

        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();

        $this->assertSame('Пулатов', $this->messages->sent()[0]['message']);
    }

    public function test_a_nickname_to_one_on_vy_goes_once_in_a_hundred(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);
        config()->set('client_checks.name_ping.max_per_day', 10);
        $this->at('09:00:00');

        /*
         * "Бабуля!" went to Xosiyat almost every day, "Уми" to Umida
         * (owner, 2026-11-26): to one on «вы», "Имя опа" / "Имя ака" instead.
         */
        $person = $this->person(attributes: [
            'older' => true,
            'personal_answers' => ['ping' => ['only' => false, 'items' => [['type' => 'text', 'text' => 'Афзалжон!'], ['type' => 'text', 'text' => 'Афзалжон']]]],
        ]);
        $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertContains($this->messages->sent()[0]['message'], ['Афзал ака', 'Афзал ака?']);

        /* A hundred penalties since, none with a nickname: it may go once. */
        $old = TelegramClientCheck::query()->firstOrFail();

        for ($i = 1; $i <= PingSilentByName::PLAYFUL_EVERY; $i++) {
            $old->replicate()->fill([
                'telegram_message_id' => 900000 + $i,
                'comment' => null,
                'ping_text' => null,
                'sent_at' => now()->subDays(2),
            ])->save();
        }

        Carbon::setTestNow(now()->addHours(3));
        $this->penaltySent(repeat: 2);
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertContains($this->messages->sent()[0]['message'], ['Афзалжон!', 'Афзалжон']);

        /* And not the next time. */
        Carbon::setTestNow(now()->addHours(3));
        $this->penaltySent(repeat: 3);
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertContains($this->messages->sent()[0]['message'], ['Афзал ака', 'Афзал ака?']);
        $this->assertSame(3, $person->clientChecks()->whereNotNull('ping_text')->count());
    }

    public function test_no_call_without_a_name_after_an_answer_or_when_switched_off(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);

        /* No address and no call of their own: never the CRM's full name. */
        $person = $this->person();
        $check = $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame([], $this->messages->kinds());
        $this->assertNotNull($check->refresh()->pinged_at);
        $this->assertNull($check->ping_text);

        /* Answered ("+"): nothing to wake. */
        $person->update(['address' => ['uz' => 'Afzal aka']]);
        Carbon::setTestNow(now()->addHours(3));
        $this->penaltySent();
        $this->reply('+');
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame([], $this->messages->kinds());

        /* Nudges switched off on the card. */
        $person->update(['nudge_enabled' => false]);
        Carbon::setTestNow(now()->addHours(3));
        $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame([], $this->messages->kinds());
    }

    public function test_at_most_twice_a_day_and_two_hours_apart(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);

        $this->at('09:00:00');
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        /* Counted on the penalties: sending a penalty clears the fake's list of messages. */
        $calls = fn (): int => TelegramClientCheck::query()->whereNotNull('ping_text')->count();

        $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame(1, $calls());

        /* An hour later another unanswered penalty: too soon after the first call. */
        Carbon::setTestNow(now()->addHour());
        $this->penaltySent(repeat: 2);
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame(1, $calls());

        /* Past the gap, still in its window: the second call. */
        Carbon::setTestNow(now()->addMinutes(60));
        $this->ping();
        $this->assertSame(2, $calls());

        /* The day's two are used up. */
        Carbon::setTestNow(now()->addHours(2));
        $this->penaltySent(repeat: 3);
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();
        $this->assertSame(2, $calls());
    }

    public function test_the_call_by_name_can_be_switched_off(): void
    {
        /* No greeting first (a 50% chance): the comment goes at once. */
        config()->set('auto_replies.send_chance.opening', 0);

        config()->set('client_checks.name_ping.enabled', false);

        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $this->penaltySent();
        Carbon::setTestNow(now()->addMinutes(21));
        $this->ping();

        $this->assertSame([], $this->messages->kinds());
    }

    public function test_the_third_ignored_penalty_is_nudged(): void
    {
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);

        /* Two ignored: not yet. */
        $this->ignoredPenalties(2);
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        $third = $this->penaltySent(repeat: 3);

        /* Not glued to the comment. */
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();
        $this->nudge();

        $this->assertSame(['send'], $this->messages->kinds());
        $sent = $this->messages->sent()[0];
        $this->assertSame('@afzal', $sent['peer']);
        $this->assertSame('Javob kutyapman, Afzal aka', $sent['message']);

        $third->refresh();
        $this->assertNotNull($third->nudged_at);
        $this->assertSame('Javob kutyapman, Afzal aka', $third->nudge_text);

        /* The count starts over: two more are not enough. */
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addMinute());
        $this->ignoredPenalties(2);
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        $this->penaltySent();
        $this->nudge();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();
        $this->assertSame(['send'], $this->messages->kinds());
    }

    public function test_uzbek_goes_out_in_cyrillic_and_only_the_uzbek_part(): void
    {
        config()->set('auto_replies.uz_script', 'cyrillic');

        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $this->ignoredPenalties(2);
        $third = $this->penaltySent(repeat: 3);

        $this->nudge();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();

        $this->assertSame('Жавоб кутяпман, Афзал ака', $this->messages->sent()[0]['message']);

        /* The request number and the CRM status are not Uzbek: they stay as they are. */
        $text = app(\App\Application\Telegram\Services\ClientCheckEscalation::class)
            ->render("Zo'r, {request}, {address}", $third, $third->operationUser, 'uz');

        $this->assertStringStartsWith('Зур, ', $text);
        $this->assertStringContainsString((string) $third->request_number, $text);
        $this->assertStringContainsString('Афзал ака', $text);

        /* Russian is never touched, and the old Latin output is one config line away. */
        $this->assertSame('Спасибо, Ali', app(\App\Application\Telegram\Services\ClientCheckEscalation::class)->render('Спасибо, {address}', $third, $third->operationUser->setAttribute('address', ['ru' => 'Ali']), 'ru'));

        config()->set('auto_replies.uz_script', 'latin');
        $this->assertSame("Zo'r", app(\App\Application\Telegram\Services\ClientCheckEscalation::class)->render("Zo'r", $third, $third->operationUser, 'uz'));
    }

    public function test_the_nudge_waits_for_the_comment_to_be_read(): void
    {
        $this->person();
        $this->ignoredPenalties(2);
        $third = $this->penaltySent(repeat: 3);
        $this->messages->read = false;

        /* Unread, however long: not ignored. */
        foreach ([3, 10, 30] as $minutes) {
            Carbon::setTestNow(now()->addMinutes($minutes));
            $this->nudge();
        }

        $this->assertSame([], $this->messages->kinds());
        $this->assertNull($third->refresh()->seen_at);

        /* Read: the silence is counted from here. */
        $this->messages->read = true;
        $this->nudge();
        $this->assertNotNull($third->refresh()->seen_at);
        $this->assertSame([], $this->messages->kinds());

        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();
        $this->assertSame(['send'], $this->messages->kinds());
    }

    public function test_a_read_mark_that_cannot_be_fetched_is_not_a_nudge(): void
    {
        $this->person();
        $this->ignoredPenalties(2);
        $this->penaltySent(repeat: 3);
        $this->messages->readFails = true;

        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());
    }

    public function test_a_reply_after_the_read_spares_the_nudge(): void
    {
        $this->person();
        $this->ignoredPenalties(2);
        $third = $this->penaltySent(repeat: 3);
        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();

        /* "беринг" a minute after the read. */
        Carbon::setTestNow(now()->addMinute());
        OperationUser::query()->update(['last_private_message_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->nudge();

        $this->assertSame([], $this->messages->kinds());
        $this->assertNull($third->refresh()->nudged_at);
    }

    public function test_any_message_of_theirs_starts_the_count_over(): void
    {
        $this->person();
        $this->ignoredPenalties(2);

        /* Not something we answer - still not silence. */
        $this->reply('mashina hali topilmadi, kutyapmiz, keyin aytaman albatta sizga');
        $this->messages->calls = [];
        Carbon::setTestNow(now()->addMinute());

        $this->ignoredPenalties(2);
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        $this->ignoredPenalties(1);

        /* Read now, and silent for the two minutes after. */
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        Carbon::setTestNow(now()->addMinutes(3));
        $this->nudge();
        $this->assertSame(['send'], $this->messages->kinds());
    }

    public function test_a_backlog_is_not_nudged(): void
    {
        $this->person();
        $this->ignoredPenalties(3);

        /* The listener was down: the comment is long past. */
        Carbon::setTestNow(now()->addHours(2));
        $this->nudge();

        $this->assertSame([], $this->messages->kinds());
    }

    public function test_no_nudge_when_switched_off_or_after_hours(): void
    {
        $this->person();

        $this->saveAutoReplies(['silence' => ['enabled' => false, 'after_penalties' => 3, 'answers' => []]]);
        $this->ignoredPenalties(3);
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());

        /* On again, but past 18:00. */
        app(AutoReplyStore::class)->reset();
        $this->at('17:50:00');
        $this->ignoredPenalties(3);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->nudge();
        $this->assertSame([], $this->messages->kinds());
    }

    /*
     * ------------------------------------------------------------------
     * GIFs and voice messages
     * ------------------------------------------------------------------
     */

    /**
     * A file in the media folder, as AutoReplyMedia::store() names it.
     */
    private function mediaFile(string $extension, string $contents = 'x'): string
    {
        $directory = storage_path('framework/testing/auto-replies-media');
        config()->set('auto_replies.media_path', $directory);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $file = bin2hex(random_bytes(12)) . '.' . $extension;
        file_put_contents($directory . DIRECTORY_SEPARATOR . $file, $contents);

        return $file;
    }

    public function test_a_gif_may_be_the_answer_but_not_a_voice_in_another_language(): void
    {
        $this->person();
        $gif = $this->mediaFile('mp4', Mp4InfoTest::mp4(480, 270, 1000, 2400));
        $voiceRu = $this->mediaFile('ogg');

        $this->saveAutoReplies(['replies' => [[
            'name' => 'Thanks',
            'keywords' => ['ok'],
            'answers' => [],
            'media' => ['gifs' => [['file' => $gif, 'name' => 'clap.mp4']], 'voices' => ['ru' => [['file' => $voiceRu, 'name' => 'spasibo.ogg']]]],
        ]]]);

        /* An Uzbek operator: no Russian voice, the GIF is all there is. */
        $this->assertSame('GIF · clap.mp4', $this->reply('ok'));

        [$kind, $params] = $this->messages->calls[0];
        $this->assertSame('media', $kind);
        $this->assertSame(555, $params['peer']);
        $this->assertSame('inputMediaUploadedDocument', $params['media']['_']);
        $this->assertSame('video/mp4', $params['media']['mime_type']);
        $this->assertSame('documentAttributeAnimated', $params['media']['attributes'][1]['_']);

        /* With zero for these Telegram shows a plain video, not a GIF. */
        $video = $params['media']['attributes'][0];
        $this->assertSame('documentAttributeVideo', $video['_']);
        $this->assertSame([480, 270, 3], [$video['w'], $video['h'], $video['duration']]);
        $this->assertSame('animation.mp4', $params['media']['attributes'][2]['file_name']);
    }

    public function test_a_voice_goes_as_a_voice_message(): void
    {
        $this->person(attributes: ['language' => 'ru']);
        $voice = $this->mediaFile('ogg');

        $this->saveAutoReplies(['replies' => [[
            'name' => 'Thanks',
            'keywords' => ['ok'],
            'answers' => [],
            'media' => ['gifs' => [], 'voices' => ['ru' => [['file' => $voice, 'name' => 'spasibo.ogg']]]],
        ]]]);

        $this->assertSame('🎤 spasibo.ogg', $this->reply('ok'));

        $media = $this->messages->calls[0][1]['media'];
        $this->assertSame('audio/ogg', $media['mime_type']);
        $this->assertTrue($media['attributes'][0]['voice']);
    }

    /**
     * A GIF picked in Telegram: the preview on disk, the document it goes as.
     *
     * @return array{file: string, name: string, telegram: array{id: string, access_hash: string, file_reference: string}}
     */
    private function telegramGif(): array
    {
        return [
            'file' => $this->mediaFile('mp4', Mp4InfoTest::mp4(320, 240, 1000, 2000)),
            'name' => 'ok',
            /* Past 2^53: JavaScript would round it, the rules keep strings. */
            'telegram' => ['id' => '9007199254740993', 'access_hash' => '-42', 'file_reference' => base64_encode('old')],
        ];
    }

    public function test_a_gif_from_telegram_goes_as_that_document(): void
    {
        $this->person();
        $gif = $this->telegramGif();

        $this->saveAutoReplies(['replies' => [[
            'name' => 'Thanks',
            'keywords' => ['ok'],
            'answers' => [],
            'media' => ['gifs' => [$gif], 'voices' => []],
        ]]]);

        $this->messages->savedGifs = [
            ['_' => 'document', 'id' => 9007199254740993, 'access_hash' => -42, 'file_reference' => 'fresh'],
        ];

        $this->assertSame('GIF · ok', $this->reply('ok'));

        [$kind, $params] = $this->messages->calls[0];
        $this->assertSame('media', $kind);
        $this->assertSame(
            ['_' => 'inputMediaDocument', 'id' => [
                '_' => 'inputDocument', 'id' => 9007199254740993, 'access_hash' => -42, 'file_reference' => 'fresh',
            ]],
            $params['media'],
        );
    }

    public function test_a_greeting_may_be_answered_with_a_gif(): void
    {
        $this->person();
        $gif = $this->telegramGif();

        $this->saveAutoReplies(['greetings' => [
            'enabled' => true,
            'fillers' => [],
            'list' => [
                ['keywords' => ['salom'], 'answers' => [], 'media' => ['gifs' => [$gif], 'voices' => []]],
            ],
        ]]);

        $this->messages->savedGifs = [
            ['_' => 'document', 'id' => 9007199254740993, 'access_hash' => -42, 'file_reference' => 'fresh'],
        ];

        $this->assertSame('GIF · ok', $this->reply('Salom'));
        $this->assertSame(['media'], $this->messages->kinds());
        $this->assertSame($this->messageId, $this->messages->calls[0][1]['reply_to']['reply_to_msg_id']);
    }

    public function test_a_telegram_gif_no_longer_saved_is_saved_again(): void
    {
        $this->person();
        $gif = $this->telegramGif();

        $this->saveAutoReplies(['replies' => [[
            'name' => 'Thanks',
            'keywords' => ['ok'],
            'answers' => [],
            'media' => ['gifs' => [$gif], 'voices' => []],
        ]]]);

        $this->assertSame('GIF · ok', $this->reply('ok'));

        $this->assertSame(['save_gif', 'media'], $this->messages->kinds());
        $this->assertSame('old', $this->messages->calls[1][1]['media']['id']['file_reference']);
        $this->assertSame(9007199254740993, $this->messages->calls[1][1]['media']['id']['id']);
    }

    public function test_a_telegram_gif_refused_goes_as_its_file(): void
    {
        $this->person();
        $gif = $this->telegramGif();

        $this->saveAutoReplies(['replies' => [[
            'name' => 'Thanks',
            'keywords' => ['ok'],
            'answers' => [],
            'media' => ['gifs' => [$gif], 'voices' => []],
        ]]]);

        $this->messages->documentFails = true;

        $this->assertSame('GIF · ok', $this->reply('ok'));
        $this->assertSame('inputMediaUploadedDocument', $this->messages->calls[1][1]['media']['_']);
    }

    /*
     * ------------------------------------------------------------------
     * Personal answers
     * ------------------------------------------------------------------
     */

    public function test_a_personal_voice_goes_with_the_penalty_instead_of_the_phrase(): void
    {
        $voice = $this->mediaFile('ogg');

        $this->saveRules([
            ['phrases' => ['uz' => ['plain' => ['ONE {request}']]]],
            ['from' => 2, 'phrases' => ['uz' => ['plain' => ['TWO {request}']]]],
        ]);

        $this->person(attributes: ['personal_answers' => [
            PersonalAnswers::penaltySlot(1) => ['only' => true, 'items' => [['type' => 'voice', 'file' => $voice, 'name' => 'afzal-2.ogg']]],
        ]]);

        /* The first penalty: nothing of his own there, the shared phrase. */
        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();
        $this->assertSame('ONE TLS04834', $this->messages->sent()[0]['message']);

        /* The second: his voice, and only it. */
        $this->messages->calls = [];
        $check = $this->penalty(repeat: 2, request: 'TLS04835');
        $this->flushAfterQuiet();

        $this->assertSame(['forward', 'media'], $this->messages->kinds());
        $this->assertSame('audio/ogg', $this->messages->calls[1][1]['media']['mime_type']);

        $check->refresh();
        $this->assertSame(TelegramClientCheckStatus::Sent, $check->status);
        $this->assertSame('🎤 afzal-2.ogg', $check->comment);
        $this->assertSame(1, $check->comment_level);
        $this->assertTrue($check->metrics['personal']);
    }

    public function test_a_personal_text_answers_a_kind_in_the_persons_words(): void
    {
        $this->person(attributes: [
            'address' => ['uz' => 'Afzal aka'],
            'personal_answers' => [
                PersonalAnswers::replySlot(app(AutoReplyStore::class)->current()->replies[0]['id']) => [
                    'only' => true,
                    'items' => [['type' => 'text', 'text' => 'Zo\'r, {address}!']],
                ],
            ],
        ]);

        $this->assertSame('Zo\'r, Afzal aka!', $this->reply('ok'));
    }

    public function test_a_personal_good_morning_may_be_a_voice(): void
    {
        $voice = $this->mediaFile('ogg');
        $greetings = app(AutoReplyStore::class)->current()->greetings['list'];
        $morning = collect($greetings)->first(fn (array $g): bool => in_array('xayrli tong', array_map('mb_strtolower', $g['keywords']), true));

        $this->person(attributes: ['personal_answers' => [
            PersonalAnswers::greetingSlot($morning['id']) => ['only' => true, 'items' => [['type' => 'voice', 'file' => $voice, 'name' => 'tong.ogg']]],
        ]]);

        $this->assertSame('🎤 tong.ogg', $this->reply('Xayrli tong'));
        $this->assertContains('media', $this->messages->kinds());
    }

    public function test_personal_answers_join_the_shared_ones_unless_only_theirs(): void
    {
        $person = $this->person(attributes: ['personal_answers' => [
            'silence' => ['only' => false, 'items' => [['type' => 'text', 'text' => 'MINE']]],
        ]]);

        $shared = ['language' => 'uz', 'items' => [['type' => 'text', 'text' => 'SHARED']]];
        $personal = app(PersonalAnswers::class);

        $this->assertSame(['SHARED', 'MINE'], array_column($personal->merge($shared, $person, 'silence')['items'], 'text'));

        $person->update(['personal_answers' => ['silence' => ['only' => true, 'items' => [['type' => 'text', 'text' => 'MINE']]]]]);

        $this->assertSame(['MINE'], array_column($personal->merge($shared, $person->refresh(), 'silence')['items'], 'text'));
        $this->assertSame('uz', $personal->merge($shared, $person, 'silence')['items'][0]['language']);

        /* Nothing of theirs for this one: as it was. */
        $this->assertSame($shared, $personal->merge($shared, $person, PersonalAnswers::penaltySlot(0)));
    }

    public function test_personal_answers_from_a_hand_edit_are_not_trusted(): void
    {
        $voice = $this->mediaFile('ogg');

        $clean = PersonalAnswers::sanitize([
            'penalty:0' => ['items' => [
                ['type' => 'voice', 'file' => '../../.env'],
                ['type' => 'voice', 'file' => $voice],
                ['type' => 'text', 'text' => '   '],
            ]],
            'somewhere' => ['items' => [['type' => 'text', 'text' => 'x']]],
            'silence' => ['items' => []],
        ]);

        $this->assertSame(['penalty:0'], array_keys($clean));
        $this->assertSame([['type' => 'voice', 'file' => $voice, 'name' => $voice]], $clean['penalty:0']['items']);
    }

    public function test_personal_media_is_kept_by_the_prune(): void
    {
        $voice = $this->mediaFile('ogg');

        $this->person(attributes: ['personal_answers' => [
            'silence' => ['items' => [['type' => 'voice', 'file' => $voice, 'name' => 'v.ogg']]],
        ]]);

        $this->assertSame([$voice], app(PersonalAnswers::class)->mediaFiles());
    }

    public function test_new_penalty_phrases_are_added_to_the_saved_rules(): void
    {
        config()->set('client_checks', require config_path('client_checks.php'));

        $this->saveRules([], ['roles' => [
            'operation' => ['levels' => [
                ['phrases' => ['uz' => ['plain' => ['MY OWN']]]],
                ['from' => 4, 'phrases' => ['uz' => ['plain' => ['Нима килай, бошкага олайми?']]]],
            ]],
        ]]);

        (require database_path('migrations/2026_10_09_120000_add_penalty_phrase_variants.php'))->up();

        $levels = app(ClientCheckRulesStore::class)->current()->levels('operation');

        /* Theirs first, then the new ones; the old default not twice, not brought back where it was removed. */
        $this->assertSame('MY OWN', $levels[0]['phrases']['uz']['plain'][0]);
        $this->assertNotContains('Нарх бериб юбор, {status_limit} вакт утди', $levels[0]['phrases']['uz']['plain']);
        $this->assertContains('Нарх ташла, {status_limit} булди', $levels[0]['phrases']['uz']['plain']);
        $this->assertSame(1, count(array_keys($levels[1]['phrases']['uz']['plain'], 'Нима килай, бошкага олайми?', true)));
        /* The first phrase of a set is the old default the migration skips: the next one is the first new. */
        $this->assertContains('Ёпасанми ёки бошкага берайми?', $levels[1]['phrases']['uz']['plain']);
    }

    public function test_media_names_from_a_hand_edit_are_not_trusted(): void
    {
        $rules = AutoReplyRules::fromArray(['replies' => [[
            'keywords' => ['ok'],
            'media' => ['gifs' => [['file' => '../../.env'], ['file' => 'abc.gif']], 'voices' => ['uz' => [['file' => str_repeat('a', 24) . '.mp3']]]],
        ]]]);

        $this->assertSame([], $rules->mediaFiles());
    }

    /*
     * ------------------------------------------------------------------
     * "Актуальный" with a carrier price: the sales manager's turn
     * ------------------------------------------------------------------
     */

    private const ACTUAL = <<<'TXT'
        ⚠️ Штраф по запросу #LOG00665
        Статус: Актуальный
        Время на статус: 3 ч
        В статусе с: 02.10.2026 08:53
        Стоит в статусе: 1 ч 1 мин
        Ответственный (Operation): PULATOV AFZAL AHMADJON O'G'LI

        PULATOV AFZAL AHMADJON O'G'LI: 331 / 623

        Открыть запрос (https://crm.zanjeer.uz/queries/queries?filter[search]=LOG00665)
        TXT;

    /**
     * The CRM API answering a search for LOG00665.
     *
     * @param list<array<string, mixed>> $payments
     */
    private function crm(array $payments, string $customId = 'LOG00665', int $loginStatus = 200): void
    {
        Cache::forget('crm_api_token');

        config()->set('services.crm', [
            'api_url' => 'https://crm.test/api',
            'email' => 'bot@test',
            'password' => 'secret',
        ]);

        Http::fake([
            'crm.test/api/v1/login' => Http::response(['token' => 'T1'], $loginStatus),
            'crm.test/api/v1/queries*' => Http::response(['success' => true, 'data' => ['data' => [[
                'custom_id' => $customId,
                'sales' => ['id' => 25, 'name' => 'BELYAKOVA ANNA VLADIMIROVNA'],
                'payments' => $payments,
            ]]]]),
        ]);
    }

    private function carrierPrice(string $price = '56000000.00'): array
    {
        return ['payment_type' => 'carrier', 'price' => $price, 'currency' => ['name' => 'UZS']];
    }

    public function test_actual_with_a_carrier_price_goes_to_the_sales_manager(): void
    {
        $this->person();
        $anna = $this->anna();
        $this->crm([['payment_type' => 'customer', 'price' => '60000000.00'], $this->carrierPrice()]);

        $check = $this->penalty(text: self::ACTUAL);

        $this->assertSame($anna->id, $check->refresh()->operation_user_id);
        $this->assertSame('@anna', $this->messages->calls[0][1]['peer']);
        $this->assertSame("PULATOV AFZAL AHMADJON O'G'LI", $check->responsible_name);
        $this->assertSame('56000000.00', $check->parsed['sales_turn']['carrier_price']);
        $this->assertSame('UZS', $check->parsed['sales_turn']['currency']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'search=LOG00665')
            && str_contains(urldecode($request->url()), 'include=operations,sales,payments.currency')
            && $request->hasHeader('Authorization', 'Bearer T1'));
    }

    public function test_an_unknown_sales_manager_is_created_as_sales(): void
    {
        $this->person();
        $this->crm([$this->carrierPrice()]);

        $check = $this->penalty(text: self::ACTUAL);

        $this->assertSame('BELYAKOVA ANNA VLADIMIROVNA', $check->refresh()->operationUser->name);
        $this->assertSame(OperationUser::ROLE_SALES, $check->operationUser->role);
    }

    public function test_without_a_carrier_price_it_stays_with_the_operator(): void
    {
        $person = $this->person();
        $this->anna();
        $this->crm([$this->carrierPrice('0.00'), ['payment_type' => 'customer', 'price' => '60000000.00']]);

        $check = $this->penalty(text: self::ACTUAL);

        $this->assertSame($person->id, $check->refresh()->operation_user_id);
        $this->assertArrayNotHasKey('sales_turn', $check->parsed);
    }

    public function test_another_request_in_the_search_is_not_taken(): void
    {
        $person = $this->person();
        $this->anna();
        $this->crm([$this->carrierPrice()], customId: 'LOG006650');

        $this->assertSame($person->id, $this->penalty(text: self::ACTUAL)->refresh()->operation_user_id);
    }

    public function test_other_statuses_are_not_looked_up(): void
    {
        $person = $this->person();
        $this->anna();
        $this->crm([$this->carrierPrice()]);

        $this->assertSame($person->id, $this->penalty()->refresh()->operation_user_id);
        Http::assertNothingSent();
    }

    public function test_a_crm_that_fails_leaves_it_with_the_operator(): void
    {
        $person = $this->person();
        $this->crm([$this->carrierPrice()], loginStatus: 500);

        $check = $this->penalty(text: self::ACTUAL);

        $this->assertSame($person->id, $check->refresh()->operation_user_id);
        $this->assertSame(['forward'], $this->messages->kinds());
    }

    public function test_the_token_is_cached_for_the_next_penalty(): void
    {
        $this->person();
        $this->anna();
        $this->crm([$this->carrierPrice()]);

        $this->penalty(text: self::ACTUAL);
        $this->penalty(text: self::ACTUAL);

        /* One login, two searches. */
        Http::assertSentCount(3);
        $this->assertSame('T1', Cache::get('crm_api_token'));
    }

    public function test_a_dropped_token_is_logged_in_again_once(): void
    {
        config()->set('services.crm', [
            'api_url' => 'https://crm.test/api',
            'email' => 'bot@test',
            'password' => 'secret',
        ]);
        Cache::put('crm_api_token', 'OLD', now()->addDay());

        Http::fake([
            'crm.test/api/v1/login' => Http::response(['data' => ['token' => 'T2']]),
            'crm.test/api/v1/queries*' => fn ($request) => $request->hasHeader('Authorization', 'Bearer OLD')
                ? Http::response([], 401)
                : Http::response(['data' => ['data' => []]]),
        ]);

        app(CrmApiClient::class)->searchQueries('LOG00665');

        Http::assertSentCount(3);
        $this->assertSame('T2', Cache::get('crm_api_token'));
    }

    /*
     * ------------------------------------------------------------------
     * Penalties by role, by account (DutyOwners) and the developer alerts
     * ------------------------------------------------------------------
     */

    private function listenerFor(string $key): void
    {
        \App\Models\Telegram\TelegramListener::query()->create([
            'key' => $key,
            'name' => strtoupper($key),
            'telegram_account_id' => 10,
            'is_enabled' => true,
            'duties' => [],
        ]);
    }

    private function forwards(): array
    {
        return array_values(array_filter($this->messages->calls, fn (array $call): bool => $call[0] === 'forward'));
    }

    public function test_a_penalty_of_a_role_given_to_another_account_is_handed_over_and_that_account_sends_it(): void
    {
        $this->listenerFor('head_operation');
        app(\App\Application\Telegram\Services\DutyOwners::class)->saveRoles(['operation' => 'head_operation']);

        $this->person();

        $check = $this->penalty();

        $this->assertSame(TelegramClientCheckStatus::Failed, $check->status);
        $this->assertSame(TelegramClientCheck::REASON_FORWARD_FAILED, $check->reason);
        $this->assertStringContainsString('head_operation', (string) $check->error);
        $this->assertSame([], $this->forwards(), 'Driver Check does not write to an operator of another account');

        /* Driver Check's own tick leaves it alone ... */
        app(ClientCheckSender::class)->flush($this->telegram);
        $this->assertSame([], $this->forwards());

        /* ... the account it was given to sends it. */
        app(ClientCheckSender::class)->flush($this->telegram, 'head_operation');
        $this->assertCount(1, $this->forwards());
        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->refresh()->status);
    }

    public function test_the_roles_not_given_away_stay_with_driver_check(): void
    {
        $this->listenerFor('head_sales');
        app(\App\Application\Telegram\Services\DutyOwners::class)->saveRoles(['sales' => 'head_sales']);

        $this->person();

        $check = $this->penalty();

        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->status, 'an operator is still Driver Checks');
        $this->assertCount(1, $this->forwards());
    }

    public function test_a_penalty_taken_in_by_another_account_is_handed_to_the_one_that_sends_it(): void
    {
        $this->listenerFor('ceo');

        $this->person();

        /* The role is Driver Check's, but "ceo" read the group. */
        $check = app(ProcessClientCheckMessage::class)->execute(
            telegram: $this->telegram,
            chatId: self::BOT_CHAT_ID,
            messageId: ++$this->messageId,
            text: self::OPERATION,
            listenerKey: 'ceo',
        );

        $this->assertSame(TelegramClientCheckStatus::Failed, $check->status);
        $this->assertSame('Handed over to Driver Check', $check->error);
        $this->assertSame([], $this->forwards());

        app(ClientCheckSender::class)->flush($this->telegram);

        $this->assertCount(1, $this->forwards());
    }

    public function test_the_developer_is_told_when_a_penalty_cannot_be_delivered(): void
    {
        $this->person();

        $this->messages->forwardFailsFor = ['@afzal', 555];

        $check = $this->penalty();

        $this->assertSame(TelegramClientCheckStatus::Failed, $check->status);

        $alert = \App\Models\Telegram\TelegramAlert::query()->firstOrFail();

        $this->assertSame('penalty_forward_failed', $alert->kind);
        $this->assertStringContainsString('PULATOV', $alert->title);
        $this->assertStringContainsString('USERNAME_INVALID', (string) $alert->details);

        /* The same person failing again is the same problem. */
        $this->penalty(request: 'TLS04835');

        $this->assertSame(1, \App\Models\Telegram\TelegramAlert::query()->count());
        $this->assertSame(2, $alert->refresh()->occurrences);
    }

    public function test_the_developer_is_told_about_a_person_nobody_can_write_to(): void
    {
        $this->penalty(text: self::SALES);

        $alert = \App\Models\Telegram\TelegramAlert::query()->firstOrFail();

        $this->assertSame('penalty_unreachable', $alert->kind);
        $this->assertStringContainsString('BELYAKOVA', $alert->title);
    }

    public function test_the_penalty_goes_in_our_words_without_the_word_penalty(): void
    {
        $this->person();

        $check = $this->penalty(repeat: 2);

        $this->assertSame(TelegramClientCheckStatus::Forwarded, $check->status);
        $this->assertSame(
            implode("\n", [
                '🆘 Повторное напоминание №2 по запросу #TLS04834',
                'Статус: В поиске перевозчика',
                'Норма в статусе: 2 ч',
                'В статусе с: 02.10.2026 11:16',
                'Уже в статусе: 5 ч 8 мин',
                'Тип транспорта: Тентованный прицеп',
                'Объём: 96 м³',
                'Ответственный (операционный отдел): PULATOV AFZAL AHMADJON O&#039;G&#039;LI',
                '',
                'Размещение в Telegram (PULATOV AFZAL AHMADJON O&#039;G&#039;LI): групп — 331, сообщений — 54',
                '',
                '<a href="https://crm.zanjeer.uz/queries/queries?filter[search]=TLS04834">Открыть запрос</a>',
            ]),
            $this->forwards()[0][1]['message'],
        );
        $this->assertSame(0, \App\Models\Telegram\TelegramAlert::query()->count(), 'delivered: nothing to tell the developer');
    }

    public function test_the_first_penalty_and_nobody_posting_it_read_right_too(): void
    {
        $text = app(\App\Application\Telegram\Services\PenaltyMessageText::class)->html(self::NOBODY);

        $this->assertStringStartsWith('⚠️ Напоминание по запросу #EGS19815', $text);
        $this->assertStringContainsString("\nОтветственный (операционный отдел): —\n", $text);
        $this->assertStringContainsString("\nРазмещение в Telegram: групп — 0, сообщений — 0\n", $text);
        $this->assertStringNotContainsStringIgnoringCase('штраф', $text);

        $sales = app(\App\Application\Telegram\Services\PenaltyMessageText::class)->html(self::SALES);

        $this->assertStringContainsString("\nОтветственный (отдел продаж): BELYAKOVA ANNA VLADIMIROVNA\n", $sales);
        $this->assertStringNotContainsStringIgnoringCase('штраф', $sales);
    }

    public function test_a_penalty_nobody_can_take_is_not_delivered(): void
    {
        $this->person();

        $this->messages->forwardFailsFor = ['@afzal', 555];

        $check = $this->penalty();

        $this->assertSame(TelegramClientCheckStatus::Failed, $check->status);
        $this->assertSame([], $this->forwards());
    }

    /*
     * ------------------------------------------------------------------
     * A cancelled request: "why?" under its last penalty
     * ------------------------------------------------------------------
     */

    private const CANCELLED = <<<'TXT'
        ❌ Запрос отменён (TLS04834)
        Маршрут: 🇨🇳 Changsha, Хунань, Китай  → 🇺🇿 Наманган, Узбекистан
        Причина: Не прошла ставка
        Клиент: ARXIDEYA MCHJ (ИНН: 304975524)
        Sales: RAJABOVA MAKHBUBA ERMAMAT KIZI
        Operation: SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI
        Отменил: RAJABOVA MAKHBUBA ERMAMAT KIZI
        Дата создания: 09.11.2026 11:51
        Дата отмены: 11.11.2026 14:28
        Открыть запрос (https://crm.zanjeer.uz/queries/queries?filter[search]=TLS04834)
        TXT;

    /** $operation is the "Operation:" line: by default the person every test penalty is for. */
    private function cancelled(string $request = 'TLS04834', string $operation = "PULATOV AFZAL AHMADJON O'G'LI"): ?TelegramRequestCancellation
    {
        config()->set('client_checks.cancellation.phrases', [
            'uz' => ['Nega bekor qilindi #{request}?'],
            'ru' => ['Почему отменили #{request}?'],
        ]);

        return app(ProcessRequestCancellation::class)->execute(
            self::BOT_CHAT_ID,
            ++$this->messageId,
            str_replace(['TLS04834', 'SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI'], [$request, $operation], self::CANCELLED),
        );
    }

    private function ask(): void
    {
        app(RequestCancellationAsker::class)->flush($this->telegram);
    }

    public function test_a_cancellation_is_detected_and_read(): void
    {
        $this->assertSame(TelegramDriverMessageType::REQUEST_CANCELLED, app(TelegramMessageTypeDetector::class)->detect(self::CANCELLED));
        $this->assertSame(TelegramDriverMessageType::PENALTY, app(TelegramMessageTypeDetector::class)->detect(self::OPERATION));

        $parsed = app(RequestCancellationParser::class)->parse(self::CANCELLED);

        $this->assertSame('TLS04834', $parsed['request_number']);
        $this->assertSame('Не прошла ставка', $parsed['reason']);
        $this->assertSame('RAJABOVA MAKHBUBA ERMAMAT KIZI', $parsed['cancelled_by']);
        $this->assertSame('11.11.2026 14:28', $parsed['cancelled_at']);
    }

    public function test_the_last_penalty_gets_the_question_as_a_reply(): void
    {
        $this->person();

        $this->penalty(2);
        $last = $this->penalty(3);

        $this->assertNotNull($last->refresh()->dm_message_id);

        $row = $this->cancelled();

        $this->assertSame($last->id, $row->telegram_client_check_id);
        $this->assertSame(TelegramRequestCancellation::STATUS_PENDING, $row->status);

        $this->ask();

        $question = collect($this->messages->sent())->last();

        $this->assertSame('@afzal', $question['peer']);
        $this->assertSame('Nega bekor qilindi #TLS04834?', $question['message']);
        $this->assertSame($last->dm_message_id, $question['reply_to']['reply_to_msg_id']);
        $this->assertNotContains('history', $this->messages->kinds());

        $row->refresh();
        $this->assertSame(TelegramRequestCancellation::STATUS_SENT, $row->status);
        $this->assertSame($last->dm_message_id, $row->reply_to_message_id);

        /* Asked once. */
        $count = count($this->messages->sent());
        $this->ask();
        $this->assertCount($count, $this->messages->sent());
    }

    public function test_a_penalty_sent_before_the_id_was_kept_is_found_in_the_chat(): void
    {
        $this->person();

        $check = $this->penalty(3);
        $check->update(['dm_message_id' => null]);

        $this->messages->history = [
            ['id' => 77, 'out' => false, 'message' => 'TLS04834 ok'],
            ['id' => 76, 'out' => true, 'message' => 'Повторное напоминание №3 по запросу #TLS048345'],
            ['id' => 75, 'out' => true, 'message' => '🆘 Повторное напоминание №3 по запросу #TLS04834'],
        ];

        $this->cancelled();
        $this->ask();

        $this->assertSame(75, collect($this->messages->sent())->last()['reply_to']['reply_to_msg_id']);
    }

    public function test_the_operator_is_asked_even_with_no_penalty_and_even_if_sales_cancelled(): void
    {
        $this->person();

        /* A penalty for another request: nothing to reply to here; and "Отменил:" is sales. */
        $this->penalty(3, 'TLS00001');

        $row = $this->cancelled();

        $this->assertNull($row->telegram_client_check_id);
        $this->assertSame(TelegramRequestCancellation::STATUS_PENDING, $row->status);
        $this->assertSame('RAJABOVA MAKHBUBA ERMAMAT KIZI', $row->parsed['cancelled_by']);

        $this->ask();

        $question = collect($this->messages->sent())->last();

        $this->assertSame('@afzal', $question['peer']);
        $this->assertSame('Nega bekor qilindi #TLS04834?', $question['message']);
        $this->assertArrayNotHasKey('reply_to', $question);

        $row->refresh();
        $this->assertSame(TelegramRequestCancellation::STATUS_SENT, $row->status);
        $this->assertNull($row->reply_to_message_id);

        /* Asked once. */
        $count = count($this->messages->sent());
        $this->ask();
        $this->assertCount($count, $this->messages->sent());
    }

    public function test_only_the_operator_is_asked_not_the_one_who_got_the_penalty(): void
    {
        $this->person();
        $this->person('SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI', ['telegram_username' => 'fazliddin', 'telegram_id' => 777]);

        /* The penalty reached PULATOV; the request's operator is SALOHIDDINOV. */
        $this->penalty(3);

        $row = $this->cancelled('TLS04834', 'SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI');

        $this->assertNull($row->telegram_client_check_id);

        $before = count($this->messages->sent());

        $this->ask();

        $this->assertCount($before + 1, $this->messages->sent());
        $this->assertSame('@fazliddin', collect($this->messages->sent())->last()['peer']);
    }

    public function test_an_operator_nobody_can_write_to_is_skipped(): void
    {
        $this->person();

        /* Not on file at all. */
        $row = $this->cancelled('TLS00002', 'NOBODY KNOWN');

        $this->assertSame(TelegramRequestCancellation::STATUS_SKIPPED, $row->status);
        $this->assertSame(TelegramRequestCancellation::REASON_NO_OPERATOR, $row->reason);

        /* On file, but with no Telegram to write to. */
        $this->person('SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI', ['telegram_username' => null, 'telegram_id' => null]);

        $this->assertSame(
            TelegramRequestCancellation::STATUS_SKIPPED,
            $this->cancelled('TLS00003', 'SALOHIDDINOV FAZLIDDIN SALOHIDDIN OGLI')->status,
        );

        $count = count($this->messages->sent());
        $this->ask();
        $this->assertCount($count, $this->messages->sent());
    }

    public function test_the_same_cancellation_is_recorded_once(): void
    {
        $this->person();
        $this->penalty(3);

        $this->cancelled();

        $again = app(ProcessRequestCancellation::class)->execute(self::BOT_CHAT_ID, $this->messageId, self::CANCELLED);

        $this->assertNull($again);
        $this->assertSame(1, TelegramRequestCancellation::query()->count());
    }

    public function test_after_hours_the_question_waits_for_the_morning(): void
    {
        $this->person();
        $this->penalty(3);

        $this->at('18:30:00');
        $this->cancelled();

        $count = count($this->messages->sent());
        $this->ask();
        $this->assertCount($count, $this->messages->sent());

        /* 2026-10-03 is a Saturday: the office opens at 10. */
        Carbon::setTestNow('2026-10-03 10:05:00');
        $this->ask();

        $this->assertCount($count + 1, $this->messages->sent());
        $this->assertSame(TelegramRequestCancellation::STATUS_SENT, TelegramRequestCancellation::query()->value('status'));
    }

    public function test_a_failed_question_is_tried_again_then_given_up(): void
    {
        $this->person();
        $this->penalty(3);
        $this->cancelled();

        $this->messages->commentFails = true;

        $this->ask();
        $this->assertSame(TelegramRequestCancellation::STATUS_PENDING, TelegramRequestCancellation::query()->value('status'));

        $this->ask();
        $this->ask();

        $row = TelegramRequestCancellation::query()->first();
        $this->assertSame(TelegramRequestCancellation::STATUS_FAILED, $row->status);
        $this->assertSame(3, $row->attempts);
        $this->assertStringContainsString('FLOOD_WAIT', (string) $row->error);
    }

    /*
     * ------------------------------------------------------------------
     * Orders with no tracking: their operators are hurried
     * ------------------------------------------------------------------
     */

    private const UNTRACKED = <<<'TXT'
        📍 Не назначенные слежения — 02.10.2026 12:00
        Заказов без слежения за сегодня: 14

        По компаниям:
        • EGS GROUP: 9
        • TRANSCEKA: 5

        По оперейшнам:
        • ABDUKARIM TOSHMUQUMOV: 10
        • PULATOV AFZAL AHMADJON O`G`LI : 3
        • NASRIDDINOV USMON  DONIYOR O`GLI: 1

        Открыть слежение (https://crm.zanjeer.uz/orders/trackings?status=-10)
        TXT;

    /** The report of $time ("02.10.2026 12:00" in the header), with PULATOV's count. */
    private function untracked(string $time = '12:00', int $count = 3): array
    {
        config()->set('client_checks.untracked.levels', [
            ['uz' => ['plain' => ['L1 {count} та', 'L1b {count}'], 'respectful' => ['L1R {count}']], 'ru' => ['plain' => ['R1 {orders}']]],
            ['uz' => ['plain' => ['L2 {count}']]],
            ['uz' => ['plain' => ['L3 {count}']]],
        ]);

        return app(ProcessUntrackedOrders::class)->execute(
            self::BOT_CHAT_ID,
            ++$this->messageId,
            str_replace(['02.10.2026', '12:00', ': 3'], [now()->format('d.m.Y'), $time, ': ' . $count], self::UNTRACKED),
        );
    }

    private function remindUntracked(): void
    {
        app(UntrackedOrdersReminder::class)->flush($this->telegram);
    }

    public function test_the_untracked_orders_report_is_detected_and_read(): void
    {
        $this->assertSame(TelegramDriverMessageType::UNTRACKED_ORDERS, app(TelegramMessageTypeDetector::class)->detect(self::UNTRACKED));

        $parsed = app(UntrackedOrdersParser::class)->parse(self::UNTRACKED);

        $this->assertSame('02.10.2026 12:00', $parsed['reported_at']);
        $this->assertSame(14, $parsed['total']);
        $this->assertSame(['EGS GROUP' => 9, 'TRANSCEKA' => 5], $parsed['companies']);
        $this->assertSame([
            ['name' => 'ABDUKARIM TOSHMUQUMOV', 'count' => 10],
            ['name' => 'PULATOV AFZAL AHMADJON O`G`LI', 'count' => 3],
            ['name' => 'NASRIDDINOV USMON DONIYOR O`GLI', 'count' => 1],
        ], $parsed['operations']);
        $this->assertSame('https://crm.zanjeer.uz/orders/trackings?status=-10', $parsed['url']);
    }

    public function test_a_known_operator_is_hurried_and_the_unknown_are_skipped(): void
    {
        $this->person();

        $rows = $this->untracked();

        $this->assertCount(3, $rows);
        $this->assertSame(
            [TelegramUntrackedReminder::REASON_NO_OPERATOR, null, TelegramUntrackedReminder::REASON_NO_OPERATOR],
            array_map(static fn (TelegramUntrackedReminder $row): ?string => $row->reason, $rows),
        );

        $this->remindUntracked();

        $sent = $this->messages->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('@afzal', $sent[0]['peer']);
        $this->assertMatchesRegularExpression('/^L1b? 3/u', $sent[0]['message']);

        $row = TelegramUntrackedReminder::query()->where('status', TelegramUntrackedReminder::STATUS_SENT)->first();
        $this->assertSame(1, $row->level);
        $this->assertNotNull($row->sent_at);

        /* Sent once. */
        $this->remindUntracked();
        $this->assertCount(1, $this->messages->sent());
    }

    public function test_every_report_of_the_day_is_one_level_harder_and_the_same_report_counts_once(): void
    {
        $this->person();

        $this->untracked('12:00');
        $this->remindUntracked();

        /* The same message read again (a restart): nothing new. */
        $this->assertSame([], app(ProcessUntrackedOrders::class)->execute(self::BOT_CHAT_ID, $this->messageId, self::UNTRACKED));

        $this->at('14:00:00');
        $this->untracked('14:00', 2);
        $this->remindUntracked();

        $this->at('16:00:00');
        $this->untracked('16:00', 2);
        $this->remindUntracked();

        $this->at('17:00:00');
        $this->untracked('17:00', 1);
        $this->remindUntracked();

        $this->assertSame(['L2 2', 'L3 2', 'L3 1'], array_slice(array_column($this->messages->sent(), 'message'), 1));

        /* The next day starts over. */
        Carbon::setTestNow('2026-10-03 12:00:00');
        $this->untracked('12:00', 4);
        $this->remindUntracked();

        $this->assertMatchesRegularExpression('/^L1b? 4/u', array_column($this->messages->sent(), 'message')[4]);
    }

    public function test_the_tone_and_language_of_the_person_and_never_the_same_text_twice(): void
    {
        $this->person(attributes: ['respectful' => true]);
        $this->untracked();
        $this->remindUntracked();

        $this->assertSame('L1R 3', $this->messages->sent()[0]['message']);

        OperationUser::query()->update(['respectful' => false, 'language' => 'ru']);
        TelegramUntrackedReminder::query()->delete();
        $this->untracked('12:30', 5);
        $this->remindUntracked();

        $this->assertSame('R1 5 заказов', $this->messages->sent()[1]['message']);
        $this->assertSame('1 заказ', UntrackedOrdersReminder::ordersRu(1));
        $this->assertSame('22 заказа', UntrackedOrdersReminder::ordersRu(22));
        $this->assertSame('12 заказов', UntrackedOrdersReminder::ordersRu(12));

        /* Two plain Uzbek texts at the first level: never the one sent last. */
        OperationUser::query()->update(['language' => 'uz']);
        $last = null;

        foreach (['13:00', '13:10', '13:20', '13:30'] as $time) {
            TelegramUntrackedReminder::query()->where('status', '!=', TelegramUntrackedReminder::STATUS_SENT)->delete();
            TelegramUntrackedReminder::query()->update(['created_at' => now()->subDay()]);
            $this->untracked($time);
            $this->remindUntracked();

            $text = (string) end($this->messages->calls)[1]['message'];
            $this->assertNotSame($last, $text);
            $last = $text;
        }
    }

    public function test_no_untracked_reminder_on_sunday(): void
    {
        $this->person();

        /* 2026-11-22 is a Sunday. */
        Carbon::setTestNow('2026-11-22 12:00:00');
        $this->untracked('12:00', 3);
        $this->remindUntracked();

        $this->assertSame([], $this->messages->sent());
    }

    public function test_a_newer_report_replaces_one_not_sent_and_outside_the_hours_nothing_goes(): void
    {
        $this->person();

        $this->at('08:00:00');
        $this->untracked('08:00', 5);
        $this->remindUntracked();
        $this->assertSame([], $this->messages->sent());

        $this->at('09:00:00');
        $this->untracked('09:00', 4);

        $this->assertSame(
            TelegramUntrackedReminder::REASON_SUPERSEDED,
            TelegramUntrackedReminder::query()->where('orders_count', 5)->value('reason'),
        );

        $this->remindUntracked();

        $this->assertSame(['L2 4'], array_column($this->messages->sent(), 'message'));

        /* What waited too long is given up. */
        $this->at('18:00:00');
        $this->untracked('18:00', 2);
        $this->at('18:40:00');
        $this->remindUntracked();
        Carbon::setTestNow('2026-10-03 09:00:00');
        $this->remindUntracked();

        $this->assertCount(1, $this->messages->sent());
        $this->assertSame(
            TelegramUntrackedReminder::REASON_STALE,
            TelegramUntrackedReminder::query()->where('orders_count', 2)->value('reason'),
        );
    }

    /** The owner tests by posting copies into a group: every message is a report, the same text too. */
    public function test_every_copy_of_the_report_is_a_report_of_its_own(): void
    {
        $this->person();

        foreach ([1, 2, 3] as $ignored) {
            $this->untracked();
            $this->remindUntracked();
        }

        $this->assertSame(['L2 3', 'L3 3'], array_slice(array_column($this->messages->sent(), 'message'), 1));
    }

    public function test_switched_off_penalties_or_person_send_no_reminder(): void
    {
        $this->person(attributes: ['penalties_enabled' => false]);
        $this->untracked();
        $this->remindUntracked();

        $this->assertSame([], $this->messages->sent());
        $this->assertSame(TelegramUntrackedReminder::REASON_PERSON_OFF, TelegramUntrackedReminder::query()->whereNotNull('operation_user_id')->value('reason'));

        OperationUser::query()->update(['penalties_enabled' => true]);
        config()->set('client_checks.untracked.enabled', false);
        $this->untracked('13:00');
        $this->remindUntracked();

        $this->assertSame([], $this->messages->sent());
        $this->assertSame(TelegramUntrackedReminder::REASON_DISABLED, TelegramUntrackedReminder::query()->whereNotNull('operation_user_id')->latest('id')->value('reason'));
    }

    /*
     * ------------------------------------------------------------------
     * The AI (Claude) in the penalties and the answers
     * ------------------------------------------------------------------
     */

    private function ai(string $area, string $mode): FakeTalkAiModel
    {
        config()->set('ai.api_key', 'test-key');

        $model = new FakeTalkAiModel();
        $this->app->instance(AiModel::class, $model);

        app(AiSettings::class)->setModes([$area => $mode]);

        return $model;
    }

    /** @return list<string> what went, the reads of the chat left out */
    private function kindsSent(): array
    {
        return array_values(array_filter($this->messages->kinds(), static fn (string $kind): bool => $kind !== 'history'));
    }

    public function test_only_the_older_are_greeted_first(): void
    {
        $this->openingOn();
        $this->person(attributes: ['address' => ['uz' => 'Afzal']]);

        $this->penalty(repeat: 1);

        /* Not older (owner, 2026-11-27): the penalty, no "Assalomu alaykum" before it. */
        $this->assertSame(['forward'], $this->kindsSent());
    }

    public function test_the_ai_report_shows_a_person_from_the_base_and_the_card_the_ai_reads(): void
    {
        config()->set('services.telegram.report_token', str_repeat('t', 40));
        $person = $this->person('DJURAYEVA SHOXSANAM MANSURJON QIZI', ['role' => OperationUser::ROLE_SALES]);
        $this->penalty(repeat: 1);

        $json = $this->withToken(str_repeat('t', 40))
            ->getJson('/api/telegram/report/ai?person=SHOXSANAM')
            ->assertOk()
            ->json('people.0');

        $this->assertSame($person->id, $json['base']['id']);
        $this->assertFalse($json['base']['older']);
        $this->assertFalse($json['ai_sees']['older']);
        $this->assertTrue($json['ai_sees']['respectful']);
        $this->assertNull($json['ai_sees']['call']);
        $this->assertStringContainsString('Отметки в карточке: Старше — нет', $json['ai_sees']['card']);
        $this->assertArrayNotHasKey('telegram_id', $json['base']);
    }

    public function test_a_younger_woman_is_not_older_and_not_greeted(): void
    {
        $this->openingOn();
        $person = $this->person('RAJABOVA UMIDA AKROM QIZI', ['younger' => true]);

        $this->assertFalse(AiAddress::older($person));
        $this->assertFalse(AiAddress::respectful($person));
        $this->assertNull(AiAddress::callName($person));

        /* The same woman unmarked is on «вы», but not older: no "опа" (owner, 2026-12-09). */
        $person->younger = false;
        $this->assertFalse(AiAddress::older($person));
        $this->assertTrue(AiAddress::respectful($person));
        $this->assertNull(AiAddress::callName($person));

        /* "Умида опа" only with the "Старше" mark. */
        $person->older = true;
        $this->assertTrue(AiAddress::older($person));
        $this->assertSame('Умида опа', AiAddress::callName($person));
    }

    public function test_unanswered_penalties_go_alone_then_one_reprimand_a_day(): void
    {
        config()->set('client_checks.streak.quiet_after', 3);
        config()->set('client_checks.streak.reprimand_after', 5);
        config()->set('client_checks.streak.reprimands', ['uz' => ['plain' => ['Nega javob bermaysan?']]]);
        $this->person();

        $checks = [];

        for ($i = 1; $i <= 7; $i++) {
            $checks[$i] = $this->penalty(repeat: $i, request: 'TLS0000' . $i);
            $this->flushAfterQuiet();
            Carbon::setTestNow(now()->addMinutes(15));
        }

        /* Two with words, then the penalties alone; the fifth carries the one reprimand. */
        $this->assertNotNull($checks[1]->refresh()->comment);
        $this->assertNotNull($checks[2]->refresh()->comment);

        foreach ([3, 4, 6, 7] as $i) {
            $checks[$i]->refresh();
            $this->assertNull($checks[$i]->comment, 'penalty ' . $i);
            $this->assertSame(TelegramClientCheck::REASON_STREAK_QUIET, $checks[$i]->reason, 'penalty ' . $i);
        }

        $this->assertSame('Nega javob bermaysan?', $checks[5]->refresh()->comment);
        $this->assertTrue($checks[5]->metrics['reprimand']);
        $this->assertSame(1, collect($this->comments())->filter(fn (string $m): bool => $m === 'Nega javob bermaysan?')->count());
    }

    public function test_one_marked_with_respect_is_never_scolded(): void
    {
        config()->set('client_checks.streak.quiet_after', 1);
        config()->set('client_checks.streak.reprimand_after', 2);
        config()->set('client_checks.streak.reprimands', ['uz' => ['plain' => ['Nega jimsan?'], 'respectful' => ['Nega jimsiz?']]]);
        $this->person(attributes: ['respectful' => true]);

        for ($i = 1; $i <= 4; $i++) {
            $this->penalty(repeat: $i, request: 'TLS0000' . $i);
            $this->flushAfterQuiet();
            Carbon::setTestNow(now()->addMinutes(15));
        }

        /* The penalties alone, not a word of reproach. */
        $this->assertSame([], collect($this->comments())->filter(fn (string $m): bool => str_starts_with($m, 'Nega'))->values()->all());
        $this->assertFalse(TelegramClientCheck::query()->where('metrics->reprimand', true)->exists());

        /* The older and women get a light one on «вы». */
        $this->assertTrue(\App\Application\Telegram\Services\PenaltyStreak::mayBeScolded(new OperationUser(['name' => 'TOSHMATOV ALI', 'older' => true])));
        $this->assertTrue(\App\Application\Telegram\Services\PenaltyStreak::mayBeScolded(new OperationUser(['name' => 'KIM ELENA GEORGIEVNA'])));
    }

    public function test_a_word_back_ends_the_silence(): void
    {
        config()->set('client_checks.streak.quiet_after', 2);
        config()->set('client_checks.streak.reprimand_after', 0);
        $person = $this->person();

        $first = $this->penalty(repeat: 1, request: 'TLS00001');
        $this->flushAfterQuiet();
        Carbon::setTestNow(now()->addMinutes(15));
        $second = $this->penalty(repeat: 2, request: 'TLS00002');
        $this->flushAfterQuiet();

        $this->assertNotNull($first->refresh()->comment);
        $this->assertSame(TelegramClientCheck::REASON_STREAK_QUIET, $second->refresh()->reason);

        /* They wrote: words again with the next one. */
        Carbon::setTestNow(now()->addMinutes(15));
        $person->forceFill(['last_private_message_at' => now()])->save();
        Carbon::setTestNow(now()->addMinute());
        $third = $this->penalty(repeat: 3, request: 'TLS00003');
        $this->flushAfterQuiet();

        $this->assertNotNull($third->refresh()->comment);
    }

    public function test_live_ai_writes_the_comment_from_a_summary_and_the_chat(): void
    {
        $model = $this->ai('penalties', 'live');
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $this->messages->history = [
            ['_' => 'message', 'id' => 13, 'out' => false, 'message' => 'Mashina qidiryapman', 'date' => now()->subMinutes(5)->getTimestamp()],
            ['_' => 'message', 'id' => 12, 'out' => true, 'message' => 'Тез бер, жигар', 'date' => now()->subMinutes(8)->getTimestamp()],
            ['_' => 'message', 'id' => 11, 'out' => true, 'message' => 'Narx bering', 'date' => now()->subMinutes(10)->getTimestamp()],
        ];

        /* 12 he typed himself (OwnerMessageLog); 11 is ours. */
        TelegramOwnerMessage::query()->create([
            'operation_user_id' => OperationUser::query()->value('id'),
            'chat_id' => 555,
            'message_id' => 12,
            'kind' => 'text',
            'direction' => 'out',
            'source' => 'auto',
            'text' => 'Тез бер, жигар',
            'sent_at' => now()->subMinutes(8),
        ]);

        $check = $this->penalty(repeat: 3);
        $this->flushAfterQuiet();

        $sent = $this->messages->sent();
        $this->assertSame('Нарх қачон бўлади?', end($sent)['message']);
        $this->assertSame('Нарх қачон бўлади?', $check->refresh()->comment);

        $question = $model->questions[0];
        $this->assertStringContainsString('Вид сообщения: comment', $question);
        $this->assertStringContainsString('запрос #TLS04834', $question);
        $this->assertStringContainsString('3-й раз подряд', $question);
        $this->assertStringContainsString('«Afzal aka»', $question);
        /* the chat, oldest first: his own words as his, ours left out altogether (2026-12-09) */
        $this->assertMatchesRegularExpression('/\n\[[^\]]+\] Шохрух сам: Тез бер, жигар\n\[[^\]]+\] Afzal: Mashina qidiryapman/u', $question);
        $this->assertStringNotContainsString('Narx bering', $question);
        $this->assertStringNotContainsString('Система', $question);
        $this->assertStringContainsString('Отметки в карточке: Старше — нет, Уважительно — нет, Младше (свой) — нет', $question);
        /* never the penalty itself */
        $this->assertStringNotContainsString('штраф', mb_strtolower($question));

        $call = TelegramAiCall::query()->sole();
        $this->assertSame('penalties', $call->area);
        $this->assertSame('comment', $call->kind);
        $this->assertTrue($call->used);
    }

    public function test_shadow_ai_only_writes_down_what_it_would_say(): void
    {
        $this->ai('penalties', 'shadow');
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $sent = $this->messages->sent();
        $free = end($sent)['message'];
        $this->assertStringStartsWith('U1 ', $free);

        $call = TelegramAiCall::query()->sole();
        $this->assertFalse($call->used);
        $this->assertSame($free, $call->free_text);
    }

    public function test_a_bad_ai_text_is_not_sent_the_phrase_goes(): void
    {
        $model = $this->ai('penalties', 'live');
        $model->answers = [['text' => 'Яна штраф келди']];
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $sent = $this->messages->sent();
        $this->assertStringStartsWith('U1 ', end($sent)['message']);

        $call = TelegramAiCall::query()->sole();
        $this->assertSame(TelegramAiCall::STATUS_FAILED, $call->status);
        $this->assertStringContainsString('штраф', (string) $call->error);
        $this->assertFalse($call->used);
    }

    public function test_the_ai_may_let_a_comment_go_by(): void
    {
        $model = $this->ai('penalties', 'live');
        $model->answers = [['text' => '']];
        $this->person();

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        /* the penalty went, no words with it - not the free phrase either */
        foreach ($this->messages->sent() as $message) {
            $this->assertStringStartsNotWith('U1 ', (string) $message['message']);
        }

        $call = TelegramAiCall::query()->sole();
        $this->assertTrue($call->used);
        $this->assertSame(TelegramAiCall::STATUS_OK, $call->status);
    }

    public function test_live_ai_greets_first(): void
    {
        $model = $this->ai('penalties', 'live');
        $model->answers = [['text' => 'Ассалому алайкум, яхшимисиз']];
        $this->openingOn();
        $this->person(attributes: ['older' => true]);

        $this->penalty(repeat: 1);

        $this->assertSame(['send', 'forward'], $this->kindsSent());
        $this->assertSame('Ассалому алайкум, яхшимисиз', $this->messages->sent()[0]['message']);
        $this->assertSame('opening', TelegramAiCall::query()->value('kind'));
    }

    public function test_ill_says_the_ai_and_the_day_goes_without_words(): void
    {
        $model = $this->ai('replies', 'live');
        $model->answers = [['action' => 'leave', 'text' => '', 'emoji' => '', 'reason' => 'болеет', 'quiet' => 'day']];
        $person = $this->person();
        $this->penaltySent();

        $this->assertNull($this->reply('Men kasalman, uydaman'));
        $this->assertTrue($person->refresh()->quiet_until->isSameDay(now()));

        $this->messages->calls = [];
        $this->penalty(repeat: 2, request: 'TLS00009');
        $this->flushAfterQuiet();

        $this->assertSame(['forward'], $this->kindsSent());
        $this->assertSame(TelegramClientCheck::REASON_PERSON_RESTING, TelegramClientCheck::query()->latest('id')->value('reason'));
    }

    public function test_live_ai_leaves_a_message_unread_for_the_owner(): void
    {
        $model = $this->ai('replies', 'live');
        $model->answers = [['action' => 'leave', 'text' => '', 'emoji' => '', 'reason' => 'спрашивает про деньги']];
        $this->person();
        $check = $this->penaltySent();

        $this->assertNull($this->reply('ok, pul qachon beriladi'));

        $this->assertSame([], $this->kindsSent());
        $this->assertSame('ИИ: leave', $check->refresh()->reply_kind);
        $this->assertTrue(TelegramAiCall::query()->sole()->used);
    }

    public function test_something_for_the_boss_is_not_thanked_for_but_told_to_the_developer(): void
    {
        $model = $this->ai('replies', 'live');
        $model->answers = [[
            'action' => 'reply',
            'text' => 'Поняли, спасибо',
            'emoji' => '',
            'reason' => 'объяснила',
            'quiet' => '',
            'important' => 'Просит не давать ставку без продления срока — не может сменить статус',
        ]];
        $this->person(attributes: ['telegram_username' => 'afzal']);
        $check = $this->penaltySent();

        $this->assertNull($this->reply('прошу не разрешать давать ставку без продления срока. не могу поменять статус'));

        /* Nothing back, the message stays unread for Shohruh. */
        $this->assertSame([], $this->kindsSent());
        $this->assertSame('ИИ: leave', $check->refresh()->reply_kind);
        $this->assertStringContainsString('important:', $model->questions[0]);

        $alert = \App\Models\Telegram\TelegramAlert::query()->sole();
        $this->assertSame('ai_important', $alert->kind);
        $this->assertStringContainsString('не могу поменять статус', $alert->details);
        $this->assertStringContainsString('Суть: Просит не давать ставку', $alert->details);
        $this->assertSame('https://t.me/afzal', $alert->context['Чат']);
        $this->assertSame('#' . $check->request_number, $alert->context['Запрос']);
    }

    public function test_live_ai_reacts_or_replies(): void
    {
        $model = $this->ai('replies', 'live');
        $model->answers = [
            ['action' => 'react', 'text' => '', 'emoji' => '👍', 'reason' => 'просто ок'],
            ['action' => 'reply', 'text' => 'Раҳмат, яхши', 'emoji' => '', 'reason' => 'сделал'],
        ];
        $this->person();
        $check = $this->penaltySent();

        $this->assertSame('👍', $this->reply('+'));
        $reaction = collect($this->messages->calls)->firstWhere(0, 'reaction')[1];
        $this->assertSame($this->messageId, $reaction['msg_id']);
        $this->assertSame('👍', $reaction['reaction'][0]['emoticon']);
        $this->assertSame('👍', $check->refresh()->reply_answer);

        $this->messages->calls = [];
        Cache::flush();
        $this->assertSame('Раҳмат, яхши', $this->reply('Narx berdim'));
        $this->assertSame('Раҳмат, яхши', $this->messages->sent()[0]['message']);
        $this->assertStringContainsString('Его новое сообщение: «Narx berdim»', $model->questions[1]);
    }

    public function test_shadow_ai_reply_lets_the_free_rules_answer(): void
    {
        $model = $this->ai('replies', 'shadow');
        $model->answers = [['action' => 'react', 'text' => '', 'emoji' => '👌', 'reason' => 'ок']];
        $this->person(attributes: ['address' => ['uz' => 'Afzal aka']]);
        $this->penaltySent();

        $this->assertSame('Rahmat, Afzal aka', $this->reply('+'));

        $call = TelegramAiCall::query()->sole();
        $this->assertSame('replies', $call->area);
        $this->assertFalse($call->used);
        $this->assertSame('Rahmat, Afzal aka', $call->free_text);
        $this->assertNotContains('reaction', $this->messages->kinds());
    }

    public function test_the_owner_writing_himself_silences_the_automatic_talk(): void
    {
        $person = $this->person();

        /* Our own message comes back from Telegram too: it is not his. */
        OwnMessages::mark('@afzal');
        $this->assertNull(app(OwnerTakeover::class)->outgoing(555, null));
        $this->assertNull($person->refresh()->owner_wrote_at);

        /* His own, typed on the phone. */
        Cache::flush();
        $this->assertNotNull(app(OwnerTakeover::class)->outgoing(555, null));
        $this->assertNotNull($person->refresh()->owner_wrote_at);

        /* The penalty still goes, the comment does not. */
        $check = $this->penalty(repeat: 1);
        $this->flushAfterQuiet();
        $this->assertSame(['forward'], $this->messages->kinds());
        $this->assertSame(TelegramClientCheck::REASON_OWNER_TALKING, $check->refresh()->reason);

        /* Their "ok" is not answered either. */
        $this->messages->calls = [];
        $this->assertNull($this->reply('+'));
        $this->assertSame([], $this->messages->kinds());

        /* A while later the automatic talk is back. */
        Carbon::setTestNow(now()->addMinutes((int) config('ai.owner_quiet_minutes') + 1));
        Cache::flush();
        $this->assertNotNull($this->reply('+'));
    }

    public function test_an_old_outgoing_message_caught_up_after_a_restart_is_not_the_owner(): void
    {
        $person = $this->person();

        $this->assertNull(app(OwnerTakeover::class)->outgoing(555, null, now()->subMinutes(10)->getTimestamp()));
        $this->assertNull($person->refresh()->owner_wrote_at);
    }

    public function test_a_person_without_a_profile_gets_one_written_once(): void
    {
        $model = $this->ai('penalties', 'live');
        $model->answers = [
            ['profile' => 'Оператор, пишет латиницей, отвечает «hop aka».'],
            ['text' => 'Нарх қачон бўлади?'],
        ];
        $person = $this->person();
        $this->messages->history = array_map(
            fn (int $i): array => ['_' => 'message', 'out' => false, 'message' => 'hop aka ' . $i, 'date' => now()->subMinutes($i)->getTimestamp()],
            range(1, 6),
        );

        $this->penalty(repeat: 1);
        $this->flushAfterQuiet();

        $this->assertSame('Оператор, пишет латиницей, отвечает «hop aka».', $person->refresh()->ai_profile);
        $this->assertSame(['profile', 'comment'], TelegramAiCall::query()->orderBy('id')->pluck('kind')->all());
        /* the comment's question already carries it */
        $this->assertStringContainsString('отвечает «hop aka»', $model->questions[1]);

        /* A profile on the card is never rewritten. */
        $this->penalty(repeat: 2, request: 'TLS00009');
        Cache::flush();
        $this->flushAfterQuiet();
        $this->assertSame(0, TelegramAiCall::query()->where('kind', 'profile')->where('id', '>', 2)->count());
    }
}
