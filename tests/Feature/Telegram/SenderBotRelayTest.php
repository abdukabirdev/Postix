<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\SenderBotDelivery;
use App\Application\Telegram\Services\SenderBotRelay;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApi;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramListener;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotRelayAuthor;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\Telegram\TelegramSetting;
use danog\MadelineProto\RPCErrorException;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

final class FakeRelayHandler extends SimpleEventHandler
{
}

/** messages.*: the channel's history and the messages the account wrote. */
final class FakeRelayMessages
{
    /** @var list<array<string, mixed>> newest first, as Telegram gives them */
    public array $history = [];

    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var array<string, list<array<string, mixed>>> another channel's posts, by its peer (@name) */
    public array $byPeer = [];

    /** @var list<int|string> peers Telegram answers with an error (a channel gone private loses its @name) */
    public array $failPeers = [];

    /** @var list<int|string> every peer asked, in order */
    public array $asked = [];

    /** Runs once, inside the next read: a post that comes while the channel is read. */
    public ?\Closure $during = null;

    public function getHistory(array $params): array
    {
        $min = (int) ($params['min_id'] ?? 0);

        if ($this->during !== null) {
            $during = $this->during;
            $this->during = null;
            $during();
        }

        $this->asked[] = $params['peer'] ?? '';

        if (in_array($params['peer'] ?? '', $this->failPeers, true)) {
            throw new \RuntimeException('USERNAME_NOT_OCCUPIED');
        }

        $history = $this->byPeer[$params['peer'] ?? ''] ?? $this->history;

        return ['messages' => array_values(array_filter($history, static fn (array $m) => $m['id'] > $min))];
    }

    public function sendMessage(array $params): array
    {
        $this->sent[] = $params;

        return ['_' => 'updateShortSentMessage'];
    }
}

/** contacts.resolvePhone: the users by phone; a phone missing here is nobody's. */
final class FakeRelayContacts
{
    /** @var array<string, array<string, mixed>> */
    public array $users = [];

    /** @var list<string> */
    public array $asked = [];

    public function resolvePhone(string $phone, mixed ...$rest): array
    {
        $this->asked[] = $phone;

        if (! isset($this->users[$phone])) {
            throw new RPCErrorException('PHONE_NOT_OCCUPIED', 400);
        }

        return ['users' => [$this->users[$phone]]];
    }
}

/**
 * The cargo requests of the channel taken by Driver Check (Shohruh's
 * account) and posted by the sender bot on behalf of the manager named in them.
 */
final class SenderBotRelayTest extends TestCase
{
    private const TOKEN = '123456789:AAccccccccccccccccccccccccccccccccc';

    private const ADMIN = 8028326577;

    private const CHANNEL = -1001269019477;

    private FakeRelayMessages $messages;

    private FakeRelayContacts $contacts;

    private SimpleEventHandler $telegram;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_11_17_100000_create_telegram_sender_bot_tables.php'))->up();
        (include database_path('migrations/2026_11_17_200000_extend_telegram_sender_bot_tables.php'))->up();
        (include database_path('migrations/2026_12_01_100000_add_control_to_telegram_sender_bot_users_table.php'))->up();
        (include database_path('migrations/2026_12_01_120000_add_relay_to_telegram_sender_bot.php'))->up();
        (include database_path('migrations/2026_12_02_120000_add_operators_to_telegram_sender_bot.php'))->up();
        (include database_path('migrations/2026_12_10_120000_add_crm_check_to_telegram_sender_bot.php'))->up();
        (include database_path('migrations/2026_12_11_100000_add_network_retries_to_telegram_sender_bot.php'))->up();

