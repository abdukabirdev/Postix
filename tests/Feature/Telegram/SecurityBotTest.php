<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotMedia;
use App\Application\Telegram\SecurityBot\SecurityBotOnboarding;
use App\Application\Telegram\SecurityBot\SecurityBotPrefs;
use App\Application\Telegram\SecurityBot\SecurityBotService;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Models\Role;
use App\Models\Telegram\TelegramSecurityBotBurst;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use App\Models\Telegram\TelegramSecurityBotUser;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The profile bot (Zanjeer Security): the webhook (straight from Telegram)
 * keeps every update once, the profiles the bot is added to, the token
 * and the webhook set from the panel. Telegram is faked at the HTTP level.
 */
final class SecurityBotTest extends TestCase
{
    private const TOKEN = '123456789:AAssssssssssssssssssssssssssssssssss';

    private const SECRET = 'HeA0T1fbwkshVp795JrpdLIdUZSlnQDp6NDscJ0mOjs';

    private const OWNER = 7001;

    private const CLIENT = 8002;

    private const PASSWORD = 'panel-secret';

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    /** @var array<string, callable> */
    private array $answers = [];

    /** The files kept and the exports made here: a folder of their own, gone after. */
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_12_14_100000_create_telegram_security_bot_tables.php'))->up();
        (include database_path('migrations/2026_12_14_120000_add_deletion_notices_to_telegram_security_bot.php'))->up();
        (include database_path('migrations/2026_12_14_140000_add_owner_tools_to_telegram_security_bot.php'))->up();
        (include database_path('migrations/2026_12_16_130000_add_retry_times_to_telegram_security_bot_updates.php'))->up();
        (include database_path('migrations/2026_12_14_160000_create_telegram_security_bot_users_table.php'))->up();
        (include database_path('migrations/2026_12_15_100000_create_telegram_bot_payment_tables.php'))->up();
        (include database_path('migrations/2026_12_21_140000_add_months_to_telegram_bot_subscriptions.php'))->up();
        (include database_path('migrations/2026_12_19_120000_add_status_to_telegram_security_bot_users.php'))->up();
        (include database_path('migrations/2026_12_21_100000_create_telegram_bot_coupons_and_grants.php'))->up();
        (include database_path('migrations/2026_12_21_110000_create_telegram_bot_broadcasts.php'))->up();
        (include database_path('migrations/2026_12_21_150000_add_buttons_to_telegram_bot_broadcasts.php'))->up();
        (include database_path('migrations/2026_12_21_120000_create_telegram_bot_owed_replies.php'))->up();

        $this->storage = sys_get_temp_dir() . '/security-bot-test-' . uniqid();
        $this->app->useStoragePath($this->storage);

        /* No breath between two messages to the owner here. */
        config(['services.telegram.security_bot_gap_ms' => 0]);

        /* The admin of the bots is the test profile's owner: let in at once. */
        $this->app->make(SenderBotSettings::class)->saveNotify((string) self::OWNER, null, true);

