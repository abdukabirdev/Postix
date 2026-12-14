<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotService;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Models\Role;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The profile bot (Zanjeer Security): the webhook forwarded by izicrm.uz
 * keeps every update once, the profiles the bot is added to, the token
 * and the webhook set from the panel. Telegram is faked at the HTTP level.
 */
final class SecurityBotTest extends TestCase
{
    private const TOKEN = '123456789:AAssssssssssssssssssssssssssssssssss';

    private const SECRET = 'HeA0T1fbwkshVp795JrpdLIdUZSlnQDp6NDscJ0mOjs';

    private const OWNER = 7001;

    private const CLIENT = 8002;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    /** @var array<string, callable> */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_12_14_100000_create_telegram_security_bot_tables.php'))->up();

        Http::fake(function (Request $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $params = $request->data();
            $this->sent[] = ['method' => $method, 'params' => $params];

            if (isset($this->answers[$method])) {
                return Http::response(($this->answers[$method])($params));
            }

            return Http::response(match ($method) {
                'getMe' => ['ok' => true, 'result' => ['id' => 600, 'is_bot' => true, 'first_name' => 'Zanjeer', 'username' => 'zanjeer_security_bot', 'can_connect_to_business' => true]],
                'getBusinessConnection' => ['ok' => true, 'result' => $this->connection('bc-late', 7003)],
                default => ['ok' => true, 'result' => true],
            });
        });
    }

    public function test_a_forwarded_update_needs_the_secret_and_is_kept_once(): void
    {
        $this->connected();
        $update = ['update_id' => 10, 'business_message' => $this->businessMessage('Salom', from: self::CLIENT)];

        $this->postJson('/api/telegram/security-bot/webhook', $update)->assertForbidden();
        $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Postix-Secret' => 'wrong'])->assertForbidden();
        $this->assertSame(0, TelegramSecurityBotUpdate::query()->count());

        $this->webhook($update)->assertOk()->assertExactJson(['ok' => true]);
        $this->webhook($update)->assertOk()->assertJson(['skipped' => 'duplicate']);

        $row = TelegramSecurityBotUpdate::query()->sole();
        $this->assertSame(TelegramSecurityBotUpdate::BUSINESS_MESSAGE, $row->type);
        $this->assertSame('Salom', $row->text);
        $this->assertSame('text', $row->kind);
        $this->assertSame(self::CLIENT, $row->from_id);
        $this->assertSame('Client Bek', $row->from_name);
        $this->assertSame($update, $row->payload);
        $this->assertNotNull($this->app->make(SecurityBotSettings::class)->state()['update_at']);
    }

    public function test_the_bot_added_to_a_profile_is_kept_and_tells_who_wrote_each_message(): void
    {
        $this->connected();

        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)])->assertOk();

        $profile = TelegramSecurityBotConnection::query()->sole();
        $this->assertSame('bc-1', $profile->connection_id);
        $this->assertSame(self::OWNER, $profile->user_id);
        $this->assertSame('Owner Ali', $profile->name);
        $this->assertSame('owner_ali', $profile->username);
        $this->assertTrue($profile->is_enabled);
        $this->assertSame(['can_reply' => true, 'can_read_messages' => true], $profile->rights);

        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Narxi qancha?', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('200$', from: self::OWNER, id: 2)]);
        $this->webhook(['update_id' => 4, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 3), 'text' => null, 'voice' => ['file_id' => 'v1']]]);
        $this->webhook(['update_id' => 5, 'deleted_business_messages' => ['business_connection_id' => 'bc-1', 'chat' => ['id' => self::CLIENT, 'type' => 'private'], 'message_ids' => [2, 3]]]);

        $rows = TelegramSecurityBotUpdate::query()->orderBy('update_id')->get()->keyBy('update_id');
        $this->assertFalse($rows[2]->outgoing);
        $this->assertTrue($rows[3]->outgoing);
        $this->assertSame('voice', $rows[4]->kind);
        $this->assertNull($rows[4]->text);
        $this->assertSame('#2, #3', $rows[5]->text);
        $this->assertNull($rows[5]->outgoing);
        $this->assertNotNull($profile->fresh()->last_update_at);

        /* Taken off the profile: the same profile, switched off. */
        $this->webhook(['update_id' => 6, 'business_connection' => [...$this->connection('bc-1', self::OWNER), 'is_enabled' => false]]);
        $this->assertFalse(TelegramSecurityBotConnection::query()->sole()->is_enabled);
    }

    public function test_a_message_of_a_profile_not_seen_yet_asks_telegram_who_it_is(): void
    {
        $this->connected();

        $this->webhook(['update_id' => 20, 'business_message' => [...$this->businessMessage('Hi', from: self::CLIENT), 'business_connection_id' => 'bc-late']]);

        $this->assertSame(['business_connection_id' => 'bc-late'], collect($this->sent)->where('method', 'getBusinessConnection')->last()['params']);
        $this->assertSame(7003, TelegramSecurityBotConnection::query()->where('connection_id', 'bc-late')->sole()->user_id);
        $this->assertFalse(TelegramSecurityBotUpdate::query()->sole()->outgoing);
    }

    public function test_an_update_is_left_while_the_bot_is_off_or_not_connected(): void
    {
        $update = ['update_id' => 30, 'business_message' => $this->businessMessage('x', from: self::CLIENT)];

        $this->webhook($update)->assertOk()->assertJson(['skipped' => 'disabled']);

        $this->connected();
        $this->app->make(SecurityBotSettings::class)->setEnabled(false);
        $this->webhook($update)->assertOk()->assertJson(['skipped' => 'disabled']);

        $this->assertSame(0, TelegramSecurityBotUpdate::query()->count());
    }

    public function test_a_connected_bot_gets_its_webhook_to_izicrm_with_the_business_updates(): void
    {
        $bot = $this->app->make(SecurityBotService::class)->connect(self::TOKEN);

        $this->assertSame(self::TOKEN, $this->app->make(SecurityBotSettings::class)->token());
        $this->assertTrue($bot['business']);
        $this->assertNull($bot['webhook_error']);
        $this->assertSame(['getMe', 'setWebhook'], collect($this->sent)->pluck('method')->all());

        $hook = collect($this->sent)->where('method', 'setWebhook')->last()['params'];
        $this->assertSame('https://izicrm.uz/api/telegram/postix-zanjeer-security', $hook['url']);
        $this->assertContains('business_message', $hook['allowed_updates']);
        $this->assertContains('business_connection', $hook['allowed_updates']);
        $this->assertContains('deleted_business_messages', $hook['allowed_updates']);
    }

    public function test_the_token_of_another_bot_of_the_project_is_refused(): void
    {
        $this->signIn();
        $this->app->make(SenderBotSettings::class)->saveToken(self::TOKEN, ['id' => 1, 'username' => 'egs_yuk_bot', 'name' => 'EGS']);

        $this->putJson(route('api.telegram.security-bot.connect'), ['token' => self::TOKEN])
            ->assertStatus(422)
            ->assertJson(['message' => __('driver_check.security_bot.errors.taken')]);

        $this->assertNull($this->app->make(SecurityBotSettings::class)->token());
        $this->assertSame([], $this->sent);
    }

    public function test_the_panel_connects_the_bot_and_warns_of_the_business_mode(): void
    {
        $this->signIn();
        $this->answers['getMe'] = fn () => ['ok' => true, 'result' => ['id' => 600, 'is_bot' => true, 'first_name' => 'Zanjeer', 'username' => 'zanjeer_security_bot']];

        $message = $this->putJson(route('api.telegram.security-bot.connect'), ['token' => self::TOKEN])->assertOk()->json('message');

        $this->assertStringContainsString('@zanjeer_security_bot', $message);
        $this->assertStringContainsString(__('driver_check.security_bot.messages.business_off'), $message);

        $this->getJson(route('api.telegram.security-bot'))->assertOk()->assertJson([
            'bot' => ['connected' => true, 'enabled' => true, 'username' => 'zanjeer_security_bot', 'business' => false],
            'webhook_url' => 'https://izicrm.uz/api/telegram/postix-zanjeer-security',
        ]);

        /* Turned on in @BotFather since: the webhook page asks the bot again. */
        unset($this->answers['getMe']);
        $this->answers['getWebhookInfo'] = fn () => ['ok' => true, 'result' => ['url' => 'https://izicrm.uz/api/telegram/postix-zanjeer-security', 'pending_update_count' => 0, 'allowed_updates' => ['message', 'business_message']]];

        $this->getJson(route('api.telegram.security-bot.hook'))->assertOk()->assertJson([
            'webhook' => ['ours' => true, 'business' => true, 'pending' => 0],
            'business' => true,
        ]);

        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false])->assertOk();
        $this->assertFalse($this->app->make(SecurityBotSettings::class)->enabled());

        $this->deleteJson(route('api.telegram.security-bot.disconnect'))->assertOk();
        $this->assertNull($this->app->make(SecurityBotSettings::class)->token());
    }

    public function test_the_panel_lists_the_profiles_and_what_came_in(): void
    {
        $this->connected();
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Narxi qancha?', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('200$', from: self::OWNER, id: 2)]);
        $this->webhook(['update_id' => 4, 'edited_business_message' => $this->businessMessage('250$', from: self::OWNER, id: 2)]);
        $this->signIn();

        $this->getJson(route('api.telegram.security-bot.profiles'))->assertOk()->assertJson(['profiles' => [[
            'connection_id' => 'bc-1', 'name' => 'Owner Ali', 'enabled' => true,
            'rights' => ['can_reply', 'can_read_messages'],
            'messages' => 2, 'sent' => 1, 'received' => 1, 'chats' => 1,
        ]]]);

        $rows = $this->getJson(route('api.telegram.security-bot.inbox'))->assertOk()->json('rows');
        $this->assertSame([4, 3, 2, 1], array_column($rows, 'update_id'));
        $this->assertSame('Owner Ali', $rows[0]['profile']);

        $this->assertSame([3, 2], array_column($this->getJson(route('api.telegram.security-bot.inbox', ['filter' => 'messages']))->json('rows'), 'update_id'));
        $this->assertSame([2], array_column($this->getJson(route('api.telegram.security-bot.inbox', ['search' => 'narxi']))->json('rows'), 'update_id'));

        $newest = TelegramSecurityBotUpdate::query()->where('update_id', 3)->value('id');
        $this->assertSame([4], array_column($this->getJson(route('api.telegram.security-bot.inbox', ['after' => $newest]))->json('rows'), 'update_id'));

        $this->getJson(route('api.telegram.security-bot.inbox.show', $newest))->assertOk()->assertJson(['payload' => ['update_id' => 3]]);

        $this->getJson(route('api.telegram.security-bot'))->assertOk()->assertJson(['counts' => [
            'profiles' => 1, 'profiles_on' => 1, 'messages_today' => 2, 'updates_today' => 4,
        ]]);
    }

    private function connected(): void
    {
        $this->app->make(SecurityBotSettings::class)->saveToken(self::TOKEN, ['id' => 600, 'username' => 'zanjeer_security_bot', 'name' => 'Zanjeer', 'business' => true]);
    }

    private function webhook(array $update): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Postix-Secret' => self::SECRET]);
    }

    private function connection(string $id, int $owner): array
    {
        return [
            'id' => $id,
            'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Owner', 'last_name' => 'Ali', 'username' => 'owner_ali'],
            'user_chat_id' => $owner,
            'date' => 1765700000,
            'rights' => ['can_reply' => true, 'can_read_messages' => true],
            'is_enabled' => true,
        ];
    }

    private function businessMessage(string $text, int $from, int $id = 1): array
    {
        return [
            'business_connection_id' => 'bc-1',
            'message_id' => $id,
            'from' => $from === self::OWNER
                ? ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'Owner', 'last_name' => 'Ali']
                : ['id' => self::CLIENT, 'is_bot' => false, 'first_name' => 'Client', 'last_name' => 'Bek'],
            'chat' => ['id' => self::CLIENT, 'type' => 'private', 'first_name' => 'Client', 'last_name' => 'Bek'],
            'date' => 1765700100,
            'text' => $text,
        ];
    }

    private function signIn(): void
    {
        foreach (['users', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
        });

        $role = Role::query()->create(['name' => 'driverCheck']);

        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));
    }
}
