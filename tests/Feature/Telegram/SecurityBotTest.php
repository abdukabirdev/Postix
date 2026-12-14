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
        (include database_path('migrations/2026_12_14_120000_add_deletion_notices_to_telegram_security_bot.php'))->up();

        /* No breath between two messages to the owner here. */
        config(['services.telegram.security_bot_gap_ms' => 0]);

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
        $this->assertStringContainsString('<b>Client Bek</b>', $notice['text']);
        $this->assertStringContainsString('<blockquote>Narxi 200$ &lt;b&gt;ok&lt;/b&gt;</blockquote>', $notice['text']);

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
        $this->assertStringContainsString('<blockquote>250$</blockquote>', $text);
        $this->assertStringContainsString('было изменено', $text);

        /* The owner's own message: not by default. */
        $this->sent = [];
        $this->webhook(['update_id' => 6, 'deleted_business_messages' => $this->deletion([2])]);
        $this->assertSame([], $this->sent);
        $this->assertSame(TelegramSecurityBotUpdate::NOTICE_OWN, TelegramSecurityBotUpdate::query()->where('update_id', 6)->value('notice'));

        $this->app->make(SecurityBotSettings::class)->saveOptions(true, true);
        $this->webhook(['update_id' => 7, 'business_message' => $this->businessMessage('Yana', from: self::OWNER, id: 3)]);
        $this->webhook(['update_id' => 8, 'deleted_business_messages' => $this->deletion([3])]);
        $this->assertStringContainsString('ваше сообщение', $this->only('sendMessage')['text']);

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
        $this->assertStringContainsString('Удалено сообщений: 3', $this->sent[0]['params']['text']);
        $this->assertStringContainsString('Из них 1 пришли до подключения бота', $this->sent[0]['params']['text']);
        $this->assertStringContainsString('<blockquote>Birinchi</blockquote>', $this->sent[1]['params']['text']);
        $this->assertSame('voice-1', $this->sent[2]['params']['voice']);
        $this->assertStringContainsString('<b>2.</b>', $this->sent[2]['params']['caption']);
    }

    public function test_a_file_telegram_will_not_take_is_said_in_words(): void
    {
        $this->profile();
        $this->webhook(['update_id' => 2, 'business_message' => [...$this->businessMessage('', from: self::CLIENT), 'text' => null, 'voice' => ['file_id' => 'voice-1']]]);
        $this->answers['sendVoice'] = fn () => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: VOICE_MESSAGES_FORBIDDEN'];
        $this->sent = [];

        $this->webhook(['update_id' => 3, 'deleted_business_messages' => $this->deletion([1])]);

        $this->assertStringContainsString('VOICE_MESSAGES_FORBIDDEN', $this->only('sendMessage')['text']);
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
        $this->sent = [];
        $this->artisan('telegram:security-bot-notices')->assertSuccessful();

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
        $this->assertStringContainsString('Bot profilingizga ulandi', $greeting['text']);
        $this->assertNotNull(TelegramSecurityBotConnection::query()->sole()->welcomed_at);

        /* The rights changed: no second greeting. */
        $this->sent = [];
        $this->webhook(['update_id' => 2, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $this->assertSame([], $this->sent);

        $this->webhook(['update_id' => 3, 'message' => ['message_id' => 1, 'from' => ['id' => self::OWNER, 'first_name' => 'Owner'], 'chat' => ['id' => self::OWNER, 'type' => 'private'], 'text' => '/start']]);
        $this->assertStringContainsString('профиль подключён', $this->only('sendMessage')['text']);

        $this->sent = [];
        $this->webhook(['update_id' => 4, 'message' => ['message_id' => 1, 'from' => ['id' => 5555, 'first_name' => 'Stranger'], 'chat' => ['id' => 5555, 'type' => 'private'], 'text' => '/start']]);
        $start = $this->only('sendMessage');
        $this->assertSame(5555, $start['chat_id']);
        $this->assertStringContainsString('@zanjeer_security_bot', $start['text']);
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
                'profiles' => [['name' => 'Owner Ali', 'enabled' => true, 'messages' => 1]],
                'deletions' => [['messages' => 1, 'known' => 1, 'notice' => 'sent']],
            ]);

        $this->assertStringNotContainsString('Maxfiy', $report->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $report->getContent());
    }

    public function test_the_panel_saves_the_notice_switches(): void
    {
        $this->connected();
        $this->signIn();

        $this->patchJson(route('api.telegram.security-bot.options'), ['deleted' => true, 'own' => true])->assertOk();
        $this->assertSame(['deleted' => true, 'own' => true], $this->app->make(SecurityBotSettings::class)->options());
        $this->getJson(route('api.telegram.security-bot'))->assertOk()->assertJson(['options' => ['deleted' => true, 'own' => true]]);
    }

    /** The bot on, added to the owner's profile, the greeting out of the way. */
    private function profile(): void
    {
        $this->connected();
        $this->webhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $this->sent = [];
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
