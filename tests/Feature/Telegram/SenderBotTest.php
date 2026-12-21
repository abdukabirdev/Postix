<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\SenderBotDelivery;
use App\Application\Telegram\Services\SenderBotDialog;
use App\Application\Telegram\Services\SenderBotService;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Services\SenderBotWatermark;
use App\Application\Telegram\Support\BotApi;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotLead;
use App\Models\Telegram\TelegramSenderBotMessage;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotSend;
use App\Models\Role;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\Telegram\TelegramSetting;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The sender bot: Start, the language, the request to the admin, the
 * admin's word, the questions of a post, and the rounds into the groups.
 * Telegram is faked at the HTTP level.
 */
final class SenderBotTest extends TestCase
{
    private const TOKEN = '123456789:AAccccccccccccccccccccccccccccccccc';

    private const ADMIN = 8028326577;

    private const PERSON = 7001;

    private const PASSWORD = 'panel-secret';

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    private BotApi $api;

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
        (include database_path('migrations/2026_12_02_180000_create_telegram_sender_bot_messages_table.php'))->up();
        (include database_path('migrations/2026_12_04_120000_add_whole_dialog_to_telegram_sender_bot_messages.php'))->up();
        (include database_path('migrations/2026_12_04_180000_add_chat_extras_to_telegram_sender_bot_messages.php'))->up();
        (include database_path('migrations/2026_12_15_100000_create_telegram_bot_payment_tables.php'))->up();
        (include database_path('migrations/2026_12_21_140000_add_months_to_telegram_bot_subscriptions.php'))->up();
        (include database_path('migrations/2026_12_21_100000_create_telegram_bot_coupons_and_grants.php'))->up();
        (include database_path('migrations/2026_12_21_110000_create_telegram_bot_broadcasts.php'))->up();
        (include database_path('migrations/2026_12_21_150000_add_buttons_to_telegram_bot_broadcasts.php'))->up();
        (include database_path('migrations/2026_12_21_120000_create_telegram_bot_owed_replies.php'))->up();
        (include database_path('migrations/2026_12_21_130000_add_on_payment_to_telegram_sender_bot_users.php'))->up();

