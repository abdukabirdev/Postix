<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\OutreachSender;
use App\Models\Telegram\TelegramListener;
use App\Models\Telegram\TelegramOutreachMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * What the account's API is asked: getInfo and messages->sendMessage.
 */
final class FakeOutreachApi
{
    /** @var array<string, array<string, mixed>> peer => what getInfo answers */
    public array $people = [];

    /** @var (callable(array<string, mixed>): mixed)|null */
    public $onSend = null;

    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public object $messages;

    public function __construct()
    {
        $api = $this;

        $this->messages = new class($api)
        {
            public function __construct(private FakeOutreachApi $api) {}

            public function sendMessage(array $params): array
            {
                if ($this->api->onSend !== null) {
                    ($this->api->onSend)($params);
                }

                $this->api->sent[] = $params;

                return ['_' => 'updateShortSentMessage', 'id' => 500 + count($this->api->sent)];
            }
        };
    }

    public function getInfo(mixed $peer): array
    {
        return $this->people[(string) $peer] ?? throw new RuntimeException('USERNAME_NOT_OCCUPIED');
    }
}

/**
 * The outreach to group admins: the token, the queue, the pace the listener
 * sends at, and the answers.
 */
class OutreachTest extends TestCase
{
    private const TOKEN = 'feed0000feed0000feed0000feed0000feed0000';

    private const SPARE = 7;

    private const WORKING = 8;