        Schema::create('telegram_listeners', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->unsignedBigInteger('telegram_account_id')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->json('duties')->nullable();
            $table->timestamps();
        });

        Schema::create('operation_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->index();
            $table->string('telegram_username')->nullable();
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_resolved_phones', function (Blueprint $table): void {
            $table->id();
            $table->string('phone_normalized');
            $table->unsignedBigInteger('telegram_user_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        config(['services.telegram.sender_bot_group_gap' => 0, 'services.telegram.sender_bot_pause' => 0]);

        $this->app->make(SenderBotSettings::class)->saveToken(self::TOKEN, ['id' => 900, 'username' => 'our_sender_bot', 'name' => 'Sender']);

        $this->messages = new FakeRelayMessages();
        $this->contacts = new FakeRelayContacts();

        $handler = (new ReflectionClass(FakeRelayHandler::class))->newInstanceWithoutConstructor();
        $handler->messages = $this->messages;
        $handler->contacts = $this->contacts;
        $this->telegram = $handler;

        Http::fake(function (Request $request) {
            $this->sent[] = ['method' => basename(parse_url($request->url(), PHP_URL_PATH)), 'params' => $request->data()];

            return Http::response(['ok' => true, 'result' => ['message_id' => 77]]);
        });

        TelegramSenderBotGroup::query()->create(['chat_id' => -1001, 'title' => 'Haydovchilar', 'is_active' => true, 'bot_status' => 'administrator']);
    }

    public function test_a_request_is_read_into_the_code_the_phone_and_the_manager(): void
    {
        $this->assertSame(
            ['ref' => 'EGS22142', 'phone' => '+998933891467', 'name' => "MUSAYEV ISMOIL DILSHOD O'G'LI"],
            SenderBotRelay::parse($this->request('EGS22142', '+998933891467', "MUSAYEV ISMOIL DILSHOD O'G'LI")),
        );
        $this->assertNull(SenderBotRelay::parse('Hammaga salom!'));
        $this->assertSame('egsgrouplogisticsrequest', SenderBotRelay::channelName('https://t.me/egsgrouplogisticsrequest'));
        $this->assertSame('egsgrouplogisticsrequest', SenderBotRelay::channelName('@egsgrouplogisticsrequest'));
        $this->assertSame('', SenderBotRelay::channelName('not a channel'));

        /* A private channel: by its ID, its own number or a link to one of its posts. */
        $this->assertSame('-1002345678901', SenderBotRelay::channelName('-1002345678901'));
        $this->assertSame('-1002345678901', SenderBotRelay::channelName(' 2345678901 '));
        $this->assertSame('-1002345678901', SenderBotRelay::channelName('https://t.me/c/2345678901/15'));
        $this->assertSame('-1002345678901', SenderBotRelay::channelName('t.me/c/2345678901'));
        $this->assertSame('', SenderBotRelay::channelName('https://t.me/+AbCdEfGh123'), 'an invite link says nothing of the channel');
        $this->assertSame('', SenderBotRelay::channelName('-12'));
    }

    public function test_a_private_test_channel_is_read_by_its_id(): void
    {
        $this->seen(10);
        SenderBotRelay::save(true, null, 5, ['test_channel' => 'https://t.me/c/2345678901/3']);
        $this->assertSame('-1002345678901', SenderBotRelay::options()['test_channel']);
        $this->messages->byPeer[-1002345678901] = [];

        $this->poll();
        $this->assertSame(['last_id' => 0, 'chat_id' => -1002345678901], array_intersect_key(SenderBotRelay::cursor(test: true), array_flip(['last_id', 'chat_id'])));

        array_unshift($this->messages->byPeer[-1002345678901], [
            '_' => 'message', 'id' => 1, 'peer_id' => -1002345678901, 'date' => now()->getTimestamp(),
            'message' => $this->request('EGS7', '+998933891467', 'ALIYEV ALI'),
        ]);

        $this->poll();

        $this->assertSame(['EGS7'], TelegramSenderBotPost::query()->pluck('relay_ref')->all());
        $this->assertNotContains('@-1002345678901', $this->messages->asked, 'an ID is never asked as a @name');
    }

    public function test_a_channel_whose_name_went_away_is_still_read_by_the_id_it_was_found_with(): void
    {
        SenderBotRelay::save(true, null, 5, ['test_channel' => 'my_test_cargo']);
        $this->seen(10);
        TelegramSetting::set(SenderBotRelay::TEST_CURSOR_KEY, ['last_id' => 0, 'chat_id' => -1009999, 'channel' => 'my_test_cargo']);
        $this->messages->failPeers = ['@my_test_cargo'];
        $this->messages->byPeer[-1009999] = [[
            '_' => 'message', 'id' => 1, 'peer_id' => -1009999, 'date' => now()->getTimestamp(),
            'message' => $this->request('EGS8', '+998933891467', 'ALIYEV ALI'),
        ]];

        $this->poll();

        $this->assertSame(['EGS8'], TelegramSenderBotPost::query()->pluck('relay_ref')->all());
        $this->assertNull(SenderBotRelay::cursor(test: true)['error']);

        /* The ID does not work (another session): the @name is asked. */
        $this->messages->failPeers = [-1009999];
        $this->messages->byPeer['@my_test_cargo'] = [];
        $this->messages->asked = [];
        $this->poll();
        $this->assertContains('@my_test_cargo', $this->messages->asked);
        $this->assertNull(SenderBotRelay::cursor(test: true)['error']);
    }

    public function test_the_first_look_only_remembers_where_the_channel_is(): void
    {
        $this->channelHas(10, 'EGS1', '+998933891467', 'ALIYEV ALI');

        $this->poll();

        $this->assertSame(0, TelegramSenderBotPost::query()->count());
        $this->assertSame(10, SenderBotRelay::cursor()['last_id']);
    }

    public function test_a_new_request_goes_to_the_groups_with_the_managers_link_from_our_people(): void
    {
        OperationUser::query()->create(['name' => "MUSAYEV ISMOIL DILSHOD O'G'LI", 'name_normalized' => OperationUser::normalizeName("MUSAYEV ISMOIL DILSHOD O`G`LI"), 'telegram_username' => '@ismoil_m']);
        $this->seen(10);
        $this->channelHas(11, 'EGS22142', '+998933891467', "MUSAYEV ISMOIL DILSHOD O'G'LI");

        $this->poll();

        $post = TelegramSenderBotPost::query()->sole();
        $this->assertNull($post->sender_bot_user_id);
        $this->assertSame('EGS22142', $post->relay_ref);
        $this->assertTrue($post->until_crm, 'goes while the CRM says it is actual (12-10); no CRM login here, so its 5 times');
        $this->assertSame('https://t.me/ismoil_m', $post->author_url);
        $this->assertSame(self::CHANNEL, $post->source_chat_id);
        $this->assertSame([], $this->contacts->asked, 'found in our people: Telegram is not asked');
        $this->assertSame([], $this->messages->sent, 'the admin is not bothered');
        $this->assertSame(11, SenderBotRelay::cursor()['last_id']);

        $this->app->make(SenderBotDelivery::class)->dispatch(new BotApi(self::TOKEN), fn () => null);

        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all(), 'the bot is not in the channel: never copied');
        $sent = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params'];
        $this->assertStringStartsWith('EGS22142', $sent['text']);
        $this->assertStringContainsString('+998933891467', $sent['text']);
        /* The manager's name is plain text, no link on it (the owner, 12-03), and no "✍️ Telegram" line. */
        $this->assertStringContainsString("+998933891467\nMUSAYEV ISMOIL DILSHOD O'G'LI", $sent['text']);
        $this->assertStringNotContainsString('Telegram:', $sent['text']);
        $nameAt = intdiv(strlen(mb_convert_encoding(mb_substr($sent['text'], 0, mb_strpos($sent['text'], 'MUSAYEV')), 'UTF-16LE', 'UTF-8')), 2);
        $this->assertNull(collect($sent['entities'] ?? [])->first(fn (array $e) => $e['type'] === 'text_link' && $e['offset'] === $nameAt), 'no link on the name');
        $this->assertStringNotContainsString('t.me', json_encode($sent['entities'] ?? []), 'no t.me link anywhere in the text');
        $this->assertStringNotContainsString('ismoil_m', json_encode($sent['entities'] ?? []), 'no link to the manager in the text (12-07)');
        $group = TelegramSenderBotGroup::query()->where('chat_id', -1001)->value('id');
        $this->assertSame('https://postixai.uz/t/ismoil_m?k=a&p=' . $post->id . '&g=' . $group, $sent['reply_markup']['inline_keyboard'][0][0]['url'], 'the button goes through our site again (12-16)');
        $this->assertSame('success', $sent['reply_markup']['inline_keyboard'][0][0]['style']);

        /* 5 times, an hour apart (the owner, 12-02): the first round went, 4 are queued. */
        $post->refresh();
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->status);
        $this->assertSame([1, 5, 60], [$post->sent_times, $post->times, $post->interval_minutes]);
        $this->assertEqualsWithDelta(now()->addHour()->getTimestamp(), $post->next_at->getTimestamp(), 5);
    }

    public function test_the_manager_in_the_bot_gets_their_new_request_with_the_buttons_to_stop_it(): void
    {
        $ours = OperationUser::query()->create(['name' => 'ALIYEV ALI', 'name_normalized' => 'ALIYEV ALI', 'telegram_id' => 7001]);
        $person = TelegramSenderBotUser::query()->create(['telegram_user_id' => 7001, 'operation_user_id' => $ours->id, 'language' => 'ru', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);
        $this->seen(10);
        $this->channelHas(11, 'EGS1', '+998933891467', 'ALIYEV ALI');

        $this->poll();

        $post = TelegramSenderBotPost::query()->sole();
        $this->assertSame($ours->id, $post->author_operation_user_id);
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->status);

        $told = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', 7001)['params'];
        $this->assertStringContainsString('EGS1', $told['text']);
        $this->assertStringContainsString('поставлен в рассылку', $told['text']);
        $this->assertContains('c:stop:' . $post->id, collect($told['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all());

        /* Their cargo turned off: the next one waits paused, and nothing goes to the groups. */
        $person->forceFill(['cargo_off' => true])->save();
        $this->sent = [];
        $this->channelHas(12, 'EGS2', '+998933891467', 'ALIYEV ALI');
        $this->poll();

        $held = TelegramSenderBotPost::query()->where('relay_ref', 'EGS2')->sole();
        $this->assertSame(TelegramSenderBotPost::STATUS_PAUSED, $held->status);
        $this->assertStringContainsString('ждёт на паузе', collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', 7001)['params']['text']);

        $this->sent = [];
        $post->forceFill(['status' => TelegramSenderBotPost::STATUS_STOPPED])->save();
        $this->app->make(SenderBotDelivery::class)->dispatch(new BotApi(self::TOKEN), fn () => null);
        $this->assertSame([], collect($this->sent)->where('params.chat_id', -1001)->all());
    }

    public function test_a_test_channel_is_read_too_and_may_repeat_a_code(): void
    {
        $this->seen(10);
        SenderBotRelay::save(true, null, 5, ['test_channel' => 'https://t.me/my_test_cargo']);
        $this->assertSame('my_test_cargo', SenderBotRelay::options()['test_channel']);
        $this->messages->byPeer['@my_test_cargo'] = [];

        /* The first look only remembers where it is, as with the real one. */
        $this->poll();
        $this->assertSame(0, SenderBotRelay::cursor(test: true)['last_id']);
        $this->assertSame(10, SenderBotRelay::cursor()['last_id'], 'the real channel keeps its own place');

        foreach ([1, 2] as $id) {
            array_unshift($this->messages->byPeer['@my_test_cargo'], [
                '_' => 'message', 'id' => $id, 'peer_id' => -1009999, 'date' => now()->getTimestamp(),
                'message' => $this->request('EGS1', '+998933891467', 'ALIYEV ALI'),
            ]);
        }

        $this->poll();

        /* The same code twice: a test may repeat. */
        $this->assertSame(['EGS1', 'EGS1'], TelegramSenderBotPost::query()->orderBy('id')->pluck('relay_ref')->all());
        $this->assertSame([false, false], TelegramSenderBotPost::query()->orderBy('id')->pluck('until_crm')->all(), 'a test request is not asked of the CRM');
        $this->assertSame(2, SenderBotRelay::cursor(test: true)['last_id']);

        /* Emptied in the panel: off, and the real channel is untouched. */
        SenderBotRelay::save(true, null, 5, ['test_channel' => '']);
        $this->assertSame('', SenderBotRelay::options()['test_channel']);
        $this->assertSame('egsgrouplogisticsrequest', SenderBotRelay::options()['channel']);
    }

    public function test_the_rounds_and_the_managers_button_are_set_in_the_panel(): void
    {
        SenderBotRelay::save(true, null, 3, ['interval' => 30, 'quick_times' => 2, 'quick_interval' => 90, 'notify_authors' => false]);

        $this->assertSame(
            ['times' => 3, 'interval' => 30, 'quick_times' => 2, 'quick_interval' => 90, 'notify_authors' => false],
            array_intersect_key(SenderBotRelay::options(), array_flip(['times', 'interval', 'quick_times', 'quick_interval', 'notify_authors'])),
        );

        /* Saved without the rest (the old form): what was set stays. */
        SenderBotRelay::save(true, null, 4);
        $this->assertSame(30, SenderBotRelay::options()['interval']);
        $this->assertFalse(SenderBotRelay::options()['notify_authors']);
    }

    public function test_the_link_is_found_by_the_phone_in_telegram_and_kept(): void
    {
        $this->contacts->users['+998946551144'] = ['_' => 'user', 'id' => 501, 'username' => 'farxod_x'];
        $this->seen(10);
        $this->channelHas(11, 'EGS22220', '+998946551144', 'XASANOV FARXOD TAXIROVICH');

        $this->poll();

        $this->assertSame('https://t.me/farxod_x', TelegramSenderBotPost::query()->sole()->author_url);
        $author = TelegramSenderBotRelayAuthor::query()->sole();
        $this->assertSame(TelegramSenderBotRelayAuthor::STATUS_FOUND, $author->status);
        $this->assertSame(TelegramSenderBotRelayAuthor::SOURCE_TELEGRAM, $author->source);
        $this->assertSame(501, $author->telegram_user_id);

        /* The next request of the same manager: the kept link, Telegram not asked again. */
        $this->channelHas(12, 'EGS22221', '+998946551144', 'XASANOV FARXOD TAXIROVICH');
        $this->poll();

        $this->assertSame(['+998946551144'], $this->contacts->asked);
        $this->assertSame(2, TelegramSenderBotPost::query()->whereNotNull('author_url')->count());
    }

    public function test_no_link_the_request_goes_without_the_button_and_the_admin_is_told_once(): void
    {
        $this->contacts->users['+998933890039'] = ['_' => 'user', 'id' => 502];
        $this->seen(10);
        $this->channelHas(11, 'EGS22227', '+998933890039', 'ABDUKARIM TOSHMUQUMOV');

        $this->poll();

        $post = TelegramSenderBotPost::query()->sole();
        $this->assertNull($post->author_url);
        $this->assertSame(TelegramSenderBotRelayAuthor::STATUS_NO_USERNAME, TelegramSenderBotRelayAuthor::query()->sole()->status);

        $this->assertSame([], $this->messages->sent, "never from Shohruh's account");
        $told = collect($this->sent)->where('method', 'sendMessage')->where('params.chat_id', self::ADMIN)->values();
        $this->assertCount(1, $told, 'the sender bot itself tells the main admin');
        $this->assertStringContainsString('EGS22227', $told[0]['params']['text']);
        $this->assertStringContainsString('ABDUKARIM TOSHMUQUMOV', $told[0]['params']['text']);
        $this->assertStringContainsString('+998933890039', $told[0]['params']['text']);

        $this->app->make(SenderBotDelivery::class)->dispatch(new BotApi(self::TOKEN), fn () => null);

        $sent = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params'];
        $rows = $sent['reply_markup']['inline_keyboard'];
        $this->assertNotContains('success', array_column($rows[0], 'style'), 'no green button without a link');
        $this->assertStringNotContainsString('Telegram:', $sent['text'], 'no link line without a link');

        /* The next request of the same manager the same day: no second message to the admin. */
        $this->channelHas(12, 'EGS22228', '+998933890039', 'ABDUKARIM TOSHMUQUMOV');
        $this->poll();

        $this->assertSame(2, TelegramSenderBotPost::query()->count());
        $this->assertCount(1, collect($this->sent)->where('method', 'sendMessage')->where('params.chat_id', self::ADMIN));
    }

    public function test_a_repeated_or_old_request_is_not_posted(): void
    {
        $this->seen(10);
        $this->channelHas(11, 'EGS1', '+998933891467', 'ALIYEV ALI');
        $this->channelHas(12, 'EGS1', '+998933891467', 'ALIYEV ALI');
        $this->channelHas(13, 'EGS2', '+998933891467', 'ALIYEV ALI', date: now()->subHours(3)->getTimestamp());

        $this->poll();

        $this->assertSame(['EGS1'], TelegramSenderBotPost::query()->pluck('relay_ref')->all());
        $this->assertSame(13, SenderBotRelay::cursor()['last_id']);
    }

    public function test_off_reads_nothing(): void
    {
        $this->seen(10);
        $this->channelHas(11, 'EGS1', '+998933891467', 'ALIYEV ALI');

        SenderBotRelay::save(false, null, 1);
        $this->poll();
        $this->assertSame(0, TelegramSenderBotPost::query()->count());

        SenderBotRelay::save(true, null, 1);
        $this->poll();
        $this->assertSame(1, TelegramSenderBotPost::query()->count());
    }

    /** A post that comes while the channel is read is taken right after, not at the next check. */
    public function test_a_post_during_a_read_makes_one_more_read(): void
    {
        $this->seen(10);
        $this->channelHas(11, 'EGS1', '+998933891467', 'ALIYEV ALI');
        $this->messages->during = function (): void {
            $this->channelHas(12, 'EGS2', '+998933891468', 'VALIYEV VALI');
            $this->poll();
        };

        $this->poll();

        $this->assertEqualsCanonicalizing(['EGS1', 'EGS2'], TelegramSenderBotPost::query()->pluck('relay_ref')->all());
        $this->assertSame(12, SenderBotRelay::cursor()['last_id']);
    }

    /** No listener on at all (12-02 on prod): Driver Check reads the channel anyway. */
    public function test_reads_with_no_listener_on(): void
    {
        TelegramListener::query()->create(['key' => 'spare', 'name' => 'Spare', 'telegram_account_id' => 7, 'is_enabled' => false]);
        $this->seen(10);
        $this->channelHas(11, 'EGS1', '+998933891467', 'ALIYEV ALI');

        $this->poll();

        $this->assertSame(['EGS1'], TelegramSenderBotPost::query()->pluck('relay_ref')->all());
    }

    private function poll(): void
    {
        $this->app->make(SenderBotRelay::class)->poll($this->telegram);
    }

    private function seen(int $lastId): void
    {
        TelegramSetting::set(SenderBotRelay::CURSOR_KEY, ['last_id' => $lastId, 'chat_id' => null, 'channel' => SenderBotRelay::DEFAULTS['channel']]);
    }

    private function channelHas(int $id, string $ref, string $phone, string $name, ?int $date = null): void
    {
        array_unshift($this->messages->history, [
            '_' => 'message',
            'id' => $id,
            'peer_id' => self::CHANNEL,
            'date' => $date ?? now()->getTimestamp(),
            'message' => $this->request($ref, $phone, $name),
        ]);
    }

    private function request(string $ref, string $phone, string $name): string
    {
        return "{$ref}\n\n🇺🇿 Наманган, Узбекистан → 🇷🇺 Иваново, Россия\n\n🚚 Тент: Объём: 96 M3\n⚖️ Вес: 22 Т\n📦 Кол-во машин: 2\n🗓 Дата погрузки: 01.12.2026\n\n🪝🏗 Задняя\n\n📞💬 {$phone}\n{$name}";
    }
}