        /* Our people: the bot lets them in at once. */
        Schema::create('operation_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->index();
            $table->string('telegram_username')->nullable();
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->timestamps();
        });

        /* No 3-second wait between two copies into one group here. */
        config(['services.telegram.sender_bot_group_gap' => 0, 'services.telegram.sender_bot_pause' => 0]);

        $this->app->make(SenderBotSettings::class)->saveToken(self::TOKEN, ['id' => 900, 'username' => 'our_sender_bot', 'name' => 'Sender']);
        $this->api = new BotApi(self::TOKEN);
        $this->fakeTelegram();
    }

    public function test_start_asks_the_language_and_the_language_is_the_request_to_the_admin(): void
    {
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('/start'));

        $this->assertSame(['lang:ru', 'lang:uz'], array_column($this->last('sendMessage')['reply_markup']['inline_keyboard'][0], 'callback_data'));
        $this->assertSame(TelegramSenderBotUser::STATUS_NEW, $this->person()->status);

        $this->sent = [];
        $dialog->callback($this->api, $this->press('lang:uz'));

        $person = $this->person();
        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $person->status);
        $this->assertSame('uz', $person->language);
        $this->assertNotNull($person->requested_at);

        $messages = collect($this->sent)->where('method', 'sendMessage')->values();
        $this->assertSame(self::PERSON, $messages[0]['params']['chat_id']);
        $this->assertStringContainsString("so'rov administratorga yuborildi", $messages[0]['params']['text']);

        /* The admin gets it in the bot too, with the two buttons. */
        $this->assertSame(self::ADMIN, $messages[1]['params']['chat_id']);
        $this->assertSame(['adm:ok:' . $person->id, 'adm:no:' . $person->id], array_column($messages[1]['params']['reply_markup']['inline_keyboard'][0], 'callback_data'));

        /* While waiting, what they write goes to the admin, and they hear the request is still there. */
        $this->sent = [];
        $dialog->message($this->api, $this->message('salom'));
        $this->assertStringContainsString('administratorga yetkazdim', $this->last('sendMessage')['text']);
        $this->assertStringContainsString('hali unda', $this->last('sendMessage')['text']);
    }

    public function test_only_the_admin_may_press_approve_and_the_person_is_let_in(): void
    {
        $person = $this->pending();
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->callback($this->api, $this->press('adm:ok:' . $person->id, from: 1234));
        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $person->fresh()->status);
        $this->assertSame('Это может только администратор.', $this->last('answerCallbackQuery')['text']);

        $this->sent = [];
        $dialog->callback($this->api, $this->press('adm:ok:' . $person->id, from: self::ADMIN));

        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $person->fresh()->status);
        $this->assertStringContainsString('Доступ открыт', collect($this->sent)->where('method', 'sendMessage')->first()['params']['text']);
        $this->assertStringContainsString('✅ Разрешено', $this->last('editMessageText')['text']);
    }

    public function test_blocking_stops_the_running_posts_and_tells_the_person(): void
    {
        $person = $this->approved();
        $post = $this->makePost($person);

        $error = $this->app->make(SenderBotDialog::class)->decide($person, 'block');

        $this->assertNull($error);
        $this->assertSame(TelegramSenderBotUser::STATUS_BLOCKED, $person->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $post->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STOPPED_BY_ADMIN, $post->fresh()->stopped_by);
        $this->assertStringContainsString('закрыл вам доступ', $this->last('sendMessage')['text']);
    }

    public function test_a_post_is_asked_for_step_by_step_and_starts_on_the_button(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('✉️ Отправить сообщение'));
        $this->assertSame(SenderBotDialog::STEP_TEXT, $person->fresh()->step);

        $dialog->message($this->api, $this->message('Нужны водители на Ташкент', id: 55));
        $this->assertSame(SenderBotDialog::STEP_TIMES, $person->fresh()->step);

        $dialog->message($this->api, $this->message('999'));
        $this->assertStringContainsString('Нужно число от 1 до 5', $this->last('sendMessage')['text']);

        $dialog->message($this->api, $this->message('3'));
        $this->assertSame(SenderBotDialog::STEP_INTERVAL, $person->fresh()->step);

        $dialog->message($this->api, $this->message('15'));
        $this->assertSame(SenderBotDialog::STEP_CONFIRM, $person->fresh()->step);

        $confirm = $this->last('sendMessage');
        $this->assertStringContainsString('Все группы (1)', $confirm['text']);
        $this->assertStringContainsString('Сколько раз: 3', $confirm['text']);
        $this->assertStringContainsString('15 мин', $confirm['text']);
        $this->assertSame(55, $confirm['reply_parameters']['message_id']);

        $dialog->callback($this->api, $this->press('post:go'));

        $post = TelegramSenderBotPost::query()->sole();
        $this->assertSame(55, $post->source_message_id);
        $this->assertSame(3, $post->times);
        $this->assertSame(15, $post->interval_minutes);
        $this->assertSame('Нужны водители на Ташкент', $post->text);
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->status);
        $this->assertNull($person->fresh()->step);
    }

    public function test_no_group_on_means_no_post(): void
    {
        $this->group(-1001, false);
        $person = $this->approved();

        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));

        $this->assertNull($person->fresh()->step);
        $this->assertStringContainsString('ещё не добавил группы', $this->last('sendMessage')['text']);
    }

    public function test_each_round_copies_into_every_group_that_is_on_then_the_post_is_done(): void
    {
        $this->group(-1001, true);
        $this->group(-1002, true);
        $this->group(-1003, false);
        $post = $this->makePost($this->approved(), times: 2, interval: 10);
        $delivery = $this->app->make(SenderBotDelivery::class);

        $this->assertSame(2, $delivery->dispatch($this->api, fn () => null));

        $copies = collect($this->sent)->where('method', 'copyMessage')->pluck('params.chat_id')->all();
        $this->assertSame([-1001, -1002], $copies);
        $this->assertSame(1, $post->fresh()->sent_times);
        $this->assertTrue($post->fresh()->next_at->between(now()->addMinutes(9), now()->addMinutes(11)));

        /* Not yet due: nothing goes. */
        $this->sent = [];
        $this->assertSame(0, $delivery->dispatch($this->api, fn () => null));

        $this->travel(11)->minutes();
        $delivery->dispatch($this->api, fn () => null);

        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $post->fresh()->status);
        $this->assertSame(2, $post->fresh()->sent_times);
        $this->assertSame(4, TelegramSenderBotSend::query()->whereNull('error')->count());
        $this->assertStringContainsString('завершена', $this->last('sendMessage')['text']);
    }

    public function test_a_first_round_that_got_nowhere_fails_the_post_and_tells_the_person(): void
    {
        $this->fakeTelegram(copy: fn () => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to copy not found']);
        $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 5, interval: 10);

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame(TelegramSenderBotPost::STATUS_FAILED, $post->fresh()->status);
        $this->assertSame(0, $post->fresh()->sent_times);
        $this->assertStringContainsString('не дошла ни до одной группы', $this->last('sendMessage')['text']);
    }

    public function test_the_person_stops_their_own_post(): void
    {
        $person = $this->approved();
        $post = $this->makePost($person);

        $this->app->make(SenderBotDialog::class)->callback($this->api, $this->press('stop:' . $post->id));

        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $post->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STOPPED_BY_USER, $post->fresh()->stopped_by);
    }

    public function test_a_group_the_bot_is_added_to_shows_up_switched_off(): void
    {
        $this->postJson('/api/telegram/sender-bot/webhook', [
            'update_id' => 10,
            'my_chat_member' => [
                'chat' => ['id' => -1009, 'type' => 'supergroup', 'title' => 'Yuk Toshkent'],
                'from' => ['id' => self::ADMIN],
                'new_chat_member' => ['status' => 'administrator', 'user' => ['id' => 900]],
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => SenderBotService::SECRET])->assertOk();

        $group = TelegramSenderBotGroup::query()->sole();
        $this->assertSame(-1009, $group->chat_id);
        $this->assertSame('Yuk Toshkent', $group->title);
        $this->assertSame('administrator', $group->bot_status);
        $this->assertFalse($group->is_active);
    }

    public function test_the_runner_only_posts_and_never_touches_the_webhook_or_the_updates(): void
    {
        $this->group(-1001, true);
        $this->makePost($this->approved(), times: 1);

        $this->app->make(SenderBotService::class)->run(2, fn () => null);

        $methods = collect($this->sent)->pluck('method')->unique()->values()->all();
        $this->assertContains('copyMessage', $methods);
        $this->assertEmpty(array_intersect($methods, ['getUpdates', 'setWebhook', 'deleteWebhook']));
    }

    public function test_a_connected_bot_gets_its_webhook_straight_to_our_site_with_the_secret(): void
    {
        $this->app->make(SenderBotSettings::class)->forget();

        $bot = $this->app->make(SenderBotService::class)->connect(self::TOKEN);

        $this->assertSame(self::TOKEN, $this->app->make(SenderBotSettings::class)->token());
        $this->assertSame(['getMe', 'setWebhook', 'setMyCommands'], collect($this->sent)->pluck('method')->all());
        $this->assertSame(['url' => 'https://postixai.uz/api/telegram/sender-bot/webhook', 'secret_token' => SenderBotService::SECRET], $this->last('setWebhook'));
        $this->assertNull($bot['webhook_error']);
        $this->assertSame(555, $bot['id']);
    }

    public function test_another_bot_takes_the_webhook_and_the_old_one_lets_it_go(): void
    {
        $this->signIn();
        $new = '7777777:BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

        $this->group(-1001, true);
        $this->answers['getChat'] = fn () => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: PEER_ID_INVALID'];

        /* Another bot in place of the working one: only with the password. */
        $this->putJson(route('api.telegram.sender-bot.connect'), ['token' => $new])->assertStatus(423);
        $message = $this->putJson(route('api.telegram.sender-bot.connect'), ['token' => $new, 'password' => self::PASSWORD])->assertOk()->json('message');

        /* At once which groups the new bot is not in. */
        $this->assertStringContainsString(__('driver_check.sender_bot.messages.groups_missing', ['count' => 1]), $message);
        $this->assertSame(['getMe', 'deleteWebhook', 'setWebhook', 'getChat', 'setMyCommands'], collect($this->sent)->pluck('method')->all());
        $urls = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->filter(fn (string $url) => str_contains($url, 'Webhook'))->values();
        $this->assertStringContainsString('/bot' . self::TOKEN . '/deleteWebhook', $urls[0]);
        $this->assertStringContainsString('/bot' . $new . '/setWebhook', $urls[1]);
        $this->assertSame($new, $this->app->make(SenderBotSettings::class)->token());
    }

    public function test_the_panel_shows_the_webhook_and_sets_it_again(): void
    {
        $this->signIn();
        $this->answers['getWebhookInfo'] = fn () => ['ok' => true, 'result' => ['url' => '', 'pending_update_count' => 3, 'last_error_message' => 'Wrong response', 'last_error_date' => 1764750000]];

        $this->getJson(route('api.telegram.sender-bot.hook'))->assertOk()->assertJson(['webhook' => [
            'url' => '', 'ours' => false, 'pending' => 3, 'error' => 'Wrong response', 'expected' => 'https://postixai.uz/api/telegram/sender-bot/webhook',
        ]]);

        $this->postJson(route('api.telegram.sender-bot.hook.set'))->assertOk();
        $this->assertSame(['url' => 'https://postixai.uz/api/telegram/sender-bot/webhook', 'secret_token' => SenderBotService::SECRET], $this->last('setWebhook'));

        $this->answers['setWebhook'] = fn () => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: bad webhook'];
        $this->postJson(route('api.telegram.sender-bot.hook.set'))->assertStatus(422);
    }

    public function test_an_update_needs_the_secret_and_is_answered_once(): void
    {
        $update = ['update_id' => 50, 'message' => $this->message('/start')];

        $this->postJson('/api/telegram/sender-bot/webhook', $update)->assertForbidden();
        $this->postJson('/api/telegram/sender-bot/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        $this->assertSame(0, TelegramSenderBotUser::query()->count());

        /* As Telegram sends it now. */
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => SenderBotService::SECRET];

        $this->postJson('/api/telegram/sender-bot/webhook', $update, $headers)->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(TelegramSenderBotUser::STATUS_NEW, $this->person()->status);
        $this->assertSame(['lang:ru', 'lang:uz'], array_column($this->last('sendMessage')['reply_markup']['inline_keyboard'][0], 'callback_data'));

        /* The same update again (Telegram retried): not answered twice. */
        $this->sent = [];
        $this->postJson('/api/telegram/sender-bot/webhook', $update, $headers)->assertOk()->assertJson(['skipped' => 'duplicate']);
        $this->assertSame([], $this->sent);

        /* As izicrm forwarded it before 12-16, until the webhook is set again: still taken. */
        $this->postJson('/api/telegram/sender-bot/webhook', ['update_id' => 51, 'message' => $this->message('/start')], ['X-Postix-Secret' => SenderBotService::SECRET])
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertNotSame([], $this->sent);
    }

    public function test_the_report_shows_the_bot_the_runner_and_the_overdue_posts_to_the_token_only(): void
    {
        config(['services.telegram.report_token' => str_repeat('r', 40)]);
        $this->group(-1001, true);
        $post = $this->makePost($this->approved());
        $post->forceFill(['next_at' => now()->subMinutes(5)])->save();

        $this->getJson('/api/telegram/report/sender-bot')->assertNotFound();

        $report = $this->getJson('/api/telegram/report/sender-bot', ['Authorization' => 'Bearer ' . str_repeat('r', 40)])
            ->assertOk()
            ->json();

        $this->assertTrue($report['bot']['connected']);
        $this->assertSame('our_sender_bot', $report['bot']['username']);
        $this->assertNull($report['runner']['last_run_at']);
        $this->assertSame($post->id, $report['posts'][0]['id']);
        $this->assertGreaterThanOrEqual(299, $report['posts'][0]['overdue_seconds']);
        $this->assertTrue($report['groups'][0]['usable']);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($report));
    }

    public function test_a_group_ref_is_read_from_a_name_a_link_or_an_id(): void
    {
        $this->assertSame('@yuk_uz', SenderBotService::chatRef('@yuk_uz'));
        $this->assertSame('@yuk_uz', SenderBotService::chatRef('https://t.me/yuk_uz'));
        $this->assertSame(-1001234567890, SenderBotService::chatRef('-1001234567890'));
        $this->assertNull(SenderBotService::chatRef('https://t.me/+AbCdEf'));
    }

    public function test_a_driver_who_forwards_a_post_gets_the_operators_chat_and_the_operator_hears_of_it(): void
    {
        $group = $this->group(-1001, true);
        $operator = $this->approved();
        $operator->forceFill(['username' => 'ali_uz'])->save();
        $post = $this->makePost($operator, times: 1);
        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);
        $this->sent = [];

        $this->webhook(['message' => $this->forward('Нужны   водители', date: now()->timestamp)]);

        $toDriver = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::DRIVER)['params'];
        $this->assertStringContainsString('@ali_uz', $toDriver['text']);
        $this->assertSame('https://t.me/ali_uz', $toDriver['reply_markup']['inline_keyboard'][0][0]['url']);

        $toOperator = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::PERSON)['params'];
        $this->assertStringContainsString('#' . $post->id, $toOperator['text']);
        $this->assertStringContainsString('Vali', $toOperator['text']);

        $lead = TelegramSenderBotLead::query()->sole();
        $this->assertSame(TelegramSenderBotLead::STATUS_LINK, $lead->status);
        $this->assertSame($post->id, $lead->sender_bot_post_id);
        $this->assertSame(1, TelegramSenderBotEvent::query()->where('type', 'lead_link')->count());

        /* The driver is not made a person of the bot (no request, no language question). */
        $this->assertSame(0, TelegramSenderBotUser::query()->where('telegram_user_id', self::DRIVER)->count());
        $this->assertNotNull($group);
    }

    public function test_when_the_operators_chat_cannot_be_given_the_driver_is_asked_for_a_contact_and_it_goes_to_the_operator(): void
    {
        $this->group(-1001, true);
        $operator = $this->approved();
        $post = $this->makePost($operator, times: 1);
        $this->answers['sendMessage'] = fn (array $p) => str_starts_with((string) ($p['reply_markup']['inline_keyboard'][0][0]['url'] ?? ''), 'tg://')
            ? ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED']
            : null;

        $this->webhook(['message' => [...$this->forward('нужны водители'), 'text' => '/start p' . $post->id, 'forward_origin' => null]]);

        $ask = $this->last('sendMessage');
        $this->assertSame(self::DRIVER, $ask['chat_id']);
        $this->assertTrue($ask['reply_markup']['keyboard'][0][0]['request_contact']);
        $this->assertSame(TelegramSenderBotLead::STATUS_ASKED, TelegramSenderBotLead::query()->sole()->status);
        $this->assertSame(TelegramSenderBotLead::SOURCE_BUTTON, TelegramSenderBotLead::query()->sole()->source);

        $this->sent = [];
        $this->webhook(['message' => [
            'message_id' => 70,
            'from' => ['id' => self::DRIVER, 'first_name' => 'Vali', 'language_code' => 'uz'],
            'chat' => ['id' => self::DRIVER, 'type' => 'private'],
            'contact' => ['phone_number' => '+998901234567', 'first_name' => 'Vali', 'user_id' => self::DRIVER],
        ]]);

        $lead = TelegramSenderBotLead::query()->sole();
        $this->assertSame(TelegramSenderBotLead::STATUS_SENT, $lead->status);
        $this->assertSame('+998901234567', $lead->driver_phone);
        $this->assertSame(self::PERSON, $this->last('sendContact')['chat_id']);
        $this->assertStringContainsString('+998901234567', collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::PERSON)['params']['text']);
        $this->assertTrue($this->last('sendMessage')['reply_markup']['remove_keyboard']);
    }

    public function test_a_forward_of_nothing_of_ours_is_told_so(): void
    {
        $this->webhook(['message' => $this->forward('чужое объявление')]);

        $this->assertStringContainsString('topmadim', $this->last('sendMessage')['text']);
        $this->assertSame(TelegramSenderBotLead::STATUS_NOT_FOUND, TelegramSenderBotLead::query()->sole()->status);
    }

    public function test_the_groups_are_not_asked_and_every_group_that_is_on_gets_the_post(): void
    {
        $this->group(-1001, true);
        $this->group(-1002, true);
        $this->group(-1003, false);
        $person = $this->approved();
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('Нужны водители на Ташкент', id: 55));
        $this->assertSame(SenderBotDialog::STEP_TIMES, $person->fresh()->step);
        $this->assertNull($person->fresh()->draft['groups']);

        $dialog->message($this->api, $this->message('1'));
        $this->assertStringContainsString('Все группы (2)', $this->last('sendMessage')['text']);
        $dialog->callback($this->api, $this->press('post:go'));

        $post = TelegramSenderBotPost::query()->sole();
        $this->assertNull($post->group_ids);
        $this->assertSame('text', $post->payload['kind']);

        $this->sent = [];
        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);
        $this->assertSame([-1001, -1002], $this->toGroups());
    }

    public function test_a_person_caught_at_the_old_group_question_goes_on_to_the_next_one(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();
        $person->forceFill(['step' => SenderBotDialog::STEP_GROUPS, 'draft' => ['chat_id' => self::PERSON, 'message_id' => 55, 'kind' => 'text', 'text' => 'x', 'groups' => [1]]])->save();

        $this->app->make(SenderBotDialog::class)->callback($this->api, $this->press('g:next'));

        $this->assertSame(SenderBotDialog::STEP_TIMES, $person->fresh()->step);
        $this->assertNull($person->fresh()->draft['groups']);
    }

    public function test_a_message_that_cannot_be_copied_is_sent_anew_from_what_was_kept(): void
    {
        $this->fakeTelegram(copy: fn () => ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: the message can't be copied"]);
        $this->app->make(SenderBotSettings::class)->saveOptions(true, false, false);
        $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители', 'entities' => [['type' => 'bold', 'offset' => 0, 'length' => 5]]]])->save();

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $sent = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params'];
        $this->assertSame('Нужны водители', $sent['text']);
        $this->assertSame('bold', $sent['entities'][0]['type']);
        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $post->fresh()->status);
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('error')->count());
    }

    public function test_a_paused_post_waits_and_send_now_sends_it(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();
        $post = $this->makePost($person, times: 3, interval: 60);
        $post->forceFill(['next_at' => now()->addHour()])->save();
        $dialog = $this->app->make(SenderBotDialog::class);
        $delivery = $this->app->make(SenderBotDelivery::class);

        $dialog->callback($this->api, $this->press('p:pause:' . $post->id));
        $this->assertSame(TelegramSenderBotPost::STATUS_PAUSED, $post->fresh()->status);
        $this->assertStringContainsString('на паузе', $this->last('editMessageText')['text']);

        $this->travel(2)->hours();
        $this->sent = [];
        $delivery->dispatch($this->api, fn () => null);
        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());

        $dialog->callback($this->api, $this->press('p:now:' . $post->id));
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->fresh()->status);
        $delivery->dispatch($this->api, fn () => null);
        $this->assertSame(1, $post->fresh()->sent_times);
        $this->assertSame(['post_paused', 'post_now', 'round'], TelegramSenderBotEvent::query()->orderBy('id')->pluck('type')->all());
    }

    public function test_the_copies_are_deleted_from_the_groups_on_request(): void
    {
        $this->group(-1001, true);
        $this->group(-1002, true);
        $person = $this->approved();
        $post = $this->makePost($person, times: 1);
        $delivery = $this->app->make(SenderBotDelivery::class);
        $delivery->dispatch($this->api, fn () => null);

        $dialog = $this->app->make(SenderBotDialog::class);
        $dialog->callback($this->api, $this->press('p:del:' . $post->id));
        $this->assertSame('p:delok:' . $post->id, $this->last('editMessageReplyMarkup')['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $dialog->callback($this->api, $this->press('p:delok:' . $post->id));
        $this->assertNotNull($post->fresh()->delete_asked_at);

        $this->sent = [];
        $delivery->dispatch($this->api, fn () => null);

        $this->assertSame([-1001, -1002], collect($this->sent)->where('method', 'deleteMessage')->pluck('params.chat_id')->all());
        $this->assertSame(2, TelegramSenderBotSend::query()->whereNotNull('deleted_at')->count());
        $this->assertNotNull($post->fresh()->copies_deleted_at);
        $this->assertStringContainsString('удалено из групп 2', $this->last('sendMessage')['text']);
    }

    public function test_a_person_over_the_limit_may_not_start_one_more(): void
    {
        $this->group(-1001, true);
        $this->app->make(SenderBotSettings::class)->saveLimits(20, 1, 1440, 1, 10);
        $person = $this->approved();
        $this->makePost($person);

        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));

        $this->assertNull($person->fresh()->step);
        $this->assertStringContainsString('это предел', $this->last('sendMessage')['text']);
    }

    public function test_a_post_goes_at_most_five_times(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('✉️ Отправить сообщение'));
        $dialog->message($this->api, $this->message('Нужны водители', id: 55));

        $offered = array_merge(...array_map(fn (array $row) => array_column($row, 'text'), $this->last('sendMessage')['reply_markup']['keyboard']));
        $this->assertContains('1', $offered);
        $this->assertContains('5', $offered);
        $this->assertNotContains('10', $offered);

        $dialog->message($this->api, $this->message('6'));
        $this->assertSame(SenderBotDialog::STEP_TIMES, $person->fresh()->step);

        $dialog->message($this->api, $this->message('1'));
        $this->assertSame(SenderBotDialog::STEP_CONFIRM, $person->fresh()->step);
    }

    public function test_rounds_over_the_day_limit_go_tomorrow_and_no_new_post_today(): void
    {
        $this->travelTo(now()->timezone(config('app.timezone'))->setTime(12, 0));
        $this->app->make(SenderBotSettings::class)->saveLimits(5, 1, 1440, 3, 2);
        $this->group(-1001, true);
        $this->group(-1002, true);
        $person = $this->approved();
        $post = $this->makePost($person, times: 5, interval: 1);
        $delivery = $this->app->make(SenderBotDelivery::class);

        $delivery->dispatch($this->api, fn () => null);
        $this->travel(1)->minutes();
        $delivery->dispatch($this->api, fn () => null);
        $this->assertSame(2, $post->fresh()->sent_times, 'two rounds = 4 copies, the limit counts rounds');

        $this->travel(1)->minutes();
        $this->sent = [];
        $delivery->dispatch($this->api, fn () => null);

        $post->refresh();
        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());
        $this->assertSame(2, $post->sent_times);
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->status);
        $this->assertSame('00:00', $post->next_at->timezone(config('app.timezone'))->format('H:i'));
        $this->assertTrue($post->next_at->timezone(config('app.timezone'))->isTomorrow());
        $this->assertStringContainsString('предел на день', $this->last('sendMessage')['text']);
        $this->assertSame(1, TelegramSenderBotEvent::query()->where('type', 'post_day_full')->count());

        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));
        $this->assertNull($person->fresh()->step);
        $this->assertStringContainsString('Сегодня уже ушло 2 отправок', $this->last('sendMessage')['text']);

        $this->travelTo(now()->timezone(config('app.timezone'))->addDay()->setTime(0, 1));
        $delivery->dispatch($this->api, fn () => null);
        $this->assertSame(3, $post->fresh()->sent_times, 'a new day, the rounds go on');
    }

    public function test_the_saved_limits_become_five_times_and_100_rounds_a_day(): void
    {
        $settings = $this->app->make(SenderBotSettings::class);
        $settings->saveLimits(20, 2, 600, 3, 10);
        $person = $this->approved();
        $person->forceFill(['limit_per_day' => 3])->save();

        (include database_path('migrations/2026_12_02_160000_sender_bot_day_limit_in_rounds.php'))->up();

        $limits = $settings->limits();
        $this->assertSame(5, $limits['max_times']);
        $this->assertSame(100, $limits['per_day']);
        $this->assertSame(2, $limits['min_interval']);
        $this->assertSame(600, $limits['max_interval']);
        $this->assertSame(15, $person->fresh()->limit_per_day, 'their own 3 posts a day = 15 rounds');
    }

    public function test_a_person_waiting_for_access_writes_and_the_admin_gets_it_and_answers_with_reply(): void
    {
        $person = $this->pending();
        $dialog = $this->app->make(SenderBotDialog::class);

        $this->webhook(['message' => $this->message('Здравствуйте, у вас есть грузы на Москву?', id: 77)]);

        $kept = TelegramSenderBotMessage::query()->where('to_admin', true)->sole();
        $this->assertSame(TelegramSenderBotMessage::IN, $kept->direction);
        $this->assertSame('Здравствуйте, у вас есть грузы на Москву?', $kept->text);
        $this->assertNull($kept->read_at);

        /* To the admin: who wrote, with Answer / Block, then the message itself. */
        $header = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::ADMIN)['params'];
        $this->assertStringContainsString('Ali', $header['text']);
        $this->assertStringContainsString('ждёт допуска', $header['text']);
        $this->assertSame(['chat:r:' . $person->id, 'chat:b:' . $person->id], array_column($header['reply_markup']['inline_keyboard'][0], 'callback_data'));
        $copy = $this->last('copyMessage');
        $this->assertSame(self::ADMIN, $copy['chat_id']);
        $this->assertSame(self::PERSON, $copy['from_chat_id']);
        $this->assertSame(77, $copy['message_id']);
        $this->assertNotNull($kept->fresh()->admin_message_id);

        /* The person hears it went to the admin. */
        $this->assertStringContainsString('Передал ваше сообщение администратору', collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::PERSON)['params']['text']);

        /* The admin replies to the copy: the answer goes to the person. */
        $this->sent = [];
        $this->webhook(['message' => [
            'message_id' => 500,
            'from' => ['id' => self::ADMIN, 'first_name' => 'A'],
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'text' => 'Да, есть. Напишите номер.',
            'reply_to_message' => ['message_id' => $kept->fresh()->admin_message_id],
        ]]);

        $toPerson = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::PERSON)['params'];
        $this->assertStringContainsString('Сообщение от администратора', $toPerson['text']);
        $this->assertStringContainsString('Да, есть. Напишите номер.', $toPerson['text']);
        $this->assertStringContainsString('Отправлено', collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::ADMIN)['params']['text']);

        $answer = TelegramSenderBotMessage::query()->where('direction', TelegramSenderBotMessage::OUT)->where('via', '!=', TelegramSenderBotMessage::VIA_AUTO)->sole();
        $this->assertSame(TelegramSenderBotMessage::VIA_BOT, $answer->via);
        $this->assertNull($answer->error);
        $this->assertNotNull($kept->fresh()->read_at, 'answered = seen');
        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $person->fresh()->status);
    }

    public function test_answer_button_asks_for_the_answer_and_the_reply_to_it_goes_to_the_person(): void
    {
        $person = $this->approved();
        TelegramSenderBotUser::query()->create(['telegram_user_id' => self::ADMIN, 'language' => 'ru', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);

        $this->answers['sendMessage'] = fn (array $p) => ($p['reply_markup']['force_reply'] ?? false) ? ['ok' => true, 'result' => ['message_id' => 900]] : null;
        $this->webhook(['callback_query' => $this->press('chat:r:' . $person->id, from: self::ADMIN)]);

        $this->assertStringContainsString('Ответ для Ali', $this->last('sendMessage')['text']);

        $this->webhook(['message' => [
            'message_id' => 501,
            'from' => ['id' => self::ADMIN, 'first_name' => 'A'],
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'text' => 'Привет от админа',
            'reply_to_message' => ['message_id' => 900],
        ]]);

        $this->assertTrue(collect($this->sent)->where('method', 'sendMessage')->contains(fn ($c) => $c['params']['chat_id'] === self::PERSON && str_contains($c['params']['text'], 'Привет от админа')));
        $this->assertSame(1, TelegramSenderBotMessage::query()->where('direction', 'out')->where('via', '!=', 'auto')->count());
    }

    public function test_one_let_in_writes_through_the_button_and_a_blocked_one_is_only_kept(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();

        $this->webhook(['message' => $this->message('💬 Написать администратору')]);
        $this->assertSame(SenderBotDialog::STEP_CHAT, $person->fresh()->step);

        $this->webhook(['message' => $this->message('Почему мой пост не ушёл в группу? Уже час жду', id: 78)]);

        $this->assertNull($person->fresh()->step);
        $this->assertSame(0, TelegramSenderBotPost::query()->count(), 'not taken as a post');
        $this->assertSame('Почему мой пост не ушёл в группу? Уже час жду', TelegramSenderBotMessage::query()->where('to_admin', true)->sole()->text);
        $this->assertSame(self::ADMIN, $this->last('copyMessage')['chat_id']);
        $this->assertStringContainsString('Передал администратору', collect($this->sent)->where('method', 'sendMessage')->where('params.chat_id', self::PERSON)->last()['params']['text']);

        /* Blocked: kept, seen at once, not brought to the admin. */
        $person->forceFill(['status' => TelegramSenderBotUser::STATUS_BLOCKED])->save();
        $this->sent = [];
        $this->webhook(['message' => $this->message('спам спам спам', id: 79)]);

        $this->assertSame(2, TelegramSenderBotMessage::query()->where('to_admin', true)->count());
        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());
        $this->assertNotNull(TelegramSenderBotMessage::query()->where('to_admin', true)->latest('id')->first()->read_at);
    }

    public function test_the_panel_lists_the_conversations_opens_one_and_answers(): void
    {
        $this->signIn();
        $person = $this->pending();
        $this->webhook(['message' => $this->message('Есть работа?', id: 80)]);
        $this->webhook(['message' => $this->message('Ответьте пожалуйста', id: 81)]);

        $this->assertSame(2, $this->getJson('/api/telegram/sender-bot/badge')->json('pending') - 1, 'the request and the 2 unread');

        $list = $this->getJson('/api/telegram/sender-bot/chats')->assertOk()->json();
        $this->assertSame(2, $list['unread']);
        $this->assertSame($person->id, $list['chats'][0]['user']['id']);
        $this->assertSame(TelegramSenderBotMessage::VIA_AUTO, $list['chats'][0]['last']['via'], 'the bot answered last');
        $this->assertSame(2, $list['chats'][0]['unread']);

        $this->assertCount(1, $this->getJson('/api/telegram/sender-bot/chats?q=' . urlencode('работа'))->json('chats'));
        $this->assertCount(0, $this->getJson('/api/telegram/sender-bot/chats?q=nobody')->json('chats'));

        $thread = $this->getJson('/api/telegram/sender-bot/chats/' . $person->id)->assertOk()->json();
        /* The whole dialog: each of their messages, then the bot's answer to it. */
        $this->assertSame(['Есть работа?', 'Ответьте пожалуйста'], array_column(array_filter($thread['messages'], fn ($m) => $m['direction'] === 'in'), 'text'));
        $this->assertSame(['in', 'out', 'in', 'out'], array_slice(array_column($thread['messages'], 'direction'), 0, 4));
        $this->assertSame('auto', $thread['messages'][1]['via']);
        $this->assertTrue($thread['messages'][0]['to_admin']);
        $this->assertFalse($thread['more']);
        $this->assertSame(0, $thread['unread'], 'opened = seen');

        $this->sent = [];
        $this->postJson('/api/telegram/sender-bot/chats/' . $person->id, ['text' => 'Пока нет, напишем'])->assertOk()->assertJsonPath('row.direction', 'out');

        $this->assertStringContainsString('Пока нет, напишем', $this->last('sendMessage')['text']);
        $this->assertSame(self::PERSON, $this->last('sendMessage')['chat_id']);
        $this->assertSame(TelegramSenderBotMessage::VIA_PANEL, TelegramSenderBotMessage::query()->latest('id')->first()->via);

        /* "Написать через бота" on the users page lands in the same conversation. */
        $this->postJson('/api/telegram/sender-bot/users/' . $person->id . '/message', ['text' => 'Ещё одно'])->assertOk();
        $this->assertSame(4, collect($this->getJson('/api/telegram/sender-bot/chats/' . $person->id)->json('messages'))->where('via', '!=', 'auto')->count());

        /* The report shows them to the token (to check prod without the panel). */
        config(['services.telegram.report_token' => str_repeat('r', 40)]);
        $chats = $this->getJson('/api/telegram/report/sender-bot', ['Authorization' => 'Bearer ' . str_repeat('r', 40)])->assertOk()->json('chats');
        $this->assertSame(0, $chats['unread']);
        $this->assertSame('Ещё одно', $chats['latest'][0]['text']);
        $this->assertSame('out', $chats['latest'][0]['direction']);
    }

    public function test_the_chat_shows_files_and_quotes_and_the_admin_sends_files_changes_and_takes_back(): void
    {
        $this->signIn();
        $person = $this->pending();

        /* A photo with a caption, then a text answering it. */
        $photo = $this->message('', id: 90);
        unset($photo['text']);
        $photo['caption'] = 'вот скрин';
        $photo['photo'] = [['file_id' => 'small', 'width' => 90, 'height' => 60], ['file_id' => 'BIG', 'width' => 800, 'height' => 600, 'file_size' => 1234]];
        $this->webhook(['message' => $photo]);
        $quote = $this->message('это про него', id: 91);
        $quote['reply_to_message'] = ['message_id' => 90];
        $this->webhook(['message' => $quote]);

        $thread = $this->getJson('/api/telegram/sender-bot/chats/' . $person->id)->assertOk()->json();
        $in = collect($thread['messages'])->where('direction', 'in')->values();
        $this->assertSame('photo', $in[0]['kind']);
        $this->assertSame(800, $in[0]['media']['width']);
        $this->assertNotNull($in[0]['file']);
        $this->assertSame($in[0]['id'], $in[1]['reply']['id'], 'the quoted message is found');
        $this->assertSame('вот скрин', $in[1]['reply']['text']);
        $this->assertSame(1, $thread['card']['counts']['media'], 'the photo is in the card');
        $this->assertSame($in[0]['id'], $thread['first_unread']);

        /* The file itself: taken from Telegram by the bot once. */
        $this->answers['getFile'] = fn (array $p) => ['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg']];
        $cached = storage_path('app/private/sender-bot-files/' . sha1('BIG'));
        @unlink($cached);
        $this->get($in[0]['file'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertFileExists($cached);
        $this->assertSame('BIG', $this->last('getFile')['file_id']);
        @unlink($cached);

        /* The admin answers with a photo and a file, quoting the person's message. */
        $before = TelegramSenderBotMessage::query()->max('id');
        $this->answers['sendPhoto'] = fn () => ['ok' => true, 'result' => ['message_id' => 200, 'photo' => [['file_id' => 'OUT_PHOTO', 'width' => 10, 'height' => 10]]]];
        $this->answers['sendDocument'] = fn () => ['ok' => true, 'result' => ['message_id' => 201, 'document' => ['file_id' => 'OUT_DOC', 'file_name' => 'act.pdf', 'mime_type' => 'application/pdf']]];

        $this->post('/api/telegram/sender-bot/chats/' . $person->id, [
            'text' => 'Смотрите',
            'reply_to' => 91,
            'files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->create('act.pdf', 10, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(2, 'rows');

        $parts = fn (string $method) => collect($this->last($method))->pluck('contents', 'name');
        $this->assertStringContainsString('Смотрите', $parts('sendPhoto')['caption']);
        $this->assertSame(91, json_decode($parts('sendPhoto')['reply_parameters'], true)['message_id']);
        $this->assertFalse($parts('sendDocument')->has('caption'), 'the text goes under the first file only');

        $new = TelegramSenderBotMessage::query()->where('id', '>', $before)->orderBy('id')->get();
        $this->assertSame(['photo', 'document'], $new->pluck('kind')->all());
        $this->assertSame(['OUT_PHOTO', 'OUT_DOC'], $new->pluck('file_id')->all());
        $this->assertSame('act.pdf', $new[1]->media['name']);
        $this->assertSame(91, $new[0]->reply_to);
        $this->assertSame(auth()->id(), $new[0]->admin_user_id);

        /* Asked every few seconds: only what is new, with who of the panel wrote it. */
        $newer = $this->getJson('/api/telegram/sender-bot/chats/' . $person->id . '?after=' . $before)->assertOk()->json('messages');
        $this->assertSame([$new[0]->id, $new[1]->id], array_column($newer, 'id'));
        $this->assertSame('Checker', $newer[0]['admin']);
        $this->assertSame('это про него', $newer[0]['reply']['text']);

        /* A text of the panel is changed in Telegram too; a photo is not. */
        $this->answers['sendMessage'] = fn () => ['ok' => true, 'result' => ['message_id' => 202]];
        $text = $this->postJson('/api/telegram/sender-bot/chats/' . $person->id, ['text' => 'опечатка'])->assertOk()->json('row');
        $this->assertTrue($text['can_edit']);
        $this->patchJson('/api/telegram/sender-bot/chats/messages/' . $text['id'], ['text' => 'исправил'])->assertOk()->assertJsonPath('row.edited', true);
        $this->assertSame(202, $this->last('editMessageText')['message_id']);
        $this->assertStringContainsString('исправил', $this->last('editMessageText')['text']);
        $this->patchJson('/api/telegram/sender-bot/chats/messages/' . $new[0]->id, ['text' => 'x'])->assertStatus(422);

        /* Taken back from the person's chat. */
        $this->deleteJson('/api/telegram/sender-bot/chats/messages/' . $text['id'])->assertOk();
        $this->assertSame(202, $this->last('deleteMessage')['message_id']);
        $this->assertNotNull(TelegramSenderBotMessage::query()->find($text['id'])->deleted_at);
        $this->deleteJson('/api/telegram/sender-bot/chats/messages/' . $text['id'])->assertStatus(422);
        /* A person's message is not the admin's to delete. */
        $this->deleteJson('/api/telegram/sender-bot/chats/messages/' . $in[0]['id'])->assertStatus(422);
    }

    public function test_the_whole_dialog_is_kept_what_they_write_press_and_what_the_bot_says(): void
    {
        $this->signIn();
        $this->answers['sendMessage'] = fn (array $p) => ['ok' => true, 'result' => ['message_id' => 300 + count($this->sent)]];

        /* A new person: their /start first, then the bot's question with its buttons. */
        $this->webhook(['message' => $this->message('/start', id: 10)]);
        $person = $this->person();
        $question = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::PERSON)['params'];

        /* They press a button under it: kept by its label. */
        $press = $this->press('lang:ru');
        $press['message']['reply_markup'] = $question['reply_markup'];
        $this->webhook(['callback_query' => $press]);

        $rows = TelegramSenderBotMessage::query()->where('sender_bot_user_id', $person->id)->orderBy('id')->get();
        $this->assertSame(['in', 'out', 'in'], $rows->take(3)->pluck('direction')->all());
        $this->assertSame('/start', $rows[0]->text);
        $this->assertSame(TelegramSenderBotMessage::VIA_AUTO, $rows[1]->via);
        $this->assertSame($question['text'], $rows[1]->text);
        $this->assertSame([array_column($question['reply_markup']['inline_keyboard'][0], 'text')], $rows[1]->buttons);
        $this->assertSame(TelegramSenderBotMessage::KIND_BUTTON, $rows[2]->kind);
        $this->assertSame($question['reply_markup']['inline_keyboard'][0][0]['text'], $rows[2]->text);
        $this->assertSame(0, $rows->where('direction', 'in')->where('to_admin', true)->count(), 'not to the admin');
        $this->assertSame(0, $this->getJson('/api/telegram/sender-bot/chats')->json('unread'), 'the badge does not light for the dialog');

        /* The bot changes one of its messages: the kept one shows it as it is now. */
        $this->app->make(SenderBotSettings::class)->api()->call('editMessageText', ['chat_id' => self::PERSON, 'message_id' => $rows[1]->chat_message_id, 'text' => 'Изменено']);
        $this->assertSame('Изменено', $rows[1]->fresh()->text);
        $this->assertNull($rows[1]->fresh()->buttons);

        /* The admin's own chat with the bot and the groups are not anybody's dialog. */
        $before = TelegramSenderBotMessage::query()->count();
        $this->webhook(['message' => ['message_id' => 11, 'from' => ['id' => self::ADMIN, 'first_name' => 'A'], 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => '/start']]);
        $this->app->make(SenderBotSettings::class)->api()->call('sendMessage', ['chat_id' => -1001, 'text' => 'в группу']);
        $this->assertSame($before, TelegramSenderBotMessage::query()->count());

        /* Older ones are fetched with ?before. */
        $thread = $this->getJson('/api/telegram/sender-bot/chats/' . $person->id . '?before=' . $rows[2]->id)->assertOk()->json();
        $this->assertSame([$rows[0]->id, $rows[1]->id], array_column($thread['messages'], 'id'));
    }

    public function test_in_the_quiet_hours_the_rounds_wait_till_their_end(): void
    {
        $this->travelTo(now()->timezone(config('app.timezone'))->setTime(23, 30));
        $this->app->make(SenderBotSettings::class)->saveLimits(20, 1, 1440, 3, 10, '23:00', '07:00');
        $this->group(-1001, true);
        $post = $this->makePost($this->approved());

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());
        $this->assertSame('07:00', $post->fresh()->next_at->timezone(config('app.timezone'))->format('H:i'));
        $this->assertTrue($post->fresh()->next_at->isTomorrow() || $post->fresh()->next_at->timezone(config('app.timezone'))->isTomorrow());
    }

    public function test_the_groups_list_carries_the_links_to_open_them(): void
    {
        $this->group(-1001, true)->forceFill(['username' => 'yuk_uz'])->save();
        $this->group(-1002, true)->forceFill(['invite_link' => 'https://t.me/+AbCd'])->save();
        $this->approved();

        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('👥 Группы'));

        $list = $this->last('sendMessage');
        $this->assertSame('HTML', $list['parse_mode']);
        $this->assertStringContainsString('<a href="https://t.me/yuk_uz">', $list['text']);
        $this->assertStringContainsString('<a href="https://t.me/+AbCd">', $list['text']);
        $this->assertSame(['https://t.me/yuk_uz', 'https://t.me/+AbCd'], array_column(array_merge(...$list['reply_markup']['inline_keyboard']), 'url'));
    }

    public function test_the_admin_has_a_menu_in_the_bot_and_stops_a_post_of_somebody_else(): void
    {
        $this->group(-1001, true);
        $post = $this->makePost($this->approved());
        TelegramSenderBotUser::query()->create(['telegram_user_id' => self::ADMIN, 'language' => 'ru', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);

        $this->webhook(['message' => [...$this->message('🛠 Админ'), 'from' => ['id' => self::ADMIN, 'first_name' => 'A'], 'chat' => ['id' => self::ADMIN, 'type' => 'private']]]);
        $this->assertStringContainsString('Идут рассылки: 1', $this->last('sendMessage')['text']);

        $this->webhook(['callback_query' => $this->press('a:stop:' . $post->id, from: self::ADMIN)]);

        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $post->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STOPPED_BY_ADMIN, $post->fresh()->stopped_by);
        $this->assertTrue(collect($this->sent)->where('method', 'sendMessage')->contains(fn ($c) => $c['params']['chat_id'] === self::PERSON && str_contains($c['params']['text'], 'Администратор остановил')));

        /* Somebody else may not press the admin's buttons. */
        $this->webhook(['callback_query' => [...$this->press('a:now:' . $post->id), 'id' => 'q2']]);
        $this->assertSame('Это может только администратор.', $this->last('answerCallbackQuery')['text']);
    }

    public function test_a_new_post_of_somebody_else_is_brought_to_the_admin(): void
    {
        $this->group(-1001, true);
        $person = $this->approved();
        $person->forceFill(['step' => SenderBotDialog::STEP_CONFIRM, 'draft' => ['chat_id' => self::PERSON, 'message_id' => 55, 'kind' => 'text', 'text' => 'Нужны', 'times' => 1, 'interval' => 0]])->save();

        $this->app->make(SenderBotDialog::class)->callback($this->api, $this->press('post:go'));

        $this->assertSame(self::ADMIN, $this->last('copyMessage')['chat_id']);
        $card = collect($this->sent)->where('method', 'sendMessage')->last(fn ($c) => $c['params']['chat_id'] === self::ADMIN)['params'];
        $this->assertStringContainsString('Новая рассылка', $card['text']);
        $this->assertContains('a:block:' . TelegramSenderBotPost::query()->sole()->id, array_column(array_merge(...$card['reply_markup']['inline_keyboard']), 'callback_data'));
    }

    private const DRIVER = 9100;

    public function test_a_copy_carries_the_authors_profile_our_channel_and_the_coloured_buttons(): void
    {
        $group = $this->group(-1001, true);
        $operator = $this->approved();
        $operator->forceFill(['username' => 'ali_uz'])->save();
        $post = $this->makePost($operator, times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители 🚛', 'entities' => [['type' => 'bold', 'offset' => 0, 'length' => 5]]]])->save();

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());
        $sent = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params'];
        /* The person's text as it is, their name under the line (the owner, 12-02). */
        $this->assertSame("Нужны водители 🚛\n\n" . SenderBotWatermark::LINE . "\n👤 E'lon egasi: " . $operator->name() . "\n" . SenderBotSettings::DEFAULT_OPTIONS['channel_text'], $sent['text']);

        /* The person's own entities stay; their name is no link (the owner, 12-07), the button leads to them. */
        $tag = '&p=' . $post->id . '&g=' . $group->id;
        $entities = collect($sent['entities']);
        $this->assertSame(['type' => 'bold', 'offset' => 0, 'length' => 5], $entities->first());
        $this->assertNull($entities->firstWhere('type', 'text_mention'));
        $this->assertSame(['https://postixai.uz/t/egsgrouplogisticsrequest?k=c' . $tag], $entities->where('type', 'text_link')->pluck('url')->values()->all(), 'only the channel line is a link, through our site');
        $channel = $entities->firstWhere('type', 'text_link');
        $this->assertSame(SenderBotSettings::DEFAULT_OPTIONS['channel_text'], $this->cut($sent['text'], $channel['offset'], $channel['length']));
        $this->assertStringNotContainsString('https://t.me/', json_encode($sent, JSON_UNESCAPED_SLASHES));

        /* No link cards under a post (the owner, 12-02). */
        $this->assertSame(['is_disabled' => true], $sent['link_preview_options']);

        $rows = $sent['reply_markup']['inline_keyboard'];
        $this->assertSame([['success'], ['primary', 'danger']], array_map(fn ($row) => array_column($row, 'style'), $rows));
        /* The buttons go through our site, which counts who opened them (12-16: its certificate is back). */
        $this->assertSame('https://postixai.uz/t/ali_uz?k=a' . $tag, $rows[0][0]['url']);
        $this->assertSame('https://postixai.uz/t/egsgrouplogisticsrequest?k=c' . $tag, $rows[1][0]['url']);
        $this->assertSame('https://postixai.uz/t/our_sender_bot?k=b&start=' . $tag, $rows[1][1]['url']);
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('error')->count());
    }

    public function test_links_go_straight_to_telegram_when_the_site_is_switched_off(): void
    {
        /* As 12-07..12-16, while the site's certificate was dead: the switch in .env brings it back. */
        config(['services.telegram.sender_bot_via_site' => false]);
        TelegramSetting::set(SenderBotSettings::OPTIONS_KEY, ['driver_contacts' => true, 'contact_button' => false, 'watermark' => true, 'via_site' => false]);
        $this->assertArrayNotHasKey('via_site', $this->app->make(SenderBotSettings::class)->options());

        $this->group(-1001, true);
        $operator = $this->approved();
        $operator->forceFill(['username' => 'ali_uz'])->save();
        $post = $this->makePost($operator, times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $sent = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params'];
        $rows = $sent['reply_markup']['inline_keyboard'];
        $this->assertSame('https://t.me/ali_uz', $rows[0][0]['url']);
        $this->assertSame('https://t.me/egsgrouplogisticsrequest', $rows[1][0]['url']);
        $this->assertSame('https://t.me/our_sender_bot?start', $rows[1][1]['url']);
        $this->assertStringNotContainsString('postixai.uz', json_encode($sent, JSON_UNESCAPED_SLASHES));
    }

    public function test_an_author_without_a_username_gets_a_button_that_opens_the_bot(): void
    {
        $group = $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'photo', 'file_id' => 'AgAD', 'caption' => 'Фура на Москву']])->save();

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $sent = $this->last('sendPhoto');
        $this->assertSame(-1001, $sent['chat_id']);
        $this->assertStringStartsWith("Фура на Москву\n\n" . SenderBotWatermark::LINE, $sent['caption']);
        /* No @username: the name is plain text (12-07, no links in the text), the button opens the bot with the post. */
        $this->assertNull(collect($sent['caption_entities'])->firstWhere('type', 'text_mention'));
        $this->assertSame('https://postixai.uz/t/our_sender_bot?k=p&start=p' . $post->id . '&p=' . $post->id . '&g=' . $group->id, $sent['reply_markup']['inline_keyboard'][0][0]['url']);
    }

    public function test_a_copy_telegram_refuses_with_the_watermark_goes_plain(): void
    {
        $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $this->answers['sendMessage'] = fn (array $p) => $p['chat_id'] === -1001
            ? ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities"]
            : null;

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame([-1001], collect($this->sent)->where('method', 'copyMessage')->pluck('params.chat_id')->all());
        $this->assertArrayNotHasKey('reply_markup', $this->last('copyMessage'));
        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $post->fresh()->status);
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('error')->count());
    }

    public function test_a_group_that_refuses_the_bot_is_not_tried_again_with_the_plain_copy(): void
    {
        $group = $this->group(-1001, true);
        $this->group(-1002, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $this->answers['sendMessage'] = fn (array $p) => $p['chat_id'] === -1001
            ? ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']
            : null;

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame([], collect($this->sent)->where('method', 'copyMessage')->all());
        $this->assertSame('left', $group->fresh()->bot_status);
        $this->assertSame('chat not found', TelegramSenderBotSend::query()->where('sender_bot_group_id', $group->id)->value('error'));
        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $post->fresh()->status);
    }

    public function test_a_group_that_became_a_supergroup_gets_its_new_id_and_the_copy(): void
    {
        $group = $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $this->answers['sendMessage'] = fn (array $p) => $p['chat_id'] === -1001
            ? ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: group chat was upgraded to a supergroup chat', 'parameters' => ['migrate_to_chat_id' => -1009001]]
            : null;

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame(-1009001, $group->fresh()->chat_id);
        $this->assertSame([-1001, -1009001], $this->toGroups());
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('error')->count());
    }

    public function test_a_copy_telegram_asks_to_wait_for_is_tried_again(): void
    {
        $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $tries = 0;
        $this->answers['sendMessage'] = function (array $p) use (&$tries) {
            return $p['chat_id'] === -1001 && ++$tries < 3
                ? ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 1', 'parameters' => ['retry_after' => 1]]
                : null;
        };

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame(3, $tries);
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('error')->count());
    }

    public function test_no_watermark_when_it_is_off_or_would_not_fit(): void
    {
        $this->group(-1001, true);
        $post = $this->makePost($this->approved(), times: 2, interval: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => str_repeat('а', 4090)]])->save();
        $delivery = $this->app->make(SenderBotDelivery::class);

        $delivery->dispatch($this->api, fn () => null);
        $this->assertSame([-1001], collect($this->sent)->where('method', 'copyMessage')->pluck('params.chat_id')->all());
        $this->assertSame('success', $this->last('copyMessage')['reply_markup']['inline_keyboard'][0][0]['style']);

        $this->app->make(SenderBotSettings::class)->saveOptions(true, false, false);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $this->sent = [];
        $this->travel(2)->minutes();
        $delivery->dispatch($this->api, fn () => null);

        $this->assertSame([-1001], collect($this->sent)->where('method', 'copyMessage')->pluck('params.chat_id')->all());
        $this->assertArrayNotHasKey('reply_markup', $this->last('copyMessage'));
    }

    public function test_a_forwarded_copy_with_the_watermark_finds_its_post(): void
    {
        $this->group(-1001, true);
        $operator = $this->approved();
        $operator->forceFill(['username' => 'ali_uz'])->save();
        $post = $this->makePost($operator, times: 1);
        $post->forceFill(['payload' => ['kind' => 'text', 'text' => 'Нужны водители']])->save();
        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);
        $copy = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', -1001)['params']['text'];
        $this->sent = [];

        $this->webhook(['message' => $this->forward($copy, date: now()->timestamp)]);

        $this->assertSame($post->id, TelegramSenderBotLead::query()->sole()->sender_bot_post_id);
        $this->assertSame('Нужны водители', SenderBotWatermark::strip($copy));
    }

    public function test_the_overview_counts_today_the_days_the_top_and_the_queue(): void
    {
        $this->signIn();
        $group = $this->group(-1001, true);
        $this->group(-1002, true);
        $person = $this->approved();
        $done = $this->makePost($person, times: 1);
        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);
        $late = $this->makePost($person, times: 4, interval: 25);
        $late->forceFill(['next_at' => now()->subMinutes(5)])->save();
        TelegramSenderBotLead::query()->create(['sender_bot_post_id' => $done->id, 'sender_bot_user_id' => $person->id, 'driver_telegram_id' => 1, 'status' => TelegramSenderBotLead::STATUS_LINK]);
        TelegramSenderBotSend::query()->create(['sender_bot_post_id' => $done->id, 'sender_bot_group_id' => $group->id, 'round' => 1, 'error' => 'chat not found']);
        $group->forceFill(['last_error' => 'chat not found'])->save();

        $stats = $this->getJson('/api/telegram/sender-bot/stats')->assertOk()->json();

        $today = $stats['periods']['today'];
        $this->assertSame(2, $today['posts']);
        $this->assertSame(1, $today['posters']);
        $this->assertSame(2, $today['copies']);
        $this->assertSame(1, $today['failed']);
        $this->assertSame(1, $today['leads']);
        $this->assertSame(0, $stats['periods']['yesterday']['posts']);

        $this->assertCount(14, $stats['days']);
        $this->assertSame(now()->toDateString(), $stats['days'][0]['day']);
        $this->assertSame(2, $stats['days'][0]['copies']);
        $this->assertSame(2, array_sum(array_column($stats['hours'], 'copies')));

        $this->assertSame($person->id, $stats['top'][0]['id']);
        $this->assertSame(2, $stats['top'][0]['copies']);

        $this->assertSame(1, $stats['queue']['active']);
        $this->assertSame(1, $stats['queue']['late']);
        $this->assertSame(2, $stats['queue']['groups']);
        /* Late: one round now, then at 25 and 50 minutes - three rounds into two groups. */
        $this->assertSame(3, $stats['queue']['rounds_next_hour']);
        $this->assertSame(6, $stats['queue']['copies_next_hour']);

        $first = $stats['groups'][0];
        $this->assertSame($group->id, $first['id']);
        $this->assertTrue($first['trouble']);
    }

    public function test_the_users_are_found_and_carry_what_they_did(): void
    {
        $this->signIn();
        $this->group(-1001, true);
        $person = $this->approved();
        $person->forceFill(['username' => 'ali_uz', 'note' => 'EGS Logistics'])->save();
        TelegramSenderBotUser::query()->create(['telegram_user_id' => 7002, 'first_name' => 'Vali', 'status' => TelegramSenderBotUser::STATUS_PENDING]);
        $this->makePost($person, times: 1);
        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $all = $this->getJson('/api/telegram/sender-bot/users')->assertOk()->json('users');
        $this->assertCount(2, $all);

        $found = $this->getJson('/api/telegram/sender-bot/users?q=' . urlencode('egs log'))->assertOk()->json('users');
        $this->assertCount(1, $found);
        $this->assertSame($person->id, $found[0]['id']);
        $this->assertSame(1, $found[0]['posts']);
        $this->assertSame(1, $found[0]['today_posts']);
        $this->assertSame(1, $found[0]['copies']);
        $this->assertSame(1, $found[0]['copies_today']);
        $this->assertSame(['max_active' => 3, 'per_day' => 100], $found[0]['limits']);

        $this->assertCount(1, $this->getJson('/api/telegram/sender-bot/users?q=@ali_uz')->json('users'));
        $this->assertCount(1, $this->getJson('/api/telegram/sender-bot/posts?q=' . urlencode('водители') . '&today=1')->json('posts'));
        $this->assertCount(0, $this->getJson('/api/telegram/sender-bot/posts?q=' . urlencode('нет такого'))->json('posts'));
    }

    public function test_a_persons_own_limits_hold_them_instead_of_the_common_ones(): void
    {
        $this->signIn();
        $this->group(-1001, true);
        $person = $this->approved();

        $this->patchJson('/api/telegram/sender-bot/users/' . $person->id, ['note' => '  Ташкент  ', 'limit_active' => 1, 'limit_per_day' => null])->assertOk();

        $person->refresh();
        $this->assertSame('Ташкент', $person->note);
        $this->assertSame(1, $person->limit_active);
        $this->assertNull($person->limit_per_day);
        $this->assertSame(1, TelegramSenderBotEvent::query()->where('type', 'user_updated')->count());

        $this->makePost($person);
        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));

        $this->assertStringContainsString('уже 1 идущих', $this->last('sendMessage')['text']);
    }

    public function test_the_admin_stops_all_posts_of_a_person_and_writes_to_one_or_to_all(): void
    {
        $this->signIn();
        $person = $this->approved();
        $one = $this->makePost($person);
        $two = $this->makePost($person);
        $two->forceFill(['status' => TelegramSenderBotPost::STATUS_PAUSED])->save();

        $this->postJson('/api/telegram/sender-bot/users/' . $person->id . '/stop')->assertOk();

        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $one->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $two->fresh()->status);
        $this->assertStringContainsString('остановил все ваши рассылки (2)', $this->last('sendMessage')['text']);
        $this->postJson('/api/telegram/sender-bot/users/' . $person->id . '/stop')->assertStatus(422);

        $this->sent = [];
        $this->postJson('/api/telegram/sender-bot/users/' . $person->id . '/message', ['text' => 'Завтра перерыв'])->assertOk();
        $this->assertSame(self::PERSON, $this->last('sendMessage')['chat_id']);
        $this->assertStringContainsString("Сообщение от администратора:\n\nЗавтра перерыв", $this->last('sendMessage')['text']);

        TelegramSenderBotUser::query()->create(['telegram_user_id' => 7002, 'first_name' => 'Vali', 'language' => 'uz', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);
        TelegramSenderBotUser::query()->create(['telegram_user_id' => 7003, 'first_name' => 'Gani', 'status' => TelegramSenderBotUser::STATUS_PENDING]);
        $this->answers['sendMessage'] = fn (array $p) => $p['chat_id'] === 7002 ? ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'] : null;
        $this->sent = [];

        $answer = $this->postJson('/api/telegram/sender-bot/users/broadcast', ['text' => 'Новые группы'])->assertOk()->json();

        $this->assertSame([self::PERSON, 7002], collect($this->sent)->where('method', 'sendMessage')->pluck('params.chat_id')->all());
        $this->assertCount(1, $answer['failed']);
        $this->assertSame(['sent' => 1, 'failed' => 1], array_intersect_key(TelegramSenderBotEvent::query()->where('type', 'broadcast')->sole()->data, ['sent' => 1, 'failed' => 1]));
    }

    public function test_one_of_ours_is_let_in_at_start_and_sees_their_cargo(): void
    {
        $ours = $this->operator();
        $cargo = $this->cargo($ours);
        $this->cargo(OperationUser::query()->create(['name' => 'OTHER', 'name_normalized' => 'OTHER']), 'EGS2');

        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('/start'));

        $person = $this->person();
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $person->status, 'no language question, no admin decision');
        $this->assertSame($ours->id, $person->operation_user_id);
        $this->assertNotNull($person->language);
        $this->assertSame('approved_auto', TelegramSenderBotEvent::query()->sole()->type);

        $toPerson = collect($this->sent)->where('method', 'sendMessage')->where('params.chat_id', self::PERSON)->values();
        $this->assertStringContainsString('📦', $toPerson[0]['params']['text']);
        $this->assertContains(__('sender_bot.btn_cargo', [], $person->locale()), collect($toPerson[0]['params']['reply_markup']['keyboard'])->flatten(1)->pluck('text')->all());

        $buttons = $toPerson->pluck('params.reply_markup.inline_keyboard')->filter()->flatten(2)->pluck('callback_data')->all();
        $this->assertContains('c:stop:' . $cargo->id, $buttons, 'their own cargo, with its buttons');
        $this->assertCount(1, array_filter($buttons, fn ($data) => str_starts_with((string) $data, 'c:stop:')), "nobody else's cargo");

        $toAdmin = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::ADMIN);
        $this->assertStringContainsString('наш человек', $toAdmin['params']['text']);
        $this->assertStringContainsString('ALI VALIYEV', $toAdmin['params']['text']);
    }

    public function test_ours_are_found_by_the_username_and_strangers_still_ask(): void
    {
        OperationUser::query()->create(['name' => 'ALI', 'name_normalized' => 'ALI', 'telegram_username' => '@Ali_UZ']);
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('/start'));
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $this->person()->status);

        $stranger = [...$this->message('/start'), 'from' => ['id' => 7009, 'first_name' => 'Stranger', 'username' => 'nobody']];
        $dialog->message($this->api, $stranger);

        $this->assertSame(TelegramSenderBotUser::STATUS_NEW, TelegramSenderBotUser::query()->where('telegram_user_id', 7009)->sole()->status);
        $this->assertSame(['lang:ru', 'lang:uz'], array_column($this->last('sendMessage')['reply_markup']['inline_keyboard'][0], 'callback_data'));
    }

    public function test_the_manager_pauses_stops_and_sends_more_of_their_own_cargo_only(): void
    {
        $ours = $this->operator();
        $this->linked($ours);
        $cargo = $this->cargo($ours);
        $cargo->forceFill(['sent_times' => 2])->save();
        $other = $this->cargo(OperationUser::query()->create(['name' => 'OTHER', 'name_normalized' => 'OTHER']), 'EGS2');
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->callback($this->api, $this->press('c:pause:' . $cargo->id));
        $this->assertSame(TelegramSenderBotPost::STATUS_PAUSED, $cargo->fresh()->status);
        $this->assertSame('c:resume:' . $cargo->id, $this->last('editMessageText')['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'the card drawn again in place');

        $dialog->callback($this->api, $this->press('c:stop:' . $cargo->id));
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $cargo->fresh()->status);

        $dialog->callback($this->api, $this->press('c:quick:' . $cargo->id));
        $cargo->refresh();
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $cargo->status, 'a stopped one is opened again');
        $this->assertSame(6, $cargo->times, '4 more on top of the 2 sent');
        $this->assertSame(60, $cargo->interval_minutes);
        $this->assertTrue($cargo->next_at->lte(now()));
        $this->assertNull($cargo->finished_at);

        $dialog->callback($this->api, $this->press('c:stop:' . $other->id));
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $other->fresh()->status);
        $this->assertSame('Этой рассылки уже нет.', $this->last('answerCallbackQuery')['text']);

        $dialog->callback($this->api, $this->press('c:delok:' . $cargo->id));
        $this->assertNull($cargo->fresh()->delete_asked_at, 'only the cargo buttons work here');
    }

    public function test_the_manager_turns_their_cargo_off_and_stops_it_all(): void
    {
        $ours = $this->operator();
        $person = $this->linked($ours);
        $one = $this->cargo($ours);
        $two = $this->cargo($ours, 'EGS3');
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->callback($this->api, $this->press('cg:auto:off'));
        $this->assertTrue($person->fresh()->cargo_off);
        $this->assertSame('cg:auto:on', collect($this->last('editMessageText')['reply_markup']['inline_keyboard'])->flatten(1)->last()['callback_data']);

        $dialog->callback($this->api, $this->press('cg:stopall'));
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $one->fresh()->status);
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $two->fresh()->status);
        $this->assertStringContainsString('2', $this->last('answerCallbackQuery')['text']);
    }

    public function test_ours_send_four_times_in_four_hours_in_one_press(): void
    {
        $this->group(-100, true);
        $this->linked($this->operator());
        $dialog = $this->app->make(SenderBotDialog::class);

        $dialog->message($this->api, $this->message('Toshkent - Moskva, tent 22 t', 5));

        $quick = $this->last('sendMessage')['reply_markup']['keyboard'][0][0]['text'];
        $this->assertSame('🔁 4× за 4 ч', $quick);

        $dialog->message($this->api, $this->message($quick, 6));

        $person = $this->person();
        $this->assertSame(SenderBotDialog::STEP_CONFIRM, $person->step);
        $this->assertSame(4, $person->draft['times']);
        $this->assertSame(60, $person->draft['interval']);
    }

    public function test_a_finished_cargo_is_brought_to_its_manager_and_one_paused_for_a_day_is_stopped(): void
    {
        $this->group(-100, true);
        $ours = $this->operator();
        $this->linked($ours);
        $cargo = $this->cargo($ours);
        $cargo->forceFill(['times' => 1])->save();
        $old = $this->cargo($ours, 'EGS9');
        $old->forceFill(['status' => TelegramSenderBotPost::STATUS_PAUSED, 'paused_at' => now()->subHours(25)])->save();

        $this->app->make(SenderBotDelivery::class)->dispatch($this->api, fn () => null);

        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $cargo->fresh()->status);
        $told = collect($this->sent)->where('method', 'sendMessage')->where('params.chat_id', self::PERSON)->last()['params'];
        $this->assertStringContainsString('EGS1', $told['text']);
        $this->assertSame('c:quick:' . $cargo->id, $told['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $old->fresh()->status);
    }

    /** One of ours, by the Telegram id of the person in these tests. */
    private function operator(): OperationUser
    {
        return OperationUser::query()->create(['name' => 'ALI VALIYEV', 'name_normalized' => 'ALI VALIYEV', 'telegram_id' => self::PERSON]);
    }

    /** The person let in and tied to our base. */
    private function linked(OperationUser $operator): TelegramSenderBotUser
    {
        $person = $this->approved();
        $person->forceFill(['operation_user_id' => $operator->id])->save();

        return $person;
    }

    /** A cargo request from the channel, of this person of our base, going 5 times an hour apart. */
    private function cargo(OperationUser $operator, string $ref = 'EGS1'): TelegramSenderBotPost
    {
        return TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => null,
            'source_chat_id' => -1001269019477,
            'source_message_id' => 10,
            'kind' => 'text',
            'text' => "{$ref}\nToshkent → Moskva\n📞 +998901234567\n{$operator->name}",
            'payload' => ['kind' => 'text', 'text' => "{$ref}\nToshkent → Moskva", 'entities' => []],
            'times' => 5,
            'interval_minutes' => 60,
            'next_at' => now(),
            'status' => TelegramSenderBotPost::STATUS_ACTIVE,
            'relay_ref' => $ref,
            'author_name' => $operator->name,
            'author_phone' => '+998901234567',
            'author_operation_user_id' => $operator->id,
        ]);
    }

    /** The panel's API wants a signed-in driver-check user. */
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

    /** What went into the groups (negative chat ids), copied or sent anew. */
    private function toGroups(): array
    {
        return collect($this->sent)
            ->whereIn('method', ['copyMessage', 'sendMessage', 'sendPhoto'])
            ->pluck('params.chat_id')
            ->filter(fn ($id) => $id < 0)
            ->values()
            ->all();
    }

    /** A piece of a text by Telegram's UTF-16 offsets. */
    private function cut(string $text, int $offset, int $length): string
    {
        return mb_convert_encoding(substr(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'), $offset * 2, $length * 2), 'UTF-8', 'UTF-16LE');
    }

    /** @var array<string, callable> answers of the fake by method; null from one falls through */
    private array $answers = [];

    private function webhook(array $update): void
    {
        static $id = 1000;

        $this->postJson('/api/telegram/sender-bot/webhook', ['update_id' => ++$id, ...$update], ['X-Telegram-Bot-Api-Secret-Token' => SenderBotService::SECRET])
            ->assertOk()
            ->assertJsonMissingPath('error');
    }

    /** A driver forwards the bot's message from a group. */
    private function forward(string $text, ?int $date = null): array
    {
        return [
            'message_id' => 60,
            'from' => ['id' => self::DRIVER, 'first_name' => 'Vali', 'language_code' => 'uz'],
            'chat' => ['id' => self::DRIVER, 'type' => 'private'],
            'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 555, 'is_bot' => true], 'date' => $date ?? now()->subDay()->timestamp],
            'text' => $text,
        ];
    }

    /** What the fake answers: set by fakeTelegram(), read by the one fake of setUp(). */
    private array $updates = [];

    /** @var callable|null */
    private $copy = null;

    private function fakeTelegram(array $updates = [], ?callable $copy = null): void
    {
        $this->sent = [];
        $this->updates = $updates;
        $this->copy = $copy;

        if ($this->faked) {
            return;
        }

        $this->faked = true;
        $copies = 0;

        Http::fake(function (Request $request) use (&$copies) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $params = $request->data();
            $this->sent[] = ['method' => $method, 'params' => $params];

            if (isset($this->answers[$method]) && ($answer = ($this->answers[$method])($params)) !== null) {
                return Http::response($answer);
            }

            return Http::response(match ($method) {
                'getUpdates' => ['ok' => true, 'result' => array_values(array_filter(
                    $this->updates,
                    fn (array $update) => $update['update_id'] >= (int) ($params['offset'] ?? 0),
                ))],
                'copyMessage' => $this->copy !== null ? ($this->copy)($params) : ['ok' => true, 'result' => ['message_id' => 100 + (++$copies)]],
                'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
                'getMe' => ['ok' => true, 'result' => ['id' => 555, 'is_bot' => true, 'first_name' => 'EGS', 'username' => 'egs_yuk_bot']],
                default => ['ok' => true, 'result' => true],
            });
        });
    }

    private bool $faked = false;

    /** The params of the last call of $method. */
    private function last(string $method): array
    {
        return collect($this->sent)->where('method', $method)->last()['params'] ?? [];
    }

    private function message(string $text, int $id = 1): array
    {
        return [
            'message_id' => $id,
            'from' => ['id' => self::PERSON, 'first_name' => 'Ali', 'username' => 'ali_uz'],
            'chat' => ['id' => self::PERSON, 'type' => 'private'],
            'text' => $text,
        ];
    }

    private function press(string $data, int $from = self::PERSON): array
    {
        return [
            'id' => 'q1',
            'from' => ['id' => $from, 'first_name' => 'X'],
            'data' => $data,
            'message' => ['message_id' => 9, 'chat' => ['id' => $from], 'text' => 'Запрос'],
        ];
    }

    private function person(): TelegramSenderBotUser
    {
        return TelegramSenderBotUser::query()->where('telegram_user_id', self::PERSON)->sole();
    }

    private function pending(): TelegramSenderBotUser
    {
        return TelegramSenderBotUser::query()->create([
            'telegram_user_id' => self::PERSON,
            'first_name' => 'Ali',
            'language' => 'ru',
            'status' => TelegramSenderBotUser::STATUS_PENDING,
            'requested_at' => now(),
        ]);
    }

    private function approved(): TelegramSenderBotUser
    {
        $person = $this->pending();
        $person->forceFill(['status' => TelegramSenderBotUser::STATUS_APPROVED])->save();

        return $person;
    }

    private function group(int $chatId, bool $on): TelegramSenderBotGroup
    {
        return TelegramSenderBotGroup::query()->create([
            'chat_id' => $chatId,
            'title' => 'Group ' . $chatId,
            'is_active' => $on,
            'bot_status' => 'administrator',
        ]);
    }

    private function makePost(TelegramSenderBotUser $person, int $times = 3, int $interval = 10): TelegramSenderBotPost
    {
        return TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => $person->id,
            'source_chat_id' => self::PERSON,
            'source_message_id' => 55,
            'text' => 'Нужны водители',
            'times' => $times,
            'interval_minutes' => $interval,
            'next_at' => now(),
            'status' => TelegramSenderBotPost::STATUS_ACTIVE,
        ]);
    }
}