    private FakeOutreachApi $api;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['telegram_outreach_messages', 'telegram_listeners', 'telegram_accounts'] as $table) {
            Schema::dropIfExists($table);
        }

        (require base_path('database/migrations/2026_11_30_100000_create_telegram_outreach_messages_table.php'))->up();

        Schema::create('telegram_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('phone')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('username')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_listeners', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->unsignedBigInteger('telegram_account_id')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->json('duties')->nullable();
            $table->timestamps();
        });

        foreach ([self::SPARE, self::WORKING] as $id) {
            DB::table('telegram_accounts')->insert(['id' => $id, 'first_name' => 'Account ' . $id, 'created_at' => now(), 'updated_at' => now()]);
        }

        TelegramListener::query()->create(['key' => 'spare', 'name' => 'Spare', 'telegram_account_id' => self::SPARE, 'is_enabled' => true, 'duties' => ['outreach']]);
        TelegramListener::query()->create(['key' => 'ceo', 'name' => 'CEO', 'telegram_account_id' => self::WORKING, 'is_enabled' => true, 'duties' => ['scheduled_messages']]);

        config()->set('services.telegram.reader_token', self::TOKEN);

        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', config('app.timezone')));

        $this->api = new FakeOutreachApi();
        $this->api->people['@admin_one'] = ['type' => 'user', 'bot_api_id' => 1001, 'User' => ['id' => 1001, 'first_name' => 'Ali', 'username' => 'admin_one']];
        $this->api->people['1001'] = $this->api->people['@admin_one'];
        $this->api->people['@admin_two'] = ['type' => 'user', 'bot_api_id' => 1002, 'User' => ['id' => 1002, 'first_name' => 'Vali', 'username' => 'admin_two']];
        $this->api->people['@admin_three'] = ['type' => 'user', 'bot_api_id' => 1003, 'User' => ['id' => 1003, 'first_name' => 'Gani', 'username' => 'admin_three']];
        $this->api->people['@reklama_bot'] = ['type' => 'bot', 'bot_api_id' => 1004, 'User' => ['id' => 1004, 'bot' => true, 'username' => 'reklama_bot']];
        $this->api->people['@some_channel'] = ['type' => 'channel', 'bot_api_id' => -1001234, 'Chat' => ['id' => 1234]];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function queue(array $data, string $token = self::TOKEN): \Illuminate\Testing\TestResponse
    {
        return $this->withToken($token)->postJson('/api/telegram/outreach/messages', $data + [
            'account' => self::SPARE,
            'campaign' => 'ads-dec',
            'text' => 'Assalomu alaykum! Guruhingizda reklama narxi qancha?',
        ]);
    }

    private function flush(): void
    {
        app(OutreachSender::class)->flush($this->api, self::SPARE);
    }

    public function test_a_wrong_or_missing_token_gets_404(): void
    {
        $this->queue(['to' => '@admin_one'], 'wrong-token-wrong-token-wrong-token-00')->assertNotFound();
        $this->getJson('/api/telegram/outreach/accounts')->assertNotFound();
    }

    public function test_only_a_listener_switched_on_for_outreach_may_send(): void
    {
        $this->queue(['to' => '@admin_one', 'account' => self::WORKING])->assertStatus(422);

        $this->queue(['to' => '@admin_one', 'source' => 'about', 'groups' => [['id' => -100500, 'title' => 'Taxi Toshkent', 'username' => 'taxi_tosh', 'members' => 12000]]])
            ->assertCreated()
            ->assertJsonPath('message.status', 'pending')
            ->assertJsonPath('message.groups.0.members', 12000);

        $this->withToken(self::TOKEN)->getJson('/api/telegram/outreach/accounts')
            ->assertOk()
            ->assertJsonCount(1, 'accounts')
            ->assertJsonPath('accounts.0.account.id', self::SPARE);
    }

    public function test_one_first_message_per_person_and_a_followup_only_after_it_went(): void
    {
        $this->queue(['to' => '@admin_one'])->assertCreated();
        $this->queue(['to' => 'Admin_One'])->assertStatus(409);

        $this->queue(['to' => '@admin_one', 'kind' => 'followup', 'text' => 'Javob kutamiz'])->assertStatus(422);

        $this->flush();

        /* Sent: known by id now, a followup by either goes. */
        $this->queue(['to' => '1001', 'kind' => 'followup', 'text' => 'Javob kutamiz'])
            ->assertCreated()
            ->assertJsonPath('message.to.username', 'admin_one');
    }

    public function test_it_sends_one_at_a_time_100_an_hour_any_hour(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 23:30:00', config('app.timezone')));

        foreach (['@admin_one', '@admin_two', '@admin_three'] as $to) {
            $this->queue(['to' => $to])->assertCreated();
        }

        $this->flush();
        $this->flush();

        $this->assertCount(1, $this->api->sent);
        $this->assertSame(1001, $this->api->sent[0]['peer']);

        $first = TelegramOutreachMessage::query()->orderBy('id')->first();
        $this->assertSame('sent', $first->status);
        $this->assertSame(1001, $first->target_user_id);
        $this->assertSame('Ali', $first->target_name);
        $this->assertSame(501, $first->telegram_message_id);

        Carbon::setTestNow(now()->addSeconds(30));
        $this->flush();
        $this->assertCount(1, $this->api->sent);

        Carbon::setTestNow(now()->addSeconds(7));
        $this->flush();
        $this->assertCount(2, $this->api->sent);

        Carbon::setTestNow(now()->addSeconds(37));
        $this->flush();
        $this->assertCount(3, $this->api->sent);
    }

    public function test_a_followup_goes_before_new_people(): void
    {
        $this->queue(['to' => '@admin_one'])->assertCreated();
        $this->queue(['to' => '@admin_two'])->assertCreated();
        $this->flush();

        $this->queue(['to' => '@admin_one', 'kind' => 'followup', 'text' => 'Narx: 100 000 som / hafta'])->assertCreated();

        Carbon::setTestNow(now()->addSeconds(37));
        $this->flush();

        $this->assertCount(2, $this->api->sent);
        $this->assertSame('Narx: 100 000 som / hafta', $this->api->sent[1]['message']);
        $this->assertSame('pending', TelegramOutreachMessage::query()->where('target_username', 'admin_two')->value('status'));
    }

    public function test_peer_flood_rests_the_account_and_the_message_waits(): void
    {
        $this->queue(['to' => '@admin_one'])->assertCreated();

        $this->api->onSend = static fn () => throw new RuntimeException('PEER_FLOOD');
        $this->flush();

        $row = TelegramOutreachMessage::query()->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNotNull(app(OutreachSender::class)->pausedUntil(self::SPARE));

        $this->api->onSend = null;
        Carbon::setTestNow(now()->addMinutes(30));
        $this->flush();
        $this->assertSame([], $this->api->sent);

        $this->withToken(self::TOKEN)->postJson('/api/telegram/outreach/accounts/' . self::SPARE . '/resume')
            ->assertOk()
            ->assertJsonPath('outreach.paused_until', null);

        $this->flush();
        $this->assertCount(1, $this->api->sent);
    }

    public function test_a_bot_a_channel_or_an_unknown_username_fails_without_sending(): void
    {
        $this->queue(['to' => '@reklama_bot'])->assertCreated();
        $this->queue(['to' => '@some_channel'])->assertCreated();
        $this->queue(['to' => '@nobody_here'])->assertCreated();

        foreach (range(1, 3) as $_) {
            Cache::flush();
            $this->flush();
        }

        $this->assertSame([], $this->api->sent);
        $this->assertSame(3, TelegramOutreachMessage::query()->where('status', 'failed')->count());
        $this->assertStringContainsString('USERNAME_NOT_OCCUPIED', (string) TelegramOutreachMessage::query()->where('target_username', 'nobody_here')->value('error'));
    }

    public function test_an_answer_is_written_down_and_listed(): void
    {
        $this->queue(['to' => '@admin_one'])->assertCreated();
        $this->flush();

        $this->assertFalse(app(OutreachSender::class)->noteReply(self::SPARE, 9999, 'kim bu?'));
        $this->assertTrue(app(OutreachSender::class)->noteReply(self::SPARE, 1001, 'Salom, haftasiga 150 ming'));

        $this->withToken(self::TOKEN)->getJson('/api/telegram/outreach/messages?campaign=ads-dec&replied=1')
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.last_reply_text', 'Salom, haftasiga 150 ming')
            ->assertJsonPath('messages.0.replies', 1)
            ->assertJsonPath('messages.0.to.link', 'https://t.me/admin_one');
    }

    public function test_a_waiting_message_can_be_taken_back(): void
    {
        $id = $this->queue(['to' => '@admin_one'])->assertCreated()->json('message.id');

        $this->withToken(self::TOKEN)->deleteJson("/api/telegram/outreach/messages/{$id}")
            ->assertOk()
            ->assertJsonPath('message.status', 'cancelled');

        $this->flush();
        $this->assertSame([], $this->api->sent);

        /* Taken back, the person can be written to again. */
        $this->queue(['to' => '@admin_one'])->assertCreated();
    }
}