        /* The base's operators: the one getBusinessConnection answers with is one of them. */
        Schema::create('operation_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->nullable();
            $table->string('role', 16)->default('operation');
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        DB::table('operation_users')->insert(['name' => 'Late', 'telegram_id' => 7003, 'created_at' => now(), 'updated_at' => now()]);

        /* The test profile's owner and the late one have accepted the terms; the first steps have a test of their own. */
        $this->agreed(self::OWNER, 7003);

        Http::fake(function (Request $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $params = self::flat($request->data());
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

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_an_update_needs_the_secret_and_is_kept_once(): void
    {
        $this->connected();
        $update = ['update_id' => 10, 'business_message' => $this->businessMessage('Salom', from: self::CLIENT)];

        $this->postJson('/api/telegram/security-bot/webhook', $update)->assertForbidden();
        $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Postix-Secret' => 'wrong'])->assertForbidden();
        $this->assertSame(0, TelegramSecurityBotUpdate::query()->count());

        $this->webhook($update)->assertOk()->assertExactJson(['ok' => true]);
        $this->webhook($update)->assertOk()->assertJson(['skipped' => true]);

        $row = TelegramSecurityBotUpdate::query()->sole();
        $this->assertSame(TelegramSecurityBotUpdate::BUSINESS_MESSAGE, $row->type);
        $this->assertSame('Salom', $row->text);
        $this->assertSame('text', $row->kind);
        $this->assertSame(self::CLIENT, $row->from_id);
        $this->assertSame('Client Bek', $row->from_name);
        $this->assertSame($update, $row->payload);
        $this->assertNotNull($this->app->make(SecurityBotSettings::class)->state()['update_at']);

        /* As izicrm forwarded it before 12-16, until the webhook is set again: still taken. */
        $this->postJson('/api/telegram/security-bot/webhook', ['update_id' => 11, 'business_message' => $this->businessMessage('Yana', from: self::CLIENT)], ['X-Postix-Secret' => self::SECRET])
            ->assertOk()
            ->assertExactJson(['ok' => true]);
        $this->assertSame(2, TelegramSecurityBotUpdate::query()->count());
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

        /* Taken off the profile: the same profile, switched off, the owner told what becomes of the rest. */
        $this->sent = [];
        $this->webhook(['update_id' => 6, 'business_connection' => [...$this->connection('bc-1', self::OWNER), 'is_enabled' => false]]);
        $this->assertFalse(TelegramSecurityBotConnection::query()->sole()->is_enabled);
        $this->assertNotNull(TelegramSecurityBotConnection::query()->sole()->disconnected_at);
        $this->assertStringContainsString('Бот отключён от профиля', $this->only('sendMessage')['text']);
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

    public function test_a_connected_bot_gets_its_webhook_straight_to_our_site_with_the_secret_and_the_business_updates(): void
    {
        $bot = $this->app->make(SecurityBotService::class)->connect(self::TOKEN);

        $this->assertSame(self::TOKEN, $this->app->make(SecurityBotSettings::class)->token());
        $this->assertTrue($bot['business']);
        $this->assertNull($bot['webhook_error']);
        $this->assertSame(['getMe', 'setWebhook'], collect($this->sent)->pluck('method')->all());

        $hook = collect($this->sent)->where('method', 'setWebhook')->last()['params'];
        $this->assertSame('https://postixai.uz/api/telegram/security-bot/webhook', $hook['url']);
        $this->assertSame(SecurityBotService::SECRET, $hook['secret_token']);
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
            'webhook_url' => 'https://postixai.uz/api/telegram/security-bot/webhook',
        ]);

        /* Turned on in @BotFather since: the webhook page asks the bot again. */
        unset($this->answers['getMe']);
        $this->answers['getWebhookInfo'] = fn () => ['ok' => true, 'result' => ['url' => 'https://postixai.uz/api/telegram/security-bot/webhook', 'pending_update_count' => 0, 'allowed_updates' => ['message', 'business_message']]];

        $this->getJson(route('api.telegram.security-bot.hook'))->assertOk()->assertJson([
            'webhook' => ['ours' => true, 'business' => true, 'pending' => 0],
            'business' => true,
        ]);

        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false, 'password' => self::PASSWORD])->assertOk();
        $this->assertFalse($this->app->make(SecurityBotSettings::class)->enabled());

        $this->deleteJson(route('api.telegram.security-bot.disconnect'), ['password' => self::PASSWORD])->assertOk();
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

    public function test_a_deleted_message_of_the_other_side_comes_to_the_owner_with_what_it_said(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Narxi 200$ <b>ok</b>', from: self::CLIENT)]);
        $this->sent = [];

        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])])->assertOk();

        $notice = $this->only('sendMessage');
        $this->assertSame(self::OWNER, $notice['chat_id']);
        $this->assertSame('HTML', $notice['parse_mode']);
        $this->assertStringContainsString('Удалено сообщение', $notice['text']);
        $this->assertStringContainsString('<a href="tg://user?id=' . self::CLIENT . '">Client Bek</a>', $notice['text']);
        $this->assertStringContainsString('<blockquote>Narxi 200$ &lt;b&gt;ok&lt;/b&gt;</blockquote>', $notice['text']);
        $this->assertMatchesRegularExpression('~</blockquote>\n<i>🕓 [0-9.,: ]+ · 🗑 [0-9:]+</i>$~u', $notice['text']);
        $buttons = collect($notice['reply_markup']['inline_keyboard'])->flatten(1);
        $this->assertSame('tg://user?id=' . self::CLIENT, $buttons->firstWhere('text', '💬 Открыть чат')['url']);
        $this->assertSame('sb:mute:' . self::CLIENT, $buttons->firstWhere('text', '🔕 Не присылать по этому чату')['callback_data']);
        $this->assertStringNotContainsString('ID ', $notice['text']);

        $deletion = TelegramSecurityBotUpdate::query()->where('update_id', 3)->sole();
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_SENT, $deletion->notice);
        $this->assertSame(1, $deletion->notify_tries);
        $this->assertNotNull(TelegramSecurityBotUpdate::query()->where('update_id', 2)->sole()->deleted_at);

        /* The same deletion again from Telegram: told once. */
        $this->sent = [];
        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])]);
        $this->assertSame([], $this->sent);
    }

    public function test_the_last_version_of_an_edited_message_is_told_and_the_owner_s_own_only_when_asked(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('200$', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'edited_business_message' => $this->businessMessage('250$', from: self::CLIENT)]);
        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Mening narxim', from: self::OWNER, id: 2)]);
        $this->sent = [];

        $this->webhook(['update_id' => 5, 'deleted_business_messages' => $this->deletion([1])]);
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString("👤 <b>Client Bek</b>\n<blockquote>250$</blockquote>", $text);
        $this->assertStringContainsString(' · изменено</i>', $text);

        /* The owner's own message: not by default. */
        $this->sent = [];
        $this->webhook(['update_id' => 6, 'deleted_business_messages' => $this->deletion([2])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_OWN, TelegramSecurityBotUpdate::query()->where('update_id', 6)->value('notice'));

        $this->app->make(SecurityBotSettings::class)->saveOptions(true, true);
        $this->webhook(['update_id' => 7, 'business_message' => $this->businessMessage('Yana', from: self::OWNER, id: 3)]);
        $this->webhook(['update_id' => 8, 'deleted_business_messages' => $this->deletion([3])]);
        /* Whose it was, above it: plain to see. */
        $own = $this->only('sendMessage')['text'];
        $this->assertStringContainsString("🙋 <b>Вы</b>\n<blockquote>Yana</blockquote>", $own);
        $this->assertStringNotContainsString('👤', $own);

        /* Switched off: nothing. */
        $this->app->make(SecurityBotSettings::class)->saveOptions(false, false);
        $this->sent = [];
        $this->webhook(['update_id' => 9, 'business_message' => $this->businessMessage('Off', from: self::CLIENT, id: 4)]);
        $this->webhook(['update_id' => 10, 'deleted_business_messages' => $this->deletion([4])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_OFF, TelegramSecurityBotUpdate::query()->where('update_id', 10)->value('notice'));
    }

    public function test_a_deleted_file_goes_again_by_its_file_id_and_several_come_under_one_head(): void
    {
        $this->profile();
        $photo = [...$this->businessMessage('', from: self::CLIENT, id: 5), 'text' => null, 'caption' => 'Hujjatlar', 'photo' => [['file_id' => 'small'], ['file_id' => 'big']]];
        $this->webhook(['update_id' => 2, 'business_message' => $photo]);
        $this->sent = [];

        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([5])]);
        $sent = $this->only('sendPhoto');
        $this->assertSame('big', $sent['photo']);
        $this->assertSame(self::OWNER, $sent['chat_id']);
        $this->assertStringContainsString('Удалено сообщение', $sent['caption']);
        $this->assertStringContainsString('<blockquote>Hujjatlar</blockquote>', $sent['caption']);

        /* A text, a voice and one the bot never saw: a head, then each in the chat's order. */
        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Birinchi', from: self::CLIENT, id: 6)]);
        $this->webhook(['update_id' => 5, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 7), 'text' => null, 'voice' => ['file_id' => 'voice-1', 'duration' => 3]]]);
        $this->sent = [];

        $this->webhook(['update_id' => 6, 'deleted_business_messages' => $this->deletion([7, 6, 99])]);

        $this->assertSame(['sendMessage', 'sendMessage', 'sendVoice'], array_column($this->sent, 'method'));
        $this->assertStringContainsString('Удалено 3 сообщения', $this->sent[0]['params']['text']);
        $this->assertStringContainsString('Без текста: 1', $this->sent[0]['params']['text']);
        $this->assertStringContainsString('<blockquote>Birinchi</blockquote>', $this->sent[1]['params']['text']);
        $this->assertSame('voice-1', $this->sent[2]['params']['voice']);
        $this->assertStringStartsWith("👤 <b>Client Bek</b>\n<i>🕓", $this->sent[2]['params']['caption']);

        /* A long text comes folded (a minute on: not a mass deletion). */
        $this->travel(2)->minutes();
        $this->webhook(['update_id' => 7, 'business_message' => $this->businessMessage(str_repeat('Uzun matn. ', 80), from: self::CLIENT, id: 8)]);
        $this->sent = [];
        $this->webhook(['update_id' => 8, 'deleted_business_messages' => $this->deletion([8])]);
        $this->assertStringContainsString('<blockquote expandable>Uzun matn.', $this->only('sendMessage')['text']);
    }

    public function test_a_file_telegram_will_not_take_is_said_in_words(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => [...$this->businessMessage('', from: self::CLIENT), 'text' => null, 'voice' => ['file_id' => 'voice-1']]]);
        $this->answers['sendVoice'] = fn () => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: VOICE_MESSAGES_FORBIDDEN'];
        $this->sent = [];

        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])]);

        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Голосовое — Telegram не дал переслать', $text);
        $this->assertStringNotContainsString('VOICE_MESSAGES_FORBIDDEN', $text);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_SENT, TelegramSecurityBotUpdate::query()->where('update_id', 3)->value('notice'));
    }

    public function test_a_notice_telegram_could_not_take_goes_again_and_a_refusal_is_shown_on_the_profile(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Salom', from: self::CLIENT)]);
        $this->answers['sendMessage'] = fn () => ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'];

        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])]);

        $deletion = TelegramSecurityBotUpdate::query()->where('update_id', 3)->sole();
        $this->assertNull($deletion->notice);
        $this->assertSame('Bad Gateway', $deletion->notify_error);
        $this->assertSame(1, $deletion->notify_tries);

        unset($this->answers['sendMessage']);

        /* One being sent right now (tried, no error yet) is not taken by the retry. */
        $this->webhook(['update_id' => 30, 'business_message' => $this->businessMessage('Hozir', from: self::CLIENT, id: 30)]);
        $this->app->make(SecurityBotSettings::class)->saveOptions(false, false);
        $this->webhook(['update_id' => 31, 'deleted_business_messages' => $this->deletion([30])]);
        $this->app->make(SecurityBotSettings::class)->saveOptions(true, false);
        TelegramSecurityBotUpdate::query()->where('update_id', 31)->update(['notice' => null, 'notified_at' => null, 'notify_tries' => 1]);

        /* The gaps grow (the owner, 12-16): a minute after the first try nothing goes yet. */
        $this->sent = [];
        $this->travel(30)->seconds();
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame([], array_values(array_filter($this->sent, static fn (array $call): bool => $call['method'] === 'sendMessage')));

        $this->travel(1)->minutes();
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertNull(TelegramSecurityBotUpdate::query()->where('update_id', 31)->value('notice'));

        $this->assertStringContainsString('<blockquote>Salom</blockquote>', $this->only('sendMessage')['text']);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_SENT, $deletion->fresh()->notice);
        $this->assertSame(2, $deletion->fresh()->notify_tries);

        /* The owner never started the bot: given up at once, and the profile says so. */
        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Ikkinchi', from: self::CLIENT, id: 2)]);
        $this->answers['sendMessage'] = fn () => ['ok' => false, 'error_code' => 403, 'description' => "Forbidden: bot can't initiate conversation with a user"];
        $this->webhook(['update_id' => 5, 'deleted_business_messages' => $this->deletion([2])]);

        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_FAILED, TelegramSecurityBotUpdate::query()->where('update_id', 5)->value('notice'));
        $this->assertStringContainsString("can't initiate", TelegramSecurityBotConnection::query()->sole()->welcome_error);

        /* Sent again from the panel once the owner pressed Start. */
        unset($this->answers['sendMessage']);
        $this->signIn();
        $this->sent = [];
        $id = TelegramSecurityBotUpdate::query()->where('update_id', 5)->value('id');

        $this->postJson(route('api.telegram.security-bot.inbox.notice', $id))->assertOk();
        $this->assertStringContainsString('<blockquote>Ikkinchi</blockquote>', $this->only('sendMessage')['text']);
        $this->assertNull(TelegramSecurityBotConnection::query()->sole()->welcome_error);
    }

    public function test_the_owner_is_greeted_once_and_start_says_whether_the_profile_is_connected(): void
    {
        $this->connected();

        $this->webhook(['update_id' => 1, 'business_connection' => [...$this->connection('bc-1', self::OWNER), 'user' => [...$this->connection('bc-1', self::OWNER)['user'], 'language_code' => 'uz']]]);

        $greeting = $this->only('sendMessage');
        $this->assertSame(self::OWNER, $greeting['chat_id']);
        $this->assertStringContainsString('Zanjeer Security ulandi', $greeting['text']);
        $this->assertNotNull(TelegramSecurityBotConnection::query()->sole()->welcomed_at);

        /* The rights changed: no second greeting. */
        $this->sent = [];
        $this->webhook(['update_id' => 2, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $this->assertSame([], $this->sent);

        $this->webhook(['update_id' => 3, 'message' => ['message_id' => 1, 'from' => ['id' => self::OWNER, 'first_name' => 'Owner'], 'chat' => ['id' => self::OWNER, 'type' => 'private'], 'text' => '/start']]);
        $this->assertStringContainsString('Профиль подключён', $this->only('sendMessage')['text']);

        $this->agreed(5555);
        $this->sent = [];
        $this->webhook(['update_id' => 4, 'message' => ['message_id' => 1, 'from' => ['id' => 5555, 'first_name' => 'Stranger'], 'chat' => ['id' => 5555, 'type' => 'private'], 'text' => '/start']]);
        $start = $this->only('sendMessage');
        $this->assertSame(5555, $start['chat_id']);
        $this->assertStringContainsString('<code>@zanjeer_security_bot</code>', $start['text']);
        $this->assertStringContainsString('<a href="tg://settings/edit">', $start['text']);
        $this->assertSame('tg://settings/edit', $start['reply_markup']['inline_keyboard'][0][0]['url']);

        /* A Telegram that will not take the tg:// button: the words alone. */
        $this->answers['sendMessage'] = fn (array $params) => isset($params['reply_markup'])
            ? ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_URL_INVALID']
            : ['ok' => true, 'result' => ['message_id' => 2]];
        $this->sent = [];
        $this->webhook(['update_id' => 5, 'message' => ['message_id' => 2, 'from' => ['id' => 5555, 'first_name' => 'Stranger'], 'chat' => ['id' => 5555, 'type' => 'private'], 'text' => '/start']]);
        $this->assertCount(2, $this->sent);
        $this->assertArrayNotHasKey('reply_markup', $this->sent[1]['params']);
        $this->assertStringContainsString('Автоматизация чатов', $this->sent[1]['params']['text']);
        $this->assertStringNotContainsString('tg://settings', $this->sent[1]['params']['text']);
    }

    public function test_the_report_shows_the_bot_to_the_token_only_and_never_the_words(): void
    {
        config(['services.telegram.report_token' => str_repeat('r', 40)]);
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Maxfiy matn', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])]);

        $this->getJson('/api/telegram/report/security-bot')->assertNotFound();

        $report = $this->getJson('/api/telegram/report/security-bot', ['Authorization' => 'Bearer ' . str_repeat('r', 40)])
            ->assertOk()
            ->assertJson([
                'bot' => ['connected' => true, 'enabled' => true, 'username' => 'zanjeer_security_bot'],
                'options' => ['deleted' => true, 'own' => false],
                'updates' => ['total' => 3, 'notices' => ['sent' => 1]],
                'profiles' => [['name' => 'Owner Ali', 'enabled' => true, 'messages' => 1, 'access' => 'admin', 'prefs' => ['deleted' => true, 'own' => false]]],
                'media' => ['files' => 0],
                'deletions' => [['messages' => 1, 'known' => 1, 'notice' => 'sent']],
            ]);

        $this->assertStringNotContainsString('Maxfiy', $report->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $report->getContent());
    }

    public function test_the_address_check_reaches_the_webhook_from_outside_and_tells_whether_it_came(): void
    {
        config(['services.telegram.report_token' => str_repeat('r', 40)]);
        $this->connected();
        $auth = ['Authorization' => 'Bearer ' . str_repeat('r', 40)];

        /* The ping that comes back: kept as a ping only, not as an update, even with the bot off. */
        $this->app->make(SecurityBotSettings::class)->setEnabled(false);
        $this->webhook(['postix_ping' => 'abc'])->assertOk()->assertJson(['ping' => true]);
        $this->assertSame('abc', $this->app->make(SecurityBotSettings::class)->lastPing()['id']);
        $this->assertSame(0, TelegramSecurityBotUpdate::query()->count());
        $this->postJson('/api/telegram/security-bot/webhook', ['postix_ping' => 'evil'])->assertForbidden();
        $this->app->make(SecurityBotSettings::class)->setEnabled(true);

        /* It reaches the webhook: came_back. */
        $this->answers['webhook'] = function (array $params) {
            $this->app->make(SecurityBotSettings::class)->notePing($params['postix_ping']);

            return ['ok' => true];
        };

        $this->getJson('/api/telegram/report/security-bot?ping=1', $auth)
            ->assertOk()
            ->assertJson(['ping' => ['url' => 'https://postixai.uz/api/telegram/security-bot/webhook', 'status' => 200, 'came_back' => true]]);

        $call = collect($this->sent)->firstWhere('method', 'webhook');
        $this->assertSame(0, $call['params']['update_id']);

        /* With the secret, as Telegram sends it. */
        Http::assertSent(fn (Request $request): bool => $request->url() === SecurityBotService::WEBHOOK
            && $request->header('X-Telegram-Bot-Api-Secret-Token') === [SecurityBotService::SECRET]);

        /* Something answers ok but the webhook never sees it: not came_back. */
        $this->answers['webhook'] = fn () => ['ok' => true];

        $this->getJson('/api/telegram/report/security-bot?ping=1', $auth)
            ->assertOk()
            ->assertJson(['ping' => ['status' => 200, 'came_back' => false]]);

        $this->getJson('/api/telegram/report/security-bot', $auth)->assertOk()->assertJson(['ping' => null]);
    }

    public function test_the_panel_saves_the_notice_switches(): void
    {
        $this->connected();
        $this->signIn();

        $this->patchJson(route('api.telegram.security-bot.options'), ['deleted' => true, 'own' => true])->assertOk();
        $this->assertSame(['deleted' => true, 'own' => true], $this->app->make(SecurityBotSettings::class)->options());
        $this->getJson(route('api.telegram.security-bot'))->assertOk()->assertJson(['options' => ['deleted' => true, 'own' => true]]);
    }

    public function test_operators_get_in_by_themselves_and_the_admin_lets_the_rest_in(): void
    {
        $this->connected();
        $this->agreed(7004, 7005);
        DB::table('operation_users')->insert(['name' => 'Vali', 'telegram_username' => '@Driver_Vali', 'created_at' => now(), 'updated_at' => now()]);

        /* An operator of the base (by @username): in at once, greeted. */
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-op', 7005, 'driver_vali')]);
        $this->assertSame(SecurityBotAccess::OPERATOR, TelegramSecurityBotConnection::query()->where('connection_id', 'bc-op')->value('access'));
        $this->assertStringContainsString('Zanjeer Security подключён', $this->only('sendMessage')['text']);

        /* Anyone else: told to wait, the admin asked in the bot with two buttons. */
        $this->sent = [];
        $this->webhook(['update_id' => 2, 'business_connection' => $this->connection('bc-2', 7004, 'stranger')]);
        $stranger = TelegramSecurityBotConnection::query()->where('connection_id', 'bc-2')->sole();
        $this->assertSame(SecurityBotAccess::PENDING, $stranger->access);

        $sends = collect($this->sent)->where('method', 'sendMessage')->values();
        $this->assertCount(2, $sends);
        $this->assertSame(7004, $sends[0]['params']['chat_id']);
        $this->assertStringContainsString('Заявка отправлена', $sends[0]['params']['text']);
        $this->assertSame(self::OWNER, $sends[1]['params']['chat_id']);
        $this->assertStringContainsString('@stranger', $sends[1]['params']['text']);
        $this->assertSame('sb:acc:' . $stranger->id . ':1', $sends[1]['params']['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        /* Their chats are not kept meanwhile. */
        $this->webhook(['update_id' => 3, 'business_message' => [...$this->businessMessage('Salom', from: self::CLIENT), 'business_connection_id' => 'bc-2']])
            ->assertJson(['skipped' => true]);
        $this->assertSame(0, TelegramSecurityBotUpdate::query()->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)->count());

        /* Not the admin pressing it: nothing. */
        $this->webhook(['update_id' => 4, 'callback_query' => $this->press(7005, 'sb:acc:' . $stranger->id . ':1')]);
        $this->assertSame(SecurityBotAccess::PENDING, $stranger->fresh()->access);

        /* The admin presses «Разрешить»: the owner hears it and is greeted. */
        $this->sent = [];
        $this->webhook(['update_id' => 5, 'callback_query' => $this->press(self::OWNER, 'sb:acc:' . $stranger->id . ':1')]);
        $this->assertSame(SecurityBotAccess::ALLOWED, $stranger->fresh()->access);
        $welcome = $this->only('sendMessage');
        $this->assertSame(7004, $welcome['chat_id']);
        $this->assertStringContainsString('Доступ открыт', $welcome['text']);
        $this->assertStringContainsString('Разрешено', $this->only('editMessageText')['text']);

        /* Closed from the panel. */
        $this->signIn();
        $this->sent = [];
        $this->postJson(route('api.telegram.security-bot.profiles.access', $stranger->id), ['allow' => false])->assertOk();
        $this->assertSame(SecurityBotAccess::DENIED, $stranger->fresh()->access);
        $this->assertStringContainsString('закрыт', $this->only('sendMessage')['text']);
        $this->getJson(route('api.telegram.security-bot.profiles'))->assertOk()->assertJsonFragment(['connection_id' => 'bc-2', 'access' => 'denied']);
    }

    public function test_an_edited_message_comes_as_before_and_after(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Narxi 200$', from: self::CLIENT)]);
        $this->sent = [];

        $this->webhook(['update_id' => 3, 'edited_business_message' => [...$this->businessMessage('Narxi 250$', from: self::CLIENT), 'edit_date' => 1765700200]]);
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Изменено сообщение', $text);
        $this->assertStringContainsString("<i>Было:</i>\n<blockquote>Narxi 200$</blockquote>\n<i>Стало:</i>\n<blockquote>Narxi 250$</blockquote>", $text);

        /* The same words again (a reaction): nothing. The owner's own: never, only the owner edits it - "own" on or not. */
        $this->sent = [];
        $this->webhook(['update_id' => 4, 'edited_business_message' => $this->businessMessage('Narxi 250$', from: self::CLIENT)]);
        $this->webhook(['update_id' => 5, 'edited_business_message' => $this->businessMessage('Mening', from: self::OWNER, id: 9)]);
        app(SecurityBotPrefs::class)->put(TelegramSecurityBotConnection::query()->sole(), 'own', true);
        $this->webhook(['update_id' => 51, 'edited_business_message' => $this->businessMessage('Mening 2', from: self::OWNER, id: 9)]);
        $this->assertSame([], $this->sent);

        /* One from before the bot: what it was is unknown. */
        $this->webhook(['update_id' => 6, 'edited_business_message' => $this->businessMessage('Eski xabar', from: self::CLIENT, id: 10)]);
        $this->assertStringContainsString('неизвестно', $this->only('sendMessage')['text']);
    }

    public function test_a_program_sent_to_the_owner_is_warned_of_and_can_be_deleted_from_the_chat(): void
    {
        $this->profile(['can_reply' => true, 'can_read_messages' => true, 'can_delete_all_messages' => true]);
        $apk = [...$this->businessMessage('', from: self::CLIENT, id: 5), 'text' => null, 'caption' => 'Click tolov', 'document' => [
            'file_id' => 'apk-1', 'file_unique_id' => 'uq-apk-1', 'file_name' => 'Click_tolov.apk', 'mime_type' => 'application/vnd.android.package-archive', 'file_size' => 5000,
        ]];

        $this->webhook(['update_id' => 2, 'business_message' => $apk]);

        $warning = $this->only('sendMessage');
        $row = TelegramSecurityBotUpdate::query()->where('update_id', 2)->sole();
        $this->assertStringContainsString('Опасный файл', $warning['text']);
        $this->assertStringContainsString('<code>Click_tolov.apk</code>', $warning['text']);
        $this->assertSame('apk', $row->warned);
        $this->assertSame('sb:rm:' . $row->id, $warning['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        /* «Удалить из переписки»: gone from the chat on the owner's behalf. */
        $this->sent = [];
        $this->webhook(['update_id' => 3, 'callback_query' => $this->press(self::OWNER, 'sb:rm:' . $row->id)]);
        $this->assertSame(['business_connection_id' => 'bc-1', 'message_ids' => [5]], $this->only('deleteBusinessMessages'));
        $this->assertStringContainsString('Удалено из переписки', $this->only('editMessageText')['text']);

        /* Someone else's press: answered, nothing done. */
        $this->sent = [];
        $this->webhook(['update_id' => 4, 'callback_query' => $this->press(5555, 'sb:rm:' . $row->id)]);
        $this->assertSame(['answerCallbackQuery'], array_column($this->sent, 'method'));

        /* Asked to delete them at once: gone before the owner reads the warning. */
        TelegramSecurityBotConnection::query()->sole()->forceFill(['settings' => ['apk_delete' => true]])->save();
        $this->sent = [];
        $this->webhook(['update_id' => 5, 'business_message' => [...$apk, 'message_id' => 6, 'document' => [...$apk['document'], 'file_unique_id' => 'uq-apk-2']]]);
        $this->assertSame([6], $this->only('deleteBusinessMessages')['message_ids']);
        $this->assertStringContainsString('Я удалил его', $this->only('sendMessage')['text']);

        /* No right to delete: said so, no button. */
        TelegramSecurityBotConnection::query()->sole()->forceFill(['rights' => ['can_reply' => true], 'settings' => []])->save();
        $this->sent = [];
        $this->webhook(['update_id' => 6, 'business_message' => [...$apk, 'message_id' => 7, 'document' => [...$apk['document'], 'file_unique_id' => 'uq-apk-3']]]);
        $this->assertStringContainsString('Удаление сообщений', $this->only('sendMessage')['text']);

        /* Programs are not kept on our disk. */
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame(['program'], TelegramSecurityBotUpdate::query()->whereNotNull('file_uid')->pluck('media_error')->unique()->values()->all());
    }

    public function test_a_code_asked_for_a_suspicious_link_and_a_new_name_are_warned_of(): void
    {
        $this->profile();

        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Assalomu alaykum, SMS kodni yuboring iltimos', from: self::CLIENT)]);
        $this->assertStringContainsString('Просят код', $this->only('sendMessage')['text']);

        /* Again within the hour: not twice. */
        $this->sent = [];
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('Скиньте код из смс', from: self::CLIENT, id: 2)]);
        $this->assertSame([], $this->sent);

        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Tolov shu yerda: https://payme-uz.click/pay?id=1', from: self::CLIENT, id: 3)]);
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Подозрительная ссылка', $text);
        $this->assertStringContainsString('<code>payme-uz.click</code>', $text);
        $this->assertStringContainsString('Payme', $text);

        /* The real sites: nothing. */
        TelegramSecurityBotUpdate::query()->update(['warned' => null]);
        $this->sent = [];
        $this->webhook(['update_id' => 5, 'business_message' => $this->businessMessage('https://payme.uz/checkout va https://olx.uz/d/obyavlenie', from: self::CLIENT, id: 4)]);
        $this->assertSame([], $this->sent);

        /* Words saying one site, the link going to another. */
        $this->webhook(['update_id' => 6, 'business_message' => [
            ...$this->businessMessage('Kirish: click.uz', from: self::CLIENT, id: 5),
            'entities' => [['type' => 'text_link', 'offset' => 8, 'length' => 8, 'url' => 'https://login-secure.example.com/']],
        ]]);
        $this->assertStringContainsString('ведёт на другой сайт', $this->only('sendMessage')['text']);

        /* A new name. */
        $this->sent = [];
        $this->webhook(['update_id' => 7, 'business_message' => [
            ...$this->businessMessage('Salom', from: self::CLIENT, id: 6),
            'from' => ['id' => self::CLIENT, 'is_bot' => false, 'first_name' => 'Kapitalbank', 'last_name' => 'Support'],
        ]]);
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('сменил имя', $text);
        $this->assertStringContainsString('Client Bek → <a href="tg://user?id=' . self::CLIENT . '">Kapitalbank Support</a>', $text);

        /* Warnings off in /settings: quiet. */
        TelegramSecurityBotConnection::query()->sole()->forceFill(['settings' => ['warnings' => false]])->save();
        TelegramSecurityBotUpdate::query()->update(['warned' => null]);
        $this->sent = [];
        $this->webhook(['update_id' => 8, 'business_message' => $this->businessMessage('Kodni ayting', from: self::CLIENT, id: 7)]);
        $this->assertSame([], $this->sent);
    }

    public function test_many_deletions_in_a_row_become_one_file(): void
    {
        $this->profile();

        foreach (range(1, 8) as $id) {
            $this->webhook(['update_id' => 10 + $id, 'business_message' => $this->businessMessage('Xabar ' . $id, from: self::CLIENT, id: $id)]);
        }

        $this->sent = [];
        $this->webhook(['update_id' => 30, 'deleted_business_messages' => $this->deletion([1, 2])]);
        $this->assertStringContainsString('Удалено 2 сообщения', $this->sent[0]['params']['text']);

        /* More within the minute: the mode, told once, with «Показать сейчас». */
        $this->sent = [];
        $this->webhook(['update_id' => 31, 'deleted_business_messages' => $this->deletion([3, 4, 5])]);
        $start = $this->only('sendMessage');
        $burst = TelegramSecurityBotBurst::query()->sole();
        $this->assertStringContainsString('Массовое удаление', $start['text']);
        $this->assertSame('sb:burst:' . $burst->id, $start['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_BURST, TelegramSecurityBotUpdate::query()->where('update_id', 31)->value('notice'));

        $this->sent = [];
        $this->webhook(['update_id' => 32, 'deleted_business_messages' => $this->deletion([6])]);
        $this->assertSame([], $this->sent);

        /* «Показать сейчас»: what is gathered so far. */
        $this->webhook(['update_id' => 33, 'callback_query' => $this->press(self::OWNER, 'sb:burst:' . $burst->id)]);
        $now = $this->only('sendDocument');
        $this->assertStringContainsString('Пока удалено сообщений: 6', $now['caption']);
        $this->assertStringContainsString('Xabar 6', $now['_file']);
        $this->assertStringNotContainsString('Xabar 7', $now['_file']);

        /* Quiet for 5 minutes: the file, once; the command menu set once too. */
        $this->travel(6)->minutes();
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $done = $this->only('sendDocument');
        $this->assertStringContainsString('Массовое удаление закончилось', $done['caption']);
        $this->assertStringContainsString('Xabar 1', $done['_file']);
        $this->assertNotNull($burst->fresh()->sent_at);
        $this->assertCount(2, collect($this->sent)->where('method', 'setMyCommands'));

        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame([], $this->sent);

        /* A deletion after it: its own notice again. */
        $this->webhook(['update_id' => 34, 'deleted_business_messages' => $this->deletion([7])]);
        $this->assertStringContainsString('Удалено сообщение', $this->only('sendMessage')['text']);
    }

    public function test_the_owner_s_commands_settings_pause_silence_bin_export_and_delete(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Birinchi', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('Ikkinchi xabar', from: self::CLIENT, id: 2)]);
        $this->sent = [];

        /* /settings: the switches; a press turns one off and shows them again. */
        $this->command('/settings', 10);
        $settings = $this->only('sendMessage');
        $this->assertStringContainsString('Настройки', $settings['text']);
        $this->assertSame('✅ Изменённые сообщения', collect($settings['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('callback_data', 'sb:set:edits')['text']);

        $this->sent = [];
        $this->webhook(['update_id' => 11, 'callback_query' => $this->press(self::OWNER, 'sb:set:edits')]);
        $this->assertFalse(TelegramSecurityBotConnection::query()->sole()->settings['edits']);
        $this->assertSame('▫️ Изменённые сообщения', collect($this->only('editMessageText')['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('callback_data', 'sb:set:edits')['text']);
        $this->webhook(['update_id' => 12, 'edited_business_message' => $this->businessMessage('Birinchi!', from: self::CLIENT)]);
        $this->assertSame([], collect($this->sent)->where('method', 'sendMessage')->all());

        /* /stop: nothing told, still kept; «Продолжить» brings it back. */
        $this->command('/stop', 13);
        $this->sent = [];
        $this->webhook(['update_id' => 14, 'deleted_business_messages' => $this->deletion([1])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_PAUSED, TelegramSecurityBotUpdate::query()->where('update_id', 14)->value('notice'));
        $this->webhook(['update_id' => 15, 'callback_query' => $this->press(self::OWNER, 'sb:resume')]);
        $this->assertFalse(TelegramSecurityBotConnection::query()->sole()->settings['paused']);

        /* «Не присылать по этому чату». */
        $this->webhook(['update_id' => 16, 'callback_query' => $this->press(self::OWNER, 'sb:mute:' . self::CLIENT)]);
        $this->sent = [];
        $this->webhook(['update_id' => 17, 'deleted_business_messages' => $this->deletion([2])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_MUTED, TelegramSecurityBotUpdate::query()->where('update_id', 17)->value('notice'));

        /* /deleted: the week's bin; a word searches it; all of it as a file. */
        $this->command('/deleted', 18);
        $bin = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Корзина за неделю', $bin);
        $this->assertStringContainsString('Ikkinchi xabar', $bin);
        $this->assertStringContainsString('Birinchi!', $bin);

        $this->sent = [];
        $this->command('/deleted ikkinchi', 19);
        $found = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Ikkinchi xabar', $found);
        $this->assertStringNotContainsString('Birinchi', $found);

        $this->sent = [];
        $this->webhook(['update_id' => 20, 'callback_query' => $this->press(self::OWNER, 'sb:bin')]);
        $this->assertStringContainsString('Ikkinchi xabar', $this->only('sendDocument')['_file']);

        /* /export: whom, then the chat as a file with its edits. */
        $this->sent = [];
        $this->command('/export', 21);
        $this->assertSame('sb:exp:' . self::CLIENT, $this->only('sendMessage')['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->sent = [];
        $this->webhook(['update_id' => 22, 'callback_query' => $this->press(self::OWNER, 'sb:exp:' . self::CLIENT)]);
        $export = $this->only('sendDocument');
        $this->assertStringContainsString('Переписка с', $export['caption']);
        $this->assertStringContainsString('Birinchi!', $export['_file']);
        $this->assertStringEndsWith('.html', $export['_name']);

        /* The language by hand. */
        $this->webhook(['update_id' => 23, 'callback_query' => $this->press(self::OWNER, 'sb:lang')]);
        $this->assertSame('uz', TelegramSecurityBotConnection::query()->sole()->locale());

        /* No /delete (12-14): it is only the help, and an old "yes, delete all" button does nothing; what is kept stays. */
        $kept = TelegramSecurityBotUpdate::query()->where('connection_id', 'bc-1')->count();
        $this->sent = [];
        $this->command('/delete', 24);
        $this->assertDoesNotMatchRegularExpression('#/delete(?!d)#', $this->only('sendMessage')['text']);
        $this->webhook(['update_id' => 25, 'callback_query' => $this->press(self::OWNER, 'sb:wipe:yes')]);
        $this->assertSame($kept, TelegramSecurityBotUpdate::query()->where('connection_id', 'bc-1')->count());

        /* A stranger's commands: the first steps, nothing else. */
        $this->sent = [];
        $this->command('/deleted', 26, from: 5555);
        $this->assertStringContainsString('Выберите язык', $this->only('sendMessage')['text']);
    }

    public function test_the_chat_s_files_are_kept_for_30_days_and_sent_from_the_disk_when_telegram_will_not(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 5), 'text' => null, 'photo' => [
            ['file_id' => 'small', 'file_unique_id' => 'uq-small', 'file_size' => 100],
            ['file_id' => 'big', 'file_unique_id' => 'uq-big', 'file_size' => 2000],
        ]]]);
        $this->webhook(['update_id' => 3, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 6), 'text' => null, 'video' => ['file_id' => 'huge', 'file_unique_id' => 'uq-huge', 'file_size' => 25 * 1024 * 1024]]]);
        $this->answers['getFile'] = fn (array $params) => ['ok' => true, 'result' => ['file_id' => $params['file_id'], 'file_path' => 'photos/file_1.jpg']];
        $this->answers['file_1.jpg'] = fn () => 'JPEG-BYTES';

        $this->artisan('telegram:security-bot-notices')->assertSuccessful();

        $photo = TelegramSecurityBotUpdate::query()->where('update_id', 2)->sole();
        $this->assertSame('uq-big', $photo->file_uid);
        $this->assertSame('big', collect($this->sent)->firstWhere('method', 'getFile')['params']['file_id']);
        $this->assertSame('JPEG-BYTES', file_get_contents((string) SecurityBotMedia::path($photo)));
        $this->assertSame('too big', TelegramSecurityBotUpdate::query()->where('update_id', 3)->value('media_error'));

        /* Deleted, and Telegram will not send it by its id: from our disk. */
        $this->answers['sendPhoto'] = fn (array $params) => isset($params['_file'])
            ? ['ok' => true, 'result' => ['message_id' => 9]]
            : ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: wrong file identifier/HTTP URL specified'];
        $this->sent = [];
        $this->webhook(['update_id' => 4, 'deleted_business_messages' => $this->deletion([5])]);
        $calls = collect($this->sent)->where('method', 'sendPhoto')->values();
        $this->assertCount(2, $calls);
        $this->assertSame('JPEG-BYTES', $calls[1]['params']['_file']);
        $this->assertStringContainsString('Удалено сообщение', $calls[1]['params']['caption']);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_SENT, TelegramSecurityBotUpdate::query()->where('update_id', 4)->value('notice'));

        /* 30 days on, the bot taken off the profile meanwhile: the file goes, the messages stay. */
        $file = SecurityBotMedia::path($photo);
        $this->webhook(['update_id' => 5, 'business_connection' => [...$this->connection('bc-1', self::OWNER), 'is_enabled' => false]]);
        $kept = TelegramSecurityBotUpdate::query()->where('connection_id', 'bc-1')->count();
        $this->travel(31)->days();
        $this->app->make(SecurityBotMedia::class)->cleanup();
        $this->assertNull($photo->fresh()->media_path);
        $this->assertSame('expired', $photo->fresh()->media_error);
        $this->assertFileDoesNotExist((string) $file);
        $this->assertSame($kept, TelegramSecurityBotUpdate::query()->where('connection_id', 'bc-1')->count());
        $this->assertNotNull($photo->fresh());
    }

    public function test_who_deleted_is_marked_in_the_base_and_the_owner_s_own_are_not_shown(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Mijoz 1', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('Egasi 2', from: self::OWNER, id: 2)]);
        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Mijoz 3', from: self::CLIENT, id: 3)]);
        $this->webhook(['update_id' => 5, 'business_message' => $this->businessMessage('Egasi 4', from: self::OWNER, id: 4)]);
        $this->sent = [];

        /* The owner's own: only marked. */
        $this->webhook(['update_id' => 6, 'deleted_business_messages' => $this->deletion([2])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::DELETED_BY_OWNER, TelegramSecurityBotUpdate::query()->where('update_id', 3)->value('deleted_by'));
        $this->assertSame(TelegramSecurityBotUpdate::DELETED_BY_OWNER, TelegramSecurityBotUpdate::query()->where('update_id', 6)->value('deleted_by'));

        /* Both at once: only the other side's shown. */
        $this->webhook(['update_id' => 7, 'deleted_business_messages' => $this->deletion([3, 4])]);
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Mijoz 3', $text);
        $this->assertStringNotContainsString('Egasi 4', $text);
        $this->assertSame(TelegramSecurityBotUpdate::DELETED_BY_MIXED, TelegramSecurityBotUpdate::query()->where('update_id', 7)->value('deleted_by'));
        $this->assertSame(TelegramSecurityBotUpdate::DELETED_BY_OTHER, TelegramSecurityBotUpdate::query()->where('update_id', 4)->value('deleted_by'));
        $this->assertSame(TelegramSecurityBotUpdate::DELETED_BY_OWNER, TelegramSecurityBotUpdate::query()->where('update_id', 5)->value('deleted_by'));

        /* The panel shows it too. */
        $this->signIn();
        $rows = collect($this->getJson(route('api.telegram.security-bot.inbox'))->assertOk()->json('rows'))->keyBy('update_id');
        $this->assertSame('owner', $rows[3]['deleted_by']);
        $this->assertSame('other', $rows[4]['deleted_by']);
    }

    public function test_a_view_once_photo_the_owner_answers_is_kept_for_them(): void
    {
        $this->profile();
        $reply = [...$this->businessMessage('ok', from: self::OWNER, id: 7), 'reply_to_message' => [
            'message_id' => 6,
            'from' => ['id' => self::CLIENT, 'is_bot' => false, 'first_name' => 'Client'],
            'chat' => ['id' => self::CLIENT, 'type' => 'private'],
            'date' => 1765700000,
            'photo' => [['file_id' => 'once-small', 'file_unique_id' => 'uq-once-s'], ['file_id' => 'once-big', 'file_unique_id' => 'uq-once']],
        ]];

        $this->webhook(['update_id' => 2, 'business_message' => $reply]);
        $sent = $this->only('sendPhoto');
        $this->assertSame(self::OWNER, $sent['chat_id']);
        $this->assertSame('once-big', $sent['photo']);
        $this->assertStringContainsString('Сохранено', $sent['caption']);

        /* A photo the bot has already: nothing. */
        $this->webhook(['update_id' => 3, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 8), 'text' => null, 'photo' => [['file_id' => 'p', 'file_unique_id' => 'uq-p']]]]);
        $this->sent = [];
        $this->webhook(['update_id' => 4, 'business_message' => [...$reply, 'message_id' => 9, 'reply_to_message' => [...$reply['reply_to_message'], 'message_id' => 8, 'photo' => [['file_id' => 'p', 'file_unique_id' => 'uq-p']]]]]);
        $this->assertSame([], $this->sent);
    }

    public function test_a_person_left_without_an_answer_for_an_hour_is_reminded_of_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 10:00', 'Asia/Tashkent'));
        $this->profile();
        TelegramSecurityBotConnection::query()->sole()->forceFill(['settings' => ['no_reply' => true]])->save();
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Mashina bormi?', from: self::CLIENT)]);

        $this->travel(30)->minutes();
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame([], collect($this->sent)->where('method', 'sendMessage')->all());

        $this->travel(31)->minutes();
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $text = $this->only('sendMessage')['text'];
        $this->assertStringContainsString('Нет ответа больше часа', $text);
        $this->assertStringContainsString('Mashina bormi?', $text);

        $this->travel(10)->minutes();
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame([], collect($this->sent)->where('method', 'sendMessage')->all());

        /* Answered, asked again: reminded again. */
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('Bor', from: self::OWNER, id: 2)]);
        $this->webhook(['update_id' => 4, 'business_message' => $this->businessMessage('Qachon?', from: self::CLIENT, id: 3)]);
        $this->travel(61)->minutes();
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertStringContainsString('Qachon?', $this->only('sendMessage')['text']);

        /* At night: not. */
        $this->travelTo(Carbon::parse('2026-12-15 23:30', 'Asia/Tashkent'));
        $this->webhook(['update_id' => 5, 'business_message' => $this->businessMessage('Javob bering', from: self::CLIENT, id: 4)]);
        $this->travel(61)->minutes();
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();
        $this->assertSame([], collect($this->sent)->where('method', 'sendMessage')->all());
    }

    public function test_a_new_owner_picks_the_language_reads_what_the_bot_does_and_accepts_the_terms_first(): void
    {
        $this->connected();
        DB::table('operation_users')->insert(['name' => 'Yangi', 'telegram_id' => 7006, 'created_at' => now(), 'updated_at' => now()]);

        /* Added to a profile before a word with the bot: the language first, nothing kept. */
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-new', 7006, 'yangi')]);
        $pick = $this->only('sendMessage');
        $this->assertSame(7006, $pick['chat_id']);
        $this->assertStringContainsString('Tilni tanlang', $pick['text']);
        $this->assertSame(['sb:lng:uz', 'sb:lng:ru'], array_column($pick['reply_markup']['inline_keyboard'][0], 'callback_data'));

        $this->webhook(['update_id' => 2, 'business_message' => [...$this->businessMessage('Salom', from: self::CLIENT), 'business_connection_id' => 'bc-new']])
            ->assertJson(['skipped' => true]);

        /* The rights changed within the hour: not asked again. */
        $this->sent = [];
        $this->webhook(['update_id' => 3, 'business_connection' => $this->connection('bc-new', 7006, 'yangi')]);
        $this->assertSame([], $this->sent);

        /* O‘zbekcha: the question turns into what the bot does, the terms follow. */
        $this->webhook(['update_id' => 4, 'callback_query' => $this->press(7006, 'sb:lng:uz')]);
        $this->assertStringContainsString('Nima qilaman', $this->only('editMessageText')['text']);
        $terms = $this->only('sendMessage');
        /* The short terms (12-21): kept by us, files 30 days, deletion on request, the subscription; one button. */
        $this->assertStringContainsString('Shartlar', $terms['text']);
        $this->assertStringContainsString('30 kun', $terms['text']);
        $this->assertStringContainsString('7 kun', $terms['text']);
        $this->assertCount(1, $terms['reply_markup']['inline_keyboard']);
        $this->assertSame('sb:agree', $terms['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame('🚀 Foydalanishni boshlash', $terms['reply_markup']['inline_keyboard'][0][0]['text']);

        /* «Foydalanishni boshlash»: kept with its time and version; the greeting; the profile's messages kept from now on. */
        $this->sent = [];
        $this->webhook(['update_id' => 5, 'callback_query' => $this->press(7006, 'sb:agree')]);
        $person = TelegramSecurityBotUser::query()->where('user_id', 7006)->sole();
        $this->assertNotNull($person->agreed_at);
        $this->assertSame(SecurityBotOnboarding::TERMS_VERSION, $person->agreed_version);
        $this->assertStringContainsString('Shartlarni qabul qildingiz', $this->only('editMessageText')['text']);
        $this->assertStringContainsString('Zanjeer Security ulandi', $this->only('sendMessage')['text']);

        $this->webhook(['update_id' => 6, 'business_message' => [...$this->businessMessage('Salom', from: self::CLIENT, id: 2), 'business_connection_id' => 'bc-new']])
            ->assertExactJson(['ok' => true]);

        /* Someone without a profile who says no (the old «Не согласен» under old terms): nothing; any command brings the terms back. */
        $this->sent = [];
        $this->command('/start', 7, from: 5556);
        $this->assertStringContainsString('Выберите язык', $this->only('sendMessage')['text']);
        $this->webhook(['update_id' => 8, 'callback_query' => $this->press(5556, 'sb:lng:ru')]);
        $this->sent = [];
        $this->webhook(['update_id' => 9, 'callback_query' => $this->press(5556, 'sb:disagree')]);
        $this->assertStringContainsString('Вы не приняли условия', $this->only('editMessageText')['text']);
        $this->assertFalse(SecurityBotOnboarding::agreed(5556));

        $this->sent = [];
        $this->command('/settings', 10, from: 5556);
        $sends = collect($this->sent)->where('method', 'sendMessage')->values();
        $this->assertCount(2, $sends);
        $this->assertStringContainsString('Что я делаю', $sends[0]['params']['text']);
        $this->assertStringContainsString('Приступить к использованию', $sends[1]['params']['text']);

        /* Accepted: how to add the bot. */
        $this->sent = [];
        $this->webhook(['update_id' => 11, 'callback_query' => $this->press(5556, 'sb:agree')]);
        $this->assertStringContainsString('Как подключить', $this->only('sendMessage')['text']);

        /* /language: picked again, nothing asked again. */
        $this->command('/language', 12, from: 5556);
        $this->sent = [];
        $this->webhook(['update_id' => 13, 'callback_query' => $this->press(5556, 'sb:lng:uz')]);
        $this->assertSame('uz', TelegramSecurityBotUser::query()->where('user_id', 5556)->value('language'));
        $this->assertStringContainsString('Til: O‘zbekcha', $this->only('editMessageText')['text']);
        $this->assertSame([], collect($this->sent)->where('method', 'sendMessage')->all());
    }

    public function test_the_panel_shows_every_chat_as_a_messenger_with_the_deleted_and_the_edited(): void
    {
        $this->connected();
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $this->webhook(['update_id' => 2, 'business_message' => $this->businessMessage('Narxi qancha?', from: self::CLIENT)]);
        $this->webhook(['update_id' => 3, 'business_message' => $this->businessMessage('200$', from: self::OWNER, id: 2)]);
        $this->webhook(['update_id' => 4, 'edited_business_message' => [...$this->businessMessage('250$', from: self::OWNER, id: 2), 'edit_date' => 1765700200]]);
        $this->webhook(['update_id' => 5, 'business_message' => [...$this->businessMessage('', from: self::CLIENT, id: 3), 'text' => null, 'caption' => 'Shartnoma', 'document' => [
            'file_id' => 'f-doc', 'file_unique_id' => 'uq-doc', 'file_name' => 'shartnoma.docx', 'file_size' => 5,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]]]);
        $this->webhook(['update_id' => 6, 'deleted_business_messages' => $this->deletion([1])]);

        /* The Word file as the scheduler keeps it. */
        File::ensureDirectoryExists(SecurityBotMedia::root() . '/1');
        file_put_contents(SecurityBotMedia::root() . '/1/uq-doc.docx', 'WORD!');
        TelegramSecurityBotUpdate::query()->where('message_id', 3)->update(['media_path' => '1/uq-doc.docx', 'media_size' => 5]);

        $this->signIn();
        $profile = (int) TelegramSecurityBotConnection::query()->value('id');

        /* The list: the other side, whose profile, the last message, how many deleted and edited. */
        $chats = $this->getJson(route('api.telegram.security-bot.chats'))->assertOk()->json('chats');
        $this->assertCount(1, $chats);
        $this->assertSame($profile . ':' . self::CLIENT, $chats[0]['key']);
        $this->assertSame('Client Bek', $chats[0]['chat']['name']);
        $this->assertSame('Owner Ali', $chats[0]['profile']['name']);
        $this->assertTrue($chats[0]['profile']['enabled']);
        $this->assertSame(['messages' => 3, 'deleted' => 1, 'edited' => 1, 'warned' => 0], $chats[0]['counts']);
        $this->assertSame('Shartnoma', $chats[0]['last']['text']);

        $this->assertCount(1, $this->getJson(route('api.telegram.security-bot.chats', ['filter' => 'deleted']))->json('chats'));
        $this->assertCount(1, $this->getJson(route('api.telegram.security-bot.chats', ['search' => 'narxi']))->json('chats'));
        $this->assertCount(0, $this->getJson(route('api.telegram.security-bot.chats', ['search' => 'nimadir']))->json('chats'));
        $this->assertCount(0, $this->getJson(route('api.telegram.security-bot.chats', ['profile' => $profile + 1]))->json('chats'));

        /* The chat: the deleted one kept and marked, the edit with what it was, the file in place. */
        $thread = $this->getJson(route('api.telegram.security-bot.chats.show', [$profile, self::CLIENT]))->assertOk()->json();
        $this->assertSame([1, 2, 3], array_column($thread['messages'], 'message_id'));
        $this->assertFalse($thread['more']);
        [$asked, $price, $file] = $thread['messages'];

        $this->assertSame('Narxi qancha?', $asked['text']);
        $this->assertFalse($asked['outgoing']);
        $this->assertNotNull($asked['deleted_at']);
        $this->assertSame('other', $asked['deleted_by']);

        $this->assertTrue($price['outgoing']);
        $this->assertSame('250$', $price['text']);
        $this->assertSame(['200$'], array_column($price['history'], 'text'));
        $this->assertNotNull($price['edited_at']);
        $this->assertNull($price['deleted_at']);

        $this->assertSame('Shartnoma', $file['text']);
        $this->assertSame('shartnoma.docx', $file['media']['name']);
        $this->assertNotNull($file['media']['url']);

        $this->assertSame([1], array_column($this->getJson(route('api.telegram.security-bot.chats.show', [$profile, self::CLIENT, 'filter' => 'deleted']))->json('messages'), 'message_id'));
        $this->assertSame([2], array_column($this->getJson(route('api.telegram.security-bot.chats.show', [$profile, self::CLIENT, 'filter' => 'edited']))->json('messages'), 'message_id'));
        $this->assertSame([], $this->getJson(route('api.telegram.security-bot.chats.show', [$profile, self::CLIENT, 'before' => $asked['id']]))->json('messages'));

        /* The Word file: shown, and downloaded under its own name. */
        $shown = $this->get($file['media']['url'])->assertOk();
        $this->assertSame('WORD!', $shown->streamedContent());
        $this->assertStringContainsString('wordprocessingml', (string) $shown->headers->get('Content-Type'));
        $this->assertStringContainsString('shartnoma.docx', (string) $this->get($file['media']['url'] . '?download=1')->assertOk()->headers->get('Content-Disposition'));
        $this->get(route('api.telegram.security-bot.media', TelegramSecurityBotUpdate::query()->where('message_id', 1)->value('id')))->assertNotFound();

        /* The whole chat as a file. */
        $export = $this->get(route('api.telegram.security-bot.chats.export', [$profile, self::CLIENT]))->assertOk();
        $this->assertStringContainsString('attachment', (string) $export->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Narxi qancha?', $export->streamedContent());
    }

    public function test_the_panel_shows_who_of_ours_uses_the_bot_and_who_does_not(): void
    {
        $this->connected();
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);

        $person = fn (string $name, ?int $id, ?string $username = null, bool $active = true): array => [
            'name' => $name, 'telegram_id' => $id, 'telegram_username' => $username, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('operation_users')->insert([
            $person('Aziza', 7101),
            $person('Bobur', 7102),
            $person('Dilnoza', null, '@Dilnoza_X'),
            $person('Eldor', null),
            $person('Farrux', 7104, active: false),
        ]);
        $this->agreed(7101, 7102);

        /* Aziza: added the bot, it keeps her chats. Bobur: added it, then took it away. */
        $this->webhook(['update_id' => 2, 'business_connection' => $this->connection('bc-aziza', 7101, 'aziza')]);
        $this->webhook(['update_id' => 3, 'business_message' => [...$this->businessMessage('Narxi?', from: self::CLIENT), 'business_connection_id' => 'bc-aziza']]);
        $this->webhook(['update_id' => 4, 'business_connection' => $this->connection('bc-bobur', 7102, 'bobur')]);
        $this->webhook(['update_id' => 5, 'business_connection' => [...$this->connection('bc-bobur', 7102, 'bobur'), 'is_enabled' => false]]);
        $this->signIn();

        $json = $this->getJson(route('api.telegram.security-bot.users'))->assertOk()->json();
        $users = collect($json['users'])->keyBy('name');

        /* Late only pressed Start (and accepted); Dilnoza never came; Eldor has no Telegram in the base; Farrux left and never used it. */
        $this->assertSame(
            ['Aziza' => 'on', 'Bobur' => 'off', 'Dilnoza' => 'never', 'Eldor' => 'no_telegram', 'Late' => 'started', 'Owner Ali' => 'on'],
            $users->map(fn (array $u) => $u['state'])->sortKeys()->all(),
        );
        $this->assertSame(['all' => 5, 'using' => 1, 'not_using' => 3, 'off' => 1, 'others' => 1], $json['counts']);

        $this->assertTrue($users['Aziza']['in_base']);
        $this->assertSame(1, $users['Aziza']['messages']);
        $this->assertSame(1, $users['Aziza']['week']);
        $this->assertNotNull($users['Aziza']['profile_id']);
        $this->assertNotNull($users['Bobur']['disconnected_at']);
        $this->assertNull($users['Dilnoza']['profile_id']);

        /* The owner uses it and is not among the employees: listed apart. */
        $this->assertFalse($users['Owner Ali']['in_base']);
    }

    public function test_turning_the_bot_off_or_taking_its_token_needs_the_password(): void
    {
        $this->signIn();
        $this->connected();
        $settings = $this->app->make(SecurityBotSettings::class);

        /* No password: asked for it, the bot stays on. A wrong one: asked again. */
        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false])
            ->assertStatus(423)
            ->assertJson(['password_required' => true, 'wrong' => false, 'message' => __('driver_check.password.needed')]);
        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false, 'password' => 'nope'])
            ->assertStatus(423)
            ->assertJson(['password_required' => true, 'wrong' => true]);
        $this->assertTrue($settings->enabled());

        /* The right one: off. On again needs none. */
        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false, 'password' => self::PASSWORD])->assertOk();
        $this->assertFalse($settings->enabled());
        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => true])->assertOk();
        $this->assertTrue($settings->enabled());

        /* The token taken off, another bot in its place, the deleted-message notices off: the same. */
        $this->deleteJson(route('api.telegram.security-bot.disconnect'))->assertStatus(423);
        $this->putJson(route('api.telegram.security-bot.connect'), ['token' => self::TOKEN])->assertStatus(423);
        $this->patchJson(route('api.telegram.security-bot.options'), ['deleted' => false, 'own' => false])->assertStatus(423);
        $this->patchJson(route('api.telegram.security-bot.options'), ['deleted' => true, 'own' => true])->assertOk();
        $this->assertNotNull($settings->token());
        $this->assertTrue($settings->options()['deleted']);

        /* Five wrong ones: wait, the right one too. */
        foreach (range(1, 5) as $try) {
            $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false, 'password' => 'nope' . $try])->assertStatus(423);
        }

        $this->patchJson(route('api.telegram.security-bot.update'), ['enabled' => false, 'password' => self::PASSWORD])->assertStatus(429);
        $this->assertTrue($settings->enabled());
    }

    public function test_the_panel_moves_a_person_between_ban_allowed_denied_and_waits_for_the_payment(): void
    {
        $this->signIn();
        $this->connected();
        $this->agreed(7004);

        /* A stranger with two profiles, and one of ours. */
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-2', 7004, 'stranger')]);
        $this->webhook(['update_id' => 2, 'business_connection' => $this->connection('bc-3', 7004, 'stranger')]);
        $this->webhook(['update_id' => 3, 'business_connection' => $this->connection('bc-late', 7003, 'late')]);
        $stranger = TelegramSecurityBotConnection::query()->where('connection_id', 'bc-2')->sole();
        $ours = TelegramSecurityBotConnection::query()->where('connection_id', 'bc-late')->sole();
        $this->assertSame(SecurityBotAccess::PENDING, $stranger->access);
        $this->assertSame(SecurityBotAccess::OPERATOR, $ours->access);
        $status = fn (TelegramSecurityBotConnection $profile, string $to) => $this->postJson(route('api.telegram.security-bot.profiles.status', $profile->id), ['status' => $to]);
        $accesses = fn () => TelegramSecurityBotConnection::query()->where('user_id', 7004)->orderBy('id')->pluck('access')->all();

        /* Ban: every profile of the person; the bot is silent to them, nothing of theirs kept. */
        $this->sent = [];
        $status($stranger, 'banned')->assertOk();
        $this->assertSame(['banned', 'banned'], $accesses());
        $this->assertSame('banned', TelegramSecurityBotUser::query()->where('user_id', 7004)->value('status'));
        $this->command('/start', 10, from: 7004);
        $this->webhook(['update_id' => 11, 'business_message' => [...$this->businessMessage('Salom', from: self::CLIENT), 'business_connection_id' => 'bc-2']])->assertJson(['skipped' => true]);
        $this->assertSame([], $this->sent);

        /* Allowed: in for free, greeted. */
        $status($stranger, 'allowed')->assertOk();
        $this->assertSame(['allowed', 'allowed'], $accesses());
        $this->assertStringContainsString('Доступ открыт', $this->only('sendMessage')['text']);

        /* Waits for the payment while the payment is off: refused, nothing changes. */
        $status($stranger, 'pay')->assertStatus(422)->assertJson(['message' => __('driver_check.security_bot.messages.pay_off')]);
        $this->assertSame(['allowed', 'allowed'], $accesses());

        /* The payment on: the person gets the price and the buttons, the admin is not asked. */
        config(['services.payme' => ['merchant_id' => 'm-1', 'key' => 'payme-key', 'test' => false, 'test_key' => null]]);
        $this->app->make(\App\Application\Telegram\Payments\BotPaymentSettings::class)->save(['bots' => ['security' => ['enabled' => true, 'price' => 30000, 'days' => 30]]]);
        $this->sent = [];
        $status($stranger, 'pay')->assertOk();
        $this->assertSame(['pending', 'pending'], $accesses());
        $offer = $this->only('sendMessage');
        $this->assertSame(7004, $offer['chat_id']);
        $this->assertStringContainsString('Zanjeer Security ждёт оплату', $offer['text']);
        $this->assertNotEmpty($offer['reply_markup']['inline_keyboard']);

        /* One of ours put on the payment: it holds, the bot does not make them "ours" again. */
        $status($ours, 'pay')->assertOk();
        $this->webhook(['update_id' => 12, 'business_connection' => $this->connection('bc-late', 7003, 'late')]);
        $this->assertSame(SecurityBotAccess::PENDING, $ours->fresh()->access);

        /* Denied: told. */
        $this->sent = [];
        $status($stranger, 'denied')->assertOk();
        $this->assertSame(['denied', 'denied'], $accesses());
        $this->assertStringContainsString('закрыт', $this->only('sendMessage')['text']);

        /* The panel shows the status on both pages; an unknown one is refused. */
        $status($stranger, 'vip')->assertStatus(422);
        $this->getJson(route('api.telegram.security-bot.profiles'))->assertOk()
            ->assertJsonFragment(['connection_id' => 'bc-2', 'status' => 'denied', 'status_manual' => true])
            ->assertJsonFragment(['connection_id' => 'bc-late', 'status' => 'pay', 'status_manual' => true]);
        $this->getJson(route('api.telegram.security-bot.users'))->assertOk()
            ->assertJsonFragment(['telegram_id' => 7003, 'status' => 'pay']);
    }

    /** People who have accepted the bot's terms already. */
    private function agreed(int ...$userIds): void
    {
        foreach ($userIds as $id) {
            TelegramSecurityBotUser::query()->updateOrCreate(['user_id' => $id], ['agreed_at' => now(), 'agreed_version' => SecurityBotOnboarding::TERMS_VERSION]);
        }
    }

    /** The bot on, added to the owner's profile, the greeting out of the way. */
    private function profile(?array $rights = null): void
    {
        $this->connected();
        $this->webhook(['update_id' => 1, 'business_connection' => [...$this->connection('bc-1', self::OWNER), ...($rights !== null ? ['rights' => $rights] : [])]]);
        $this->sent = [];
    }

    /** The owner (or anyone) writes to the bot itself. */
    private function command(string $text, int $updateId, int $from = self::OWNER): void
    {
        $this->webhook(['update_id' => $updateId, 'message' => [
            'message_id' => $updateId,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Owner'],
            'chat' => ['id' => $from, 'type' => 'private'],
            'date' => 1765700100,
            'text' => $text,
        ]])->assertOk();
    }

    /** A button of the bot pressed. */
    private function press(int $from, string $data): array
    {
        return [
            'id' => 'q' . random_int(1, 1_000_000),
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Owner'],
            'message' => ['message_id' => 77, 'chat' => ['id' => $from, 'type' => 'private'], 'date' => 1765700100, 'text' => 'Ogohlantirish'],
            'chat_instance' => '1',
            'data' => $data,
        ];
    }

    /** A multipart upload as plain fields; the file's contents under _file. */
    private static function flat(array $data): array
    {
        if (! array_is_list($data) || ! isset($data[0]['name'])) {
            return $data;
        }

        $flat = [];

        foreach ($data as $part) {
            $contents = $part['contents'] ?? '';

            if (isset($part['filename'])) {
                if (is_resource($contents)) {
                    rewind($contents);
                    $contents = stream_get_contents($contents);
                }

                $flat['_file'] = (string) $contents;
                $flat['_name'] = $part['filename'];

                continue;
            }

            $flat[$part['name']] = is_string($contents) && str_starts_with($contents, '{') ? json_decode($contents, true) : $contents;
        }

        return $flat;
    }

    private function deletion(array $ids): array
    {
        return [
            'business_connection_id' => 'bc-1',
            'chat' => ['id' => self::CLIENT, 'type' => 'private', 'first_name' => 'Client', 'last_name' => 'Bek'],
            'message_ids' => $ids,
        ];
    }

    /** The params of the one call of $method made since $this->sent was emptied. */
    private function only(string $method): array
    {
        $calls = array_values(array_filter($this->sent, fn (array $call) => $call['method'] === $method));
        $this->assertCount(1, $calls, $method . ': ' . json_encode(array_column($this->sent, 'method')));

        return $calls[0]['params'];
    }

    private function connected(): void
    {
        $this->app->make(SecurityBotSettings::class)->saveToken(self::TOKEN, ['id' => 600, 'username' => 'zanjeer_security_bot', 'name' => 'Zanjeer', 'business' => true]);
    }

    private function webhook(array $update): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    private function connection(string $id, int $owner, string $username = 'owner_ali'): array
    {
        return [
            'id' => $id,
            'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Owner', 'last_name' => 'Ali', 'username' => $username],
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

        /* The password confirms the dangerous actions (ActionPassword). */
        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id, 'password' => self::PASSWORD]));
    }
}
