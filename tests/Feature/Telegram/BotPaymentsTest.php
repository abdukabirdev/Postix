<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\SecurityBot\SecurityBotAccess;
use App\Application\Telegram\SecurityBot\SecurityBotOnboarding;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotDialog;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApi;
use App\Exports\BotPaymentsExport;
use App\Models\Role;
use App\Models\Telegram\TelegramBotCard;
use App\Models\Telegram\TelegramBotOrder;
use App\Models\Telegram\TelegramBotSubscription;
use App\Models\Telegram\TelegramBotTransaction;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use App\Models\Telegram\TelegramSecurityBotUser;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Payment in the bots (the owner, 12-15): a 30-day subscription paid by a
 * Click or a Payme link. Click's Shop API (Prepare/Complete) and Payme's
 * Merchant API call our server straight; the sender bot and the profile
 * bot offer the links, let the payer in and shut them when the month is
 * over. Telegram is faked at the HTTP level.
 */
final class BotPaymentsTest extends TestCase
{
    private const SENDER_TOKEN = '123456789:AAccccccccccccccccccccccccccccccccc';

    private const SECURITY_TOKEN = '987654321:AAssssssssssssssssssssssssssssssssss';

    private const SECURITY_SECRET = 'HeA0T1fbwkshVp795JrpdLIdUZSlnQDp6NDscJ0mOjs';

    private const CLICK_SECRET = 'click-secret-key';

    private const PAYME_KEY = 'payme-cashier-key';

    private const ADMIN = 8028326577;

    private const PERSON = 7001;

    private const OWNER = 7101;

    private const CLIENT = 8002;

    private const PASSWORD = 'panel-secret';

    /** @var list<array{bot: string, method: string, params: array<string, mixed>}> */
    private array $sent = [];

    private BotApi $api;

    /** @var list<array{method: string, params: array<string, mixed>, auth: string|null, url: string}> */
    private array $paymeCalls = [];

    /** @var \Closure(string, array<string, mixed>): array<string, mixed> */
    private \Closure $paymeAnswer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '2026_10_05_100000_create_telegram_settings_table',
            '2026_11_17_100000_create_telegram_sender_bot_tables',
            '2026_11_17_200000_extend_telegram_sender_bot_tables',
            '2026_12_01_100000_add_control_to_telegram_sender_bot_users_table',
            '2026_12_01_120000_add_relay_to_telegram_sender_bot',
            '2026_12_02_120000_add_operators_to_telegram_sender_bot',
            '2026_12_10_120000_add_crm_check_to_telegram_sender_bot',
            '2026_12_11_100000_add_network_retries_to_telegram_sender_bot',
            '2026_12_02_180000_create_telegram_sender_bot_messages_table',
            '2026_12_04_120000_add_whole_dialog_to_telegram_sender_bot_messages',
            '2026_12_04_180000_add_chat_extras_to_telegram_sender_bot_messages',
            '2026_12_14_100000_create_telegram_security_bot_tables',
            '2026_12_14_120000_add_deletion_notices_to_telegram_security_bot',
            '2026_12_14_140000_add_owner_tools_to_telegram_security_bot',
            '2026_12_14_160000_create_telegram_security_bot_users_table',
            '2026_12_15_100000_create_telegram_bot_payment_tables',
            '2026_12_19_100000_create_telegram_bot_cards_table',
            '2026_12_19_120000_add_status_to_telegram_security_bot_users',
        ] as $migration) {
            (include database_path("migrations/{$migration}.php"))->up();
        }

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

        config(['services.telegram.security_bot_gap_ms' => 0, 'services.telegram.sender_bot_group_gap' => 0, 'services.telegram.sender_bot_pause' => 0]);

        $sender = $this->app->make(SenderBotSettings::class);
        $sender->saveToken(self::SENDER_TOKEN, ['id' => 900, 'username' => 'our_sender_bot', 'name' => 'Sender']);
        $sender->saveNotify((string) self::ADMIN, null, true);

        $this->app->make(SecurityBotSettings::class)->saveToken(self::SECURITY_TOKEN, ['id' => 600, 'username' => 'zanjeer_security_bot', 'name' => 'Zanjeer', 'business' => true]);

        /* The cashiers come from .env; the price and the switch from the panel. */
        config([
            'services.click' => ['service_id' => '111', 'merchant_id' => '222', 'merchant_user_id' => null, 'secret_key' => self::CLICK_SECRET],
            'services.payme' => ['merchant_id' => 'm-333', 'key' => self::PAYME_KEY, 'test' => false, 'test_key' => null],
        ]);

        $this->app->make(BotPaymentSettings::class)->save([
            'bots' => [
                'sender' => ['enabled' => true, 'price' => 50000, 'days' => 30],
                'security' => ['enabled' => true, 'price' => 30000, 'days' => 30],
            ],
        ]);

        $this->api = new BotApi(self::SENDER_TOKEN);
        $this->paymeAnswer = fn (string $method, array $params): array => $this->paymeOk($method, $params);

        Http::fake(function (Request $request) {
            /* Payme's Subscribe API: answered by $this->paymeAnswer (method, params) -> result or ['error' => ...]. */
            if (str_contains($request->url(), 'paycom.uz')) {
                $this->paymeCalls[] = ['method' => $request['method'], 'params' => $request['params'], 'auth' => $request->header('X-Auth')[0] ?? null, 'url' => $request->url()];
                $answer = ($this->paymeAnswer)($request['method'], $request['params']);

                return Http::response(isset($answer['error']) ? ['jsonrpc' => '2.0', 'id' => $request['id'], 'error' => $answer['error']] : ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $answer]);
            }

            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = basename($path);
            $this->sent[] = [
                'bot' => str_contains($path, self::SECURITY_TOKEN) ? 'security' : 'sender',
                'method' => $method,
                'params' => $request->data(),
            ];

            return Http::response(match ($method) {
                'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
                'getBusinessConnection' => ['ok' => true, 'result' => $this->connection('bc-x', 9999)],
                default => ['ok' => true, 'result' => true],
            });
        });
    }

    /* ======================================================== the sender bot */

    public function test_a_new_person_is_offered_the_subscription_with_a_click_and_a_payme_link(): void
    {
        $dialog = $this->app->make(SenderBotDialog::class);
        $dialog->message($this->api, $this->message('/start'));
        $this->sent = [];
        $dialog->callback($this->api, $this->press('lang:ru'));

        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $this->person()->status);
        $order = TelegramBotOrder::query()->sole();
        $this->assertSame(['sender', self::PERSON, 50000, 30, 'open'], [$order->bot, $order->telegram_user_id, $order->amount, $order->days, $order->status]);
        $this->assertSame(['Ali', 'ali_uz'], [$order->name, $order->username]);

        $offer = $this->to(self::PERSON)[0];
        $this->assertStringContainsString('30 дней за 50 000 сум', $offer['text']);
        [$click, $payme] = $this->links($offer);

        parse_str((string) parse_url($click, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://my.click.uz/services/pay?', $click);
        $this->assertSame(['service_id' => '111', 'merchant_id' => '222', 'amount' => '50000', 'transaction_param' => (string) $order->id, 'return_url' => 'https://t.me/our_sender_bot'], $query);

        $this->assertStringStartsWith('https://checkout.paycom.uz/', $payme);
        $this->assertSame(
            'm=m-333;ac.order_id=' . $order->id . ';a=5000000;l=ru;c=https://t.me/our_sender_bot',
            base64_decode(substr($payme, strlen('https://checkout.paycom.uz/'))),
        );

        /* The admin hears of it: waiting for the payment, a free pass on the button. */
        $admin = $this->to(self::ADMIN)[0];
        $this->assertStringContainsString('Ждёт оплаты', $admin['text']);
        $this->assertSame('✅ Пропустить бесплатно', $admin['reply_markup']['inline_keyboard'][0][0]['text']);

        /* Writing meanwhile: passed to the admin, the offer again - the same order. */
        $this->sent = [];
        $dialog->message($this->api, $this->message('salom'));
        $answer = collect($this->to(self::PERSON))->last();
        $this->assertStringContainsString('Передал ваше сообщение администратору', $answer['text']);
        $this->assertCount(2, $answer['reply_markup']['inline_keyboard']);
        $this->assertSame(1, TelegramBotOrder::query()->count());
    }

    public function test_click_prepare_and_complete_let_the_person_in_for_30_days(): void
    {
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);

        $prepare = $this->click($this->clickFields($order, action: 0))->assertOk()->json();
        $this->assertSame(0, $prepare['error']);
        $transaction = TelegramBotTransaction::query()->sole();
        $this->assertSame($transaction->id, $prepare['merchant_prepare_id']);
        $this->assertSame(TelegramBotTransaction::CREATED, $transaction->status);
        $this->assertSame(['5001', 50000, '9001'], [$transaction->provider_transaction_id, $transaction->amount, $transaction->click_paydoc_id]);

        $this->sent = [];
        $complete = $this->click($this->clickFields($order, action: 1, prepareId: $transaction->id))->assertOk()->json();
        $this->assertSame(0, $complete['error']);
        $this->assertSame($transaction->id, $complete['merchant_confirm_id']);

        $order->refresh();
        $this->assertSame([TelegramBotOrder::PAID, 'click', '5001'], [$order->status, $order->provider, $order->provider_transaction_id]);
        $this->assertSame(TelegramBotTransaction::DONE, $transaction->fresh()->status);
        $until = $this->subscription('sender', self::PERSON)->paid_until;
        $this->assertTrue($until->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));

        /* The bill reads by itself: who, the days it gave. */
        $this->assertSame(['Ali', null], [$order->name, $order->username]);
        $this->assertTrue($order->paid_from->between(now()->subMinute(), now()->addMinute()));
        $this->assertTrue($order->paid_until->equalTo($until));
        $this->assertSame('Ali', $this->subscription('sender', self::PERSON)->name);
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $this->person()->status);

        /* Told: paid, until when, the menu with «💳 Подписка»; the admin told too. */
        $told = $this->to(self::PERSON)[0];
        $this->assertStringContainsString('Оплата получена — 50 000 сум', $told['text']);
        $this->assertStringContainsString($until->format('d.m.Y'), $told['text']);
        $this->assertContains('💳 Подписка', collect($told['reply_markup']['keyboard'])->flatten(1)->pluck('text')->all());
        $this->assertStringContainsString('💳 Оплата: 50 000 сум (Click)', $this->to(self::ADMIN)[0]['text']);

        /* Click asking Complete again: already paid. */
        $this->assertSame(-4, $this->click($this->clickFields($order, action: 1, prepareId: $transaction->id))->json('error'));

        /* Paying ahead: the days go on top of what is left. */
        $next = $this->payments()->order('sender', self::PERSON);
        $this->assertNotSame($order->id, $next->id);
        $this->click($this->clickFields($next, action: 0, clickId: 5002));
        $this->click($this->clickFields($next, action: 1, clickId: 5002, prepareId: TelegramBotTransaction::query()->latest('id')->value('id')));
        $this->assertTrue($this->subscription('sender', self::PERSON)->paid_until->between($until->copy()->addDays(30)->subMinute(), $until->copy()->addDays(30)->addMinute()));
    }

    public function test_click_refuses_a_wrong_signature_amount_order_and_a_failed_payment(): void
    {
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);

        $this->assertSame(-1, $this->click([...$this->clickFields($order, action: 0), 'sign_string' => md5('nope')])->json('error'));
        $this->assertSame(-2, $this->click($this->clickFields($order, action: 0, amount: '1000.00'))->json('error'));
        $this->assertSame(-5, $this->click($this->clickFields($order, action: 0, orderId: '99999'))->json('error'));
        $this->assertSame(-8, $this->click(['action' => 0])->json('error'));

        /* Click says its payment failed: the try is cancelled, the order stays open, the person waits. */
        $this->assertSame(0, $this->click($this->clickFields($order, action: 0))->json('error'));
        $transaction = TelegramBotTransaction::query()->sole();
        $failed = $this->click([...$this->clickFields($order, action: 1, prepareId: $transaction->id, error: -5017)])->json();
        $this->assertSame(-9, $failed['error']);
        $this->assertSame(TelegramBotTransaction::CANCELLED, $transaction->fresh()->status);
        $this->assertSame([-5017, 'Failed'], [$transaction->fresh()->error_code, $transaction->fresh()->error_note]);
        $this->assertSame(TelegramBotOrder::OPEN, $order->fresh()->status);
        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $this->person()->status);
        $this->assertNull($this->subscription('sender', self::PERSON));

        /* Turned away by the admin: cannot pay. */
        $this->person()->forceFill(['status' => TelegramSenderBotUser::STATUS_REJECTED])->save();
        $this->assertSame(-5, $this->click($this->clickFields($order, action: 0, clickId: 5009))->json('error'));
    }

    public function test_payme_goes_through_a_payment_and_a_refund(): void
    {
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);
        $account = ['order_id' => (string) $order->id];

        $this->assertSame(-32504, $this->payme('CheckPerformTransaction', ['amount' => 5000000, 'account' => $account], key: 'wrong')->json('error.code'));
        $this->assertSame(-31001, $this->payme('CheckPerformTransaction', ['amount' => 100, 'account' => $account])->json('error.code'));
        $missing = $this->payme('CheckPerformTransaction', ['amount' => 5000000, 'account' => ['order_id' => '777777']])->json('error');
        $this->assertSame([-31050, 'order_id'], [$missing['code'], $missing['data']]);
        $this->assertSame('Заказ не найден', $missing['message']['ru']);
        $this->assertTrue($this->payme('CheckPerformTransaction', ['amount' => 5000000, 'account' => $account])->json('result.allow'));

        $time = now()->getTimestampMs();
        $created = $this->payme('CreateTransaction', ['id' => 'pm-1', 'time' => $time, 'amount' => 5000000, 'account' => $account])->json('result');
        $this->assertSame(1, $created['state']);
        $this->assertSame($created, $this->payme('CreateTransaction', ['id' => 'pm-1', 'time' => $time, 'amount' => 5000000, 'account' => $account])->json('result'));
        $this->assertSame(-31053, $this->payme('CreateTransaction', ['id' => 'pm-2', 'time' => $time, 'amount' => 5000000, 'account' => $account])->json('error.code'));

        $this->sent = [];
        $performed = $this->payme('PerformTransaction', ['id' => 'pm-1'])->json('result');
        $this->assertSame([2, $created['transaction']], [$performed['state'], $performed['transaction']]);
        $this->assertSame($performed, $this->payme('PerformTransaction', ['id' => 'pm-1'])->json('result'));
        $this->assertSame([TelegramBotOrder::PAID, 'payme'], [$order->fresh()->status, $order->fresh()->provider]);
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $this->person()->status);
        $this->assertStringContainsString('💳 Оплата: 50 000 сум (Payme)', $this->to(self::ADMIN)[0]['text']);

        $check = $this->payme('CheckTransaction', ['id' => 'pm-1'])->json('result');
        $this->assertSame([2, 0, null], [$check['state'], $check['cancel_time'], $check['reason']]);

        $statement = $this->payme('GetStatement', ['from' => $time - 1000, 'to' => $time + 1000])->json('result.transactions');
        $this->assertCount(1, $statement);
        $this->assertSame(['pm-1', 5000000, $account, 2], [$statement[0]['id'], $statement[0]['amount'], $statement[0]['account'], $statement[0]['state']]);

        /* Payme takes it back: the days come off, nothing left - shut and told. */
        $this->sent = [];
        $cancelled = $this->payme('CancelTransaction', ['id' => 'pm-1', 'reason' => 5])->json('result');
        $this->assertSame(-2, $cancelled['state']);
        $this->assertSame(TelegramBotOrder::REFUNDED, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->refunded_at);
        $this->assertSame([TelegramBotTransaction::REFUNDED, 5], [TelegramBotTransaction::query()->sole()->status, TelegramBotTransaction::query()->sole()->cancel_reason]);
        $this->assertFalse($this->subscription('sender', self::PERSON)->active());
        $this->assertSame(TelegramSenderBotUser::STATUS_EXPIRED, $this->person()->status);
        $this->assertStringContainsString('возвращён, подписка закрыта', $this->to(self::PERSON)[0]['text']);
        $this->assertSame(-2, $this->payme('CheckTransaction', ['id' => 'pm-1'])->json('result.state'));

        $this->assertSame(-32601, $this->payme('Nope', [])->json('error.code'));

        /* The key is in .env: Payme may not change it, the old one goes on. */
        $this->assertSame(-32400, $this->payme('ChangePassword', ['password' => 'new-key'])->json('error.code'));
        $this->assertSame(-31003, $this->payme('CheckTransaction', ['id' => 'pm-none'])->json('error.code'));
        $this->assertSame(-31003, $this->payme('PerformTransaction', ['id' => 'pm-none'])->json('error.code'));
    }

    public function test_payme_cancels_a_transaction_left_past_its_12_hours(): void
    {
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);
        $account = ['order_id' => (string) $order->id];

        $this->payme('CreateTransaction', ['id' => 'pm-old', 'time' => now()->getTimestampMs(), 'amount' => 5000000, 'account' => $account]);

        $this->travel(13)->hours();

        $this->assertSame(-31008, $this->payme('PerformTransaction', ['id' => 'pm-old'])->json('error.code'));
        $check = $this->payme('CheckTransaction', ['id' => 'pm-old'])->json('result');
        $this->assertSame([-1, 4], [$check['state'], $check['reason']]);
        $this->assertSame(TelegramSenderBotUser::STATUS_PENDING, $this->person()->status);

        /* A new try of the same order goes. */
        $this->assertSame(1, $this->payme('CreateTransaction', ['id' => 'pm-new', 'time' => now()->getTimestampMs(), 'amount' => 5000000, 'account' => $account])->json('result.state'));
    }

    public function test_the_sweep_reminds_before_the_end_and_shuts_after_it_the_free_ones_stay(): void
    {
        $paying = $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));
        TelegramBotSubscription::query()->update(['paid_until' => now()->addDays(2)]);

        $free = TelegramSenderBotUser::query()->create(['telegram_user_id' => 7002, 'language' => 'ru', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);

        $this->sent = [];
        $this->assertSame(1, $this->payments()->sweep());
        $reminder = $this->to(self::PERSON)[0];
        $this->assertStringContainsString('Подписка закончится', $reminder['text']);
        $this->assertCount(2, $reminder['reply_markup']['inline_keyboard']);
        $this->assertSame(0, $this->payments()->sweep());

        $this->travel(3)->days();
        $this->sent = [];
        $this->assertSame(1, $this->payments()->sweep());
        $this->assertSame(TelegramSenderBotUser::STATUS_EXPIRED, $paying->fresh()->status);
        $this->assertStringContainsString('Подписка закончилась', $this->to(self::PERSON)[0]['text']);
        $this->assertSame(0, $this->payments()->sweep());
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $free->fresh()->status);

        /* Writing after the end: the offer again, no post. */
        $this->sent = [];
        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));
        $this->assertStringContainsString('Подписка закончилась', collect($this->to(self::PERSON))->last()['text']);

        /* The admin lets them in for free from the panel: approved, the subscription forgotten. */
        $this->signIn();
        $this->postJson(route('api.telegram.sender-bot.users.decide', $paying->id), ['verdict' => 'approve'])->assertOk();
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $paying->fresh()->status);
        $this->assertNull($this->subscription('sender', self::PERSON));
    }

    public function test_a_month_over_is_shut_when_the_person_writes_before_the_sweep(): void
    {
        $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));
        $this->travel(31)->days();

        $this->sent = [];
        $this->app->make(SenderBotDialog::class)->message($this->api, $this->message('✉️ Отправить сообщение'));

        $this->assertSame(TelegramSenderBotUser::STATUS_EXPIRED, $this->person()->status);
        $this->assertCount(1, $this->to(self::PERSON));
        $this->assertSame(0, $this->payments()->sweep());
    }

    public function test_with_the_payment_off_the_request_goes_to_the_admin_as_before(): void
    {
        $this->app->make(BotPaymentSettings::class)->save(['bots' => ['sender' => ['enabled' => false]]]);

        $dialog = $this->app->make(SenderBotDialog::class);
        $dialog->message($this->api, $this->message('/start'));
        $this->sent = [];
        $dialog->callback($this->api, $this->press('lang:ru'));

        $this->assertStringContainsString('Запрос на доступ отправлен', $this->to(self::PERSON)[0]['text']);
        $this->assertSame('✅ Разрешить', $this->to(self::ADMIN)[0]['reply_markup']['inline_keyboard'][0][0]['text']);
        $this->assertSame(0, TelegramBotOrder::query()->count());
    }

    /* ======================================================== the profile bot */

    public function test_the_profile_bot_offers_the_subscription_and_a_payment_lets_it_work_for_a_month(): void
    {
        TelegramSecurityBotUser::query()->create(['user_id' => self::OWNER, 'agreed_at' => now(), 'agreed_version' => SecurityBotOnboarding::TERMS_VERSION, 'language' => 'ru']);

        $this->securityWebhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);
        $profile = TelegramSecurityBotConnection::query()->where('connection_id', 'bc-1')->sole();
        $this->assertSame(SecurityBotAccess::PENDING, $profile->access);

        $offer = $this->to(self::OWNER, 'security')[0];
        $this->assertStringContainsString('30 дней за <b>30 000 сум</b>', $offer['text']);
        $this->assertCount(2, $offer['reply_markup']['inline_keyboard']);
        $admin = $this->to(self::ADMIN, 'security')[0];
        $this->assertStringContainsString('Ждёт оплаты', $admin['text']);
        $this->assertSame('✅ Пропустить бесплатно', $admin['reply_markup']['inline_keyboard'][0][0]['text']);

        /* Their chats are not kept before the payment. */
        $this->securityWebhook(['update_id' => 2, 'business_message' => $this->businessMessage('Salom', 1)])->assertJson(['skipped' => true]);

        /* Paid by Payme: in, told, greeted; the admin told. */
        $order = TelegramBotOrder::query()->where('bot', 'security')->sole();
        $account = ['order_id' => (string) $order->id];
        $this->payme('CreateTransaction', ['id' => 'pm-s', 'time' => now()->getTimestampMs(), 'amount' => 3000000, 'account' => $account]);
        $this->sent = [];
        $this->payme('PerformTransaction', ['id' => 'pm-s'])->assertJsonPath('result.state', 2);

        $this->assertSame(SecurityBotAccess::PAID, $profile->fresh()->access);
        $told = $this->to(self::OWNER, 'security')[0]['text'];
        $this->assertStringContainsString('Оплата получена', $told);
        $this->assertStringContainsString('Zanjeer Security подключён', $told);
        $this->assertStringContainsString('Оплата Zanjeer Security', $this->to(self::ADMIN, 'security')[0]['text']);

        $this->securityWebhook(['update_id' => 3, 'business_message' => $this->businessMessage('Salom', 2)])->assertJsonMissingPath('skipped');
        $this->assertSame(1, TelegramSecurityBotUpdate::query()->where('type', TelegramSecurityBotUpdate::BUSINESS_MESSAGE)->count());

        /* A month later: chats left, then the sweep shuts it and tells once. */
        $this->travel(31)->days();
        $this->securityWebhook(['update_id' => 4, 'business_message' => $this->businessMessage('Hey', 3)])->assertJson(['skipped' => true]);
        $this->assertSame(SecurityBotAccess::EXPIRED, $profile->fresh()->access);

        $this->sent = [];
        $this->assertSame(1, $this->payments()->sweep());
        $this->assertStringContainsString('Подписка Zanjeer Security закончилась', $this->to(self::OWNER, 'security')[0]['text']);
        $this->assertSame(0, $this->payments()->sweep());

        /* Let in for free from the panel: allowed, nothing paid counts any more. */
        $this->signIn();
        $this->postJson(route('api.telegram.security-bot.profiles.access', $profile->id), ['allow' => true])->assertOk();
        $this->assertSame(SecurityBotAccess::ALLOWED, $profile->fresh()->access);
        $this->assertNull($this->subscription('security', self::OWNER));
        $this->getJson(route('api.telegram.security-bot.profiles'))->assertOk()->assertJsonFragment(['connection_id' => 'bc-1', 'access' => 'allowed', 'paid_until' => null]);
    }

    public function test_an_operator_of_the_base_never_pays_for_the_profile_bot(): void
    {
        \DB::table('operation_users')->insert(['name' => 'Ours', 'telegram_id' => self::OWNER, 'created_at' => now(), 'updated_at' => now()]);
        TelegramSecurityBotUser::query()->create(['user_id' => self::OWNER, 'agreed_at' => now(), 'agreed_version' => SecurityBotOnboarding::TERMS_VERSION]);

        $this->securityWebhook(['update_id' => 1, 'business_connection' => $this->connection('bc-1', self::OWNER)]);

        $this->assertSame(SecurityBotAccess::OPERATOR, TelegramSecurityBotConnection::query()->sole()->access);
        $this->assertSame(0, TelegramBotOrder::query()->count());
        $this->assertStringContainsString('Zanjeer Security подключён', $this->to(self::OWNER, 'security')[0]['text']);
    }

    /* ======================================================== the panel, the report */

    public function test_the_panel_shows_the_cashiers_of_env_without_the_keys_and_saves_the_price(): void
    {
        $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));
        $this->signIn();

        $shown = $this->getJson(route('api.telegram.bot-payments', ['bot' => 'sender']))->assertOk();
        $this->assertStringNotContainsString(self::CLICK_SECRET, $shown->getContent());
        $this->assertStringNotContainsString(self::PAYME_KEY, $shown->getContent());
        $shown->assertJsonPath('settings.click.secret_key', '••••-key')
            ->assertJsonPath('settings.bots.sender.ready', true)
            ->assertJsonPath('numbers.paid_today', 50000)
            ->assertJsonPath('numbers.active', 1)
            ->assertJsonPath('subscriptions.0.user_id', self::PERSON)
            ->assertJsonPath('subscriptions.0.name', 'Ali');

        /* The price changes; keys sent by the panel change nothing (.env only). */
        $change = [
            'bots' => ['sender' => ['enabled' => true, 'price' => 60000, 'days' => 30]],
            'click' => ['secret_key' => 'typed-in-panel'],
            'fiscal' => ['code' => '10305008003000000', 'package_code' => null],
        ];

        /* A new price only with the password (ActionPassword): asked, then wrong, nothing changed. */
        $this->patchJson(route('api.telegram.bot-payments.update'), $change)->assertStatus(423)->assertJsonPath('password_required', true);
        $this->patchJson(route('api.telegram.bot-payments.update'), [...$change, 'password' => 'wrong'])->assertStatus(423)->assertJsonPath('wrong', true);
        $this->assertSame(50000, $this->app->make(BotPaymentSettings::class)->bot('sender')['price']);

        $this->patchJson(route('api.telegram.bot-payments.update'), [...$change, 'password' => self::PASSWORD])->assertOk()->assertJsonPath('message', __('driver_check.bot_payments.messages.saved'));
        $settings = $this->app->make(BotPaymentSettings::class);
        $this->assertSame(self::CLICK_SECRET, $settings->current()['click']['secret_key']);
        $this->assertSame(60000, $settings->bot('sender')['price']);
        $this->assertSame('10305008003000000', $settings->current()['fiscal']['code']);
        $this->assertArrayNotHasKey('click', \App\Models\Telegram\TelegramSetting::get(BotPaymentSettings::KEY));

        /* .env without the cashiers: saving says it will not work. */
        config(['services.click.secret_key' => null, 'services.payme.key' => null]);
        $this->patchJson(route('api.telegram.bot-payments.update'), ['remind_days' => 2])
            ->assertOk()
            ->assertJsonPath('message', __('driver_check.bot_payments.messages.saved_not_ready'))
            ->assertJsonPath('settings.click.ready', false)
            ->assertJsonPath('settings.click.secret_key', null);
        $this->assertFalse($settings->ready('sender'));

        $this->getJson(route('api.telegram.bot-payments.orders', ['bot' => 'sender']))
            ->assertOk()
            ->assertJsonPath('orders.0.status', 'paid')
            ->assertJsonPath('orders.0.provider', 'click')
            ->assertJsonPath('orders.0.tries.0.status', 'done')
            ->assertJsonPath('orders.0.provider_transaction_id', '5001');

        $this->getJson(route('api.telegram.sender-bot.users'))->assertOk()->assertJsonPath('users.0.paid_until', fn ($v) => is_string($v));
    }

    public function test_the_report_shows_the_payments_to_the_token_only_without_the_keys(): void
    {
        config(['services.telegram.report_token' => str_repeat('r', 40)]);
        $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));

        $this->getJson('/api/telegram/report/payments')->assertNotFound();

        $report = $this->getJson('/api/telegram/report/payments', ['Authorization' => 'Bearer ' . str_repeat('r', 40)])->assertOk();
        $this->assertStringNotContainsString(self::CLICK_SECRET, $report->getContent());
        $report->assertJsonPath('orders.0.status', 'paid')
            ->assertJsonPath('orders.0.transactions.0.provider', 'click')
            ->assertJsonPath('paid.today.sender.amount', 50000);
    }

    public function test_each_bot_pays_into_its_own_click_cashier_and_payme_is_one_for_both(): void
    {
        /* The sender bot has its own Click; the profile bot has none - the shared one. Payme: one for both. */
        config(['services.click.bots' => ['sender' => ['service_id' => '444', 'merchant_id' => '555', 'merchant_user_id' => null, 'secret_key' => 'sender-click-secret']]]);
        $settings = $this->app->make(BotPaymentSettings::class);
        $this->assertSame(['444', true], [$settings->click('sender')['service_id'], $settings->click('sender')['own']]);
        $this->assertSame(['111', false], [$settings->click('security')['service_id'], $settings->click('security')['own']]);

        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);

        /* The Click link goes to the bot's own cashier, the Payme one to the one Payme. */
        $links = $this->payments()->links($order, 'ru');
        parse_str((string) parse_url($links['click'], PHP_URL_QUERY), $query);
        $this->assertSame(['444', '555'], [$query['service_id'], $query['merchant_id']]);
        $this->assertStringStartsWith('m=m-333;', base64_decode(substr($links['payme'], strlen('https://checkout.paycom.uz/'))));

        /* The shared Click (now the profile bot's only) does not see the sender bot's bill. */
        $this->assertSame(-5, $this->click($this->clickFields($order, action: 0))->json('error'));

        /* A cashier nobody has, or the right one with another's secret: refused. */
        $this->assertSame(-8, $this->click($this->clickFields($order, action: 0, serviceId: '999', secret: 'sender-click-secret'))->json('error'));
        $this->assertSame(-1, $this->click($this->clickFields($order, action: 0, serviceId: '444'))->json('error'));

        /* Its own Click lets it through. */
        $this->assertSame(0, $this->click($this->clickFields($order, action: 0, serviceId: '444', secret: 'sender-click-secret'))->json('error'));
        $prepareId = TelegramBotTransaction::query()->sole()->id;
        $this->assertSame(0, $this->click($this->clickFields($order, action: 1, prepareId: $prepareId, serviceId: '444', secret: 'sender-click-secret'))->json('error'));
        $this->assertSame(TelegramBotOrder::PAID, $order->fresh()->status);

        /* Payme, one for both, sees the sender bot's bill as before. */
        $next = $this->payments()->order('sender', self::PERSON);
        $this->assertTrue($this->payme('CheckPerformTransaction', ['amount' => 5000000, 'account' => ['order_id' => (string) $next->id]])->json('result.allow'));

        /* The panel shows each bot its own Click, the keys masked. */
        $this->signIn();
        $shown = $this->getJson(route('api.telegram.bot-payments', ['bot' => 'sender']))->assertOk();
        $this->assertStringNotContainsString('sender-click-secret', $shown->getContent());
        $shown->assertJsonPath('settings.bots.sender.click.own', true)
            ->assertJsonPath('settings.bots.sender.click.service_id', '444')
            ->assertJsonPath('settings.bots.sender.click.secret_key', '••••cret')
            ->assertJsonPath('settings.bots.security.click.own', false)
            ->assertJsonPath('settings.payme.merchant_id', 'm-333');
    }

    public function test_payme_gets_the_same_times_back_to_the_millisecond(): void
    {
        /* A moment between two milliseconds: rounded once and cut once, the numbers would differ. */
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00.123600'));
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);
        $account = ['order_id' => (string) $order->id];
        $paymeTime = 1765861199555;

        $created = $this->payme('CreateTransaction', ['id' => 'pm-ms', 'time' => $paymeTime, 'amount' => 5000000, 'account' => $account])->json('result');
        $this->assertSame(Carbon::parse('2026-12-16 10:00:00.123')->getTimestampMs(), $created['create_time']);
        $this->assertSame($created['create_time'], $this->payme('CheckTransaction', ['id' => 'pm-ms'])->json('result.create_time'));
        $this->assertSame($created, $this->payme('CreateTransaction', ['id' => 'pm-ms', 'time' => $paymeTime, 'amount' => 5000000, 'account' => $account])->json('result'));

        /* Kept by eye: a date to the millisecond, the amount in sum. */
        $row = TelegramBotTransaction::query()->sole();
        $this->assertSame('2026-12-16 10:00:00.123', $row->create_time->format('Y-m-d H:i:s.v'));
        $this->assertSame(50000, $row->amount);
        $this->assertSame($paymeTime, $row->provider_time->getTimestampMs());

        $this->travelTo(Carbon::parse('2026-12-16 10:00:05.987900'));
        $performed = $this->payme('PerformTransaction', ['id' => 'pm-ms'])->json('result');
        $this->assertSame(Carbon::parse('2026-12-16 10:00:05.987')->getTimestampMs(), $performed['perform_time']);
        $this->assertSame($performed['perform_time'], $this->payme('CheckTransaction', ['id' => 'pm-ms'])->json('result.perform_time'));

        /* The statement: the bounds to the millisecond, Payme's own time and amount in tiyin. */
        $statement = $this->payme('GetStatement', ['from' => $paymeTime, 'to' => $paymeTime])->json('result.transactions');
        $this->assertCount(1, $statement);
        $this->assertSame([$paymeTime, 5000000, $created['create_time'], $performed['perform_time']], [$statement[0]['time'], $statement[0]['amount'], $statement[0]['create_time'], $statement[0]['perform_time']]);
        $this->assertSame([], $this->payme('GetStatement', ['from' => $paymeTime + 1, 'to' => $paymeTime + 1000])->json('result.transactions'));
    }

    public function test_a_bill_paid_twice_gives_both_and_one_refund_keeps_it_paid(): void
    {
        $this->pending();
        $order = $this->payments()->order('sender', self::PERSON);
        $account = ['order_id' => (string) $order->id];

        /* Payme started, Click paid meanwhile, then Payme took the money too: both count. */
        $this->payme('CreateTransaction', ['id' => 'pm-2x', 'time' => now()->getTimestampMs(), 'amount' => 5000000, 'account' => $account]);
        $this->payViaClick($order);
        $once = $this->subscription('sender', self::PERSON)->paid_until->copy();
        $this->payme('PerformTransaction', ['id' => 'pm-2x'])->assertJsonPath('result.state', 2);

        $this->assertTrue($this->subscription('sender', self::PERSON)->paid_until->equalTo($once->copy()->addDays(30)));
        $this->assertSame([TelegramBotOrder::PAID, 'payme', 'pm-2x'], [$order->fresh()->status, $order->fresh()->provider, $order->fresh()->provider_transaction_id]);

        /* Payme gives its money back: the Click payment stands, the bill stays paid by it. */
        $this->payme('CancelTransaction', ['id' => 'pm-2x', 'reason' => 5])->assertJsonPath('result.state', -2);

        $this->assertSame([TelegramBotOrder::PAID, 'click', '5001', null], [$order->fresh()->status, $order->fresh()->provider, $order->fresh()->provider_transaction_id, $order->fresh()->refunded_at]);
        $this->assertTrue($this->subscription('sender', self::PERSON)->paid_until->equalTo($once));
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $this->person()->status);
    }

    public function test_the_panel_downloads_the_payments_as_an_excel_workbook(): void
    {
        $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));
        $this->payments()->order('security', self::OWNER);
        $this->signIn();

        $day = now()->format('Y-m-d');

        /* The real file. */
        $file = $this->get(route('api.telegram.bot-payments.export', ['bot' => 'sender', 'from' => $day, 'to' => $day]))->assertOk();
        $this->assertStringContainsString("payments-sender-{$day}-{$day}.xlsx", (string) $file->headers->get('content-disposition'));

        /* What is in it. */
        Excel::fake();
        $this->get(route('api.telegram.bot-payments.export', ['bot' => 'sender', 'from' => $day, 'to' => $day]))->assertOk();

        Excel::assertDownloaded("payments-sender-{$day}-{$day}.xlsx", function (BotPaymentsExport $export): bool {
            [$paid, $orders, $tries, $subscriptions] = $export->sheets();
            $t = static fn (string $key): string => __('driver_check.bot_payments.' . $key);

            $this->assertSame($t('export.sheets.paid'), $paid->title());
            $this->assertSame([$t('export.cols.order'), $t('export.cols.paid_at'), $t('export.cols.bot'), $t('export.cols.telegram_id')], array_slice($paid->headings(), 0, 4));
            $row = $paid->array()[0];
            $this->assertSame([self::PERSON, 'Ali', 50000, 30, 'Click', '5001', $t('orders.statuses.paid')], [$row[3], $row[4], $row[6], $row[7], $row[8], $row[9], $row[12]]);
            $this->assertIsFloat($row[1]);

            /* Only this bot's bills. */
            $this->assertCount(1, $orders->array());
            $this->assertSame(['Click', '5001', $t('orders.states.done'), 50000], array_slice($tries->array()[0], 2, 4));
            $this->assertSame([self::PERSON, 'Ali', $t('export.yes'), 1, 50000], [$subscriptions->array()[0][0], $subscriptions->array()[0][1], $subscriptions->array()[0][4], $subscriptions->array()[0][5], $subscriptions->array()[0][6]]);

            return true;
        });

        $this->get(route('api.telegram.bot-payments.export', ['bot' => 'nope']))->assertNotFound();
    }

    /* ======================================================== the kept card (Payme's Subscribe API) */

    public function test_the_card_button_opens_a_page_that_keeps_the_card_and_takes_the_month(): void
    {
        $this->subscribeCashier();
        $person = $this->pending();

        $rows = $this->payments()->buttons('sender', self::PERSON, 'ru', 'https://t.me/our_sender_bot');
        $this->assertCount(3, $rows);
        $this->assertSame('🔁 Привязать карту (Payme, автооплата)', $rows[2][0]['text']);
        $page = $rows[2][0]['url'];

        $this->get($page)->assertOk()->assertSee('Автооплата подписки')->assertSee('Получить SMS-код');
        $this->get(route('telegram.card', ['bot' => 'sender', 'user' => self::PERSON, 'l' => 'ru']))->assertForbidden();

        $start = $this->postJson($this->signed('telegram.card.start'), ['number' => '8600 0691 9540 6311', 'expire' => '03/99'])->assertOk()->json();
        $this->assertSame(['ok' => true, 'token' => 'tok-1', 'phone' => '99890*****31', 'wait' => 60000], $start);

        $this->sent = [];
        $done = $this->postJson($this->signed('telegram.card.confirm'), ['token' => 'tok-1', 'code' => '666666'])->assertOk()->json();
        $this->assertTrue($done['ok']);
        $this->assertTrue($done['charged']);
        $this->assertSame('6311', $done['card']);
        $this->assertSame(now()->addDays(30)->format('d.m.Y'), $done['until']);

        /* The calls, as Payme wants them: the card ones with the id only, the rest with id:key. */
        $this->assertSame(
            ['cards.create', 'cards.get_verify_code', 'cards.verify', 'cards.check', 'receipts.create', 'receipts.pay'],
            array_column($this->paymeCalls, 'method'),
        );
        $this->assertSame(['sub-id', 'sub-id', 'sub-id', 'sub-id:sub-key'], array_column(array_slice($this->paymeCalls, 0, 4), 'auth'));
        $this->assertSame('https://checkout.paycom.uz/api', $this->paymeCalls[0]['url']);
        $this->assertSame(['number' => '8600069195406311', 'expire' => '0399'], $this->paymeCalls[0]['params']['card']);
        $order = TelegramBotOrder::query()->sole();
        $this->assertSame(['amount' => 5000000, 'account' => ['order_id' => (string) $order->id]], $this->paymeCalls[4]['params']);
        $this->assertSame(['id' => 'rc-1', 'token' => 'tok-1'], $this->paymeCalls[5]['params']);

        $order->refresh();
        $this->assertSame([TelegramBotOrder::PAID, 'paymesub', 'rc-1'], [$order->status, $order->provider, $order->provider_transaction_id]);
        $this->assertSame(TelegramSenderBotUser::STATUS_APPROVED, $person->fresh()->status);
        $this->assertStringContainsString('Оплата получена', $this->to(self::PERSON)[0]['text']);

        /* Only Payme's token is kept, encrypted. */
        $card = TelegramBotCard::query()->sole();
        $this->assertSame(['tok-1', '860006******6311', '03/99', true], [$card->token, $card->number, $card->expire, $card->is_active]);
        $this->assertNotSame('tok-1', \Illuminate\Support\Facades\DB::table('telegram_bot_cards')->value('token'));

        /* The button shows the card now; the page offers to remove it - Payme forgets it too. */
        $this->assertSame('🔁 Карта •••• 6311 — автооплата', $this->payments()->buttons('sender', self::PERSON, 'ru')[2][0]['text']);
        $this->get($page)->assertOk()->assertSee('860006******6311')->assertSee('Отвязать карту');
        $this->postJson($this->signed('telegram.card.remove'))->assertOk()->assertJson(['ok' => true]);
        $this->assertFalse($card->fresh()->is_active);
        $this->assertSame('cards.remove', collect($this->paymeCalls)->last()['method']);
        $this->assertSame('🔁 Привязать карту (Payme, автооплата)', $this->payments()->buttons('sender', self::PERSON, 'ru')[2][0]['text']);
    }

    public function test_a_wrong_code_or_card_is_said_and_nothing_is_kept(): void
    {
        $this->subscribeCashier();
        $this->pending();
        $this->paymeAnswer = fn (string $method, array $params): array => $method === 'cards.verify'
            ? ['error' => ['code' => -31103, 'message' => ['ru' => 'Неверный код', 'uz' => "Kod noto'g'ri"]]]
            : $this->paymeOk($method, $params);

        $this->postJson($this->signed('telegram.card.start'), ['number' => '8600', 'expire' => '0399'])->assertJson(['ok' => false, 'error' => 'card']);
        $this->postJson($this->signed('telegram.card.confirm'), ['token' => 'tok-1', 'code' => '1'])->assertJson(['ok' => false, 'error' => 'said', 'message' => 'Неверный код']);

        $this->assertSame(0, TelegramBotCard::query()->count());
        $this->assertSame(0, TelegramBotTransaction::query()->count());
    }

    public function test_the_sweep_takes_the_month_from_the_card_a_day_ahead_and_tells_after_three_failed_tries(): void
    {
        $this->subscribeCashier();
        $person = $this->pending();
        $this->payViaClick($this->payments()->order('sender', self::PERSON));
        $this->postJson($this->signed('telegram.card.start'), ['number' => '8600069195406311', 'expire' => '0399'])->assertJson(['ok' => true]);
        $this->postJson($this->signed('telegram.card.confirm'), ['token' => 'tok-1', 'code' => '666666'])->assertJson(['ok' => true, 'charged' => false]);
        $this->assertSame(['cards.create', 'cards.get_verify_code', 'cards.verify', 'cards.check'], array_column($this->paymeCalls, 'method'));

        /* Two days left: no "pay before the end" for a kept card, nothing taken yet. */
        TelegramBotSubscription::query()->update(['paid_until' => now()->addDays(2)]);
        $this->sent = [];
        $this->payments()->sweep();
        $this->assertSame([], $this->to(self::PERSON));
        $this->assertSame(1, TelegramBotOrder::query()->where('status', 'paid')->count());

        /* A day left: taken, 30 days on top. */
        $end = now()->addHours(20)->startOfSecond();
        TelegramBotSubscription::query()->update(['paid_until' => $end]);
        $this->payments()->sweep();
        $this->assertSame(1, TelegramBotOrder::query()->where('status', 'paid')->where('provider', 'paymesub')->count());
        $this->assertTrue($this->subscription('sender', self::PERSON)->paid_until->equalTo($end->copy()->addDays(30)));
        $this->assertStringContainsString('Оплата получена', $this->to(self::PERSON)[0]['text']);

        /* The next month the card has no money: three tries 6 hours apart, then the person is told. */
        $this->paymeAnswer = fn (string $method, array $params): array => $method === 'receipts.pay'
            ? ['error' => ['code' => -31630, 'message' => ['ru' => 'Недостаточно средств']]]
            : $this->paymeOk($method, $params);
        TelegramBotSubscription::query()->update(['paid_until' => now()->addHours(20)]);
        $this->sent = [];

        $this->payments()->sweep();
        $this->payments()->sweep();
        $this->assertSame(1, TelegramBotCard::query()->sole()->charge_tries);
        $this->travel(7)->hours();
        $this->payments()->sweep();
        $this->assertSame([], $this->to(self::PERSON));
        $this->travel(7)->hours();
        $this->payments()->sweep();

        $card = TelegramBotCard::query()->sole();
        $this->assertSame(3, $card->charge_tries);
        $this->assertStringContainsString('Недостаточно средств', (string) $card->error);
        $told = $this->to(self::PERSON);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('Не удалось списать 50 000 сум с карты •••• 6311', $told[0]['text']);
        $this->assertCount(3, $told[0]['reply_markup']['inline_keyboard']);
        $this->assertSame(3, collect($this->paymeCalls)->where('method', 'receipts.cancel')->count());

        /* The end comes: shut as before. */
        $this->travel(1)->days();
        $this->payments()->sweep();
        $this->assertSame(TelegramSenderBotUser::STATUS_EXPIRED, $person->fresh()->status);
    }

    public function test_the_sandbox_uses_the_test_address_and_key(): void
    {
        $this->subscribeCashier();
        config(['services.payme.test' => true, 'services.payme.test_key' => 'merchant-test']);
        $this->pending();

        $this->postJson($this->signed('telegram.card.start'), ['number' => '8600069195406311', 'expire' => '0399'])->assertJson(['ok' => true]);
        $this->postJson($this->signed('telegram.card.confirm'), ['token' => 'tok-1', 'code' => '666666'])->assertJson(['ok' => true, 'charged' => true]);

        $this->assertSame('https://checkout.test.paycom.uz/api', $this->paymeCalls[0]['url']);
        $this->assertSame('sub-id:sub-test-key', $this->paymeCalls[3]['auth']);
    }

    /* ======================================================== helpers */

    private function subscribeCashier(): void
    {
        config(['services.payme.subscribe' => ['id' => 'sub-id', 'key' => 'sub-key', 'test_key' => 'sub-test-key']]);
    }

    /** A card page's call, signed as the page gets it. */
    private function signed(string $route): string
    {
        return URL::temporarySignedRoute($route, now()->addHours(2), ['bot' => 'sender', 'user' => self::PERSON, 'l' => 'ru']);
    }

    /** Payme's Subscribe API when all goes well. */
    private function paymeOk(string $method, array $params): array
    {
        $card = ['number' => '860006******6311', 'expire' => '03/99', 'token' => 'tok-1', 'recurrent' => true, 'verify' => false];
        static $receipt = 0;

        return match ($method) {
            'cards.create' => ['card' => $card],
            'cards.get_verify_code' => ['sent' => true, 'phone' => '99890*****31', 'wait' => 60000],
            'cards.verify', 'cards.check' => ['card' => [...$card, 'verify' => true]],
            'cards.remove' => ['success' => true],
            'receipts.create' => ['receipt' => ['_id' => 'rc-' . ++$receipt, 'state' => 0, 'amount' => $params['amount']]],
            'receipts.pay' => ['receipt' => ['_id' => $params['id'], 'state' => 4]],
            'receipts.cancel' => ['receipt' => ['_id' => $params['id'], 'state' => 50]],
            default => ['error' => ['code' => -32601, 'message' => 'no']],
        };
    }

    private function payments(): BotPayments
    {
        return $this->app->make(BotPayments::class);
    }

    private function payViaClick(TelegramBotOrder $order, int $clickId = 5001): void
    {
        $this->click($this->clickFields($order, action: 0, clickId: $clickId))->assertJsonPath('error', 0);
        $prepareId = TelegramBotTransaction::query()->where('provider_transaction_id', (string) $clickId)->value('id');
        $this->click($this->clickFields($order, action: 1, clickId: $clickId, prepareId: $prepareId))->assertJsonPath('error', 0);
    }

    /** Click's fields, signed as Click signs them. */
    private function clickFields(TelegramBotOrder $order, int $action, int $clickId = 5001, ?int $prepareId = null, ?string $amount = null, ?string $orderId = null, int $error = 0, string $serviceId = '111', string $secret = self::CLICK_SECRET): array
    {
        $fields = [
            'click_trans_id' => (string) $clickId,
            'service_id' => $serviceId,
            'click_paydoc_id' => '9001',
            'merchant_trans_id' => $orderId ?? (string) $order->id,
            'amount' => $amount ?? number_format($order->amount, 2, '.', ''),
            'action' => (string) $action,
            'error' => (string) $error,
            'error_note' => $error === 0 ? 'Success' : 'Failed',
            'sign_time' => now()->format('Y-m-d H:i:s'),
        ];

        if ($prepareId !== null) {
            $fields['merchant_prepare_id'] = (string) $prepareId;
        }

        $fields['sign_string'] = md5(
            $fields['click_trans_id'] . $fields['service_id'] . $secret . $fields['merchant_trans_id']
            . ($action === 1 ? ($fields['merchant_prepare_id'] ?? '') : '') . $fields['amount'] . $fields['action'] . $fields['sign_time']
        );

        return $fields;
    }

    private function click(array $fields): TestResponse
    {
        return $this->post('/api/telegram/payments/click', $fields, ['Accept' => 'application/json']);
    }

    private function payme(string $method, array $params, string $key = self::PAYME_KEY): TestResponse
    {
        static $id = 0;

        return $this->postJson('/api/telegram/payments/payme', ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => $params], [
            'Authorization' => 'Basic ' . base64_encode('Paycom:' . $key),
        ])->assertOk();
    }

    private function securityWebhook(array $update): TestResponse
    {
        return $this->postJson('/api/telegram/security-bot/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECURITY_SECRET])->assertOk();
    }

    private function subscription(string $bot, int $userId): ?TelegramBotSubscription
    {
        return TelegramBotSubscription::query()->where('bot', $bot)->where('telegram_user_id', $userId)->first();
    }

    /**
     * The messages a bot sent to one chat.
     *
     * @return list<array<string, mixed>>
     */
    private function to(int $chat, string $bot = 'sender'): array
    {
        return collect($this->sent)
            ->where('bot', $bot)
            ->where('method', 'sendMessage')
            ->filter(fn (array $call) => (int) ($call['params']['chat_id'] ?? 0) === $chat)
            ->pluck('params')
            ->values()
            ->all();
    }

    /** @return array{0: string, 1: string} the Click and the Payme link under a message */
    private function links(array $message): array
    {
        $rows = $message['reply_markup']['inline_keyboard'];
        $this->assertSame('💳 Оплатить через Click', $rows[0][0]['text']);
        $this->assertSame('💳 Оплатить через Payme', $rows[1][0]['text']);

        return [$rows[0][0]['url'], $rows[1][0]['url']];
    }

    private function message(string $text): array
    {
        return [
            'message_id' => 1,
            'from' => ['id' => self::PERSON, 'first_name' => 'Ali', 'username' => 'ali_uz'],
            'chat' => ['id' => self::PERSON, 'type' => 'private'],
            'text' => $text,
        ];
    }

    private function press(string $data): array
    {
        return [
            'id' => 'q1',
            'from' => ['id' => self::PERSON, 'first_name' => 'Ali', 'username' => 'ali_uz'],
            'data' => $data,
            'message' => ['message_id' => 9, 'chat' => ['id' => self::PERSON], 'text' => 'x'],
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

    private function connection(string $id, int $owner): array
    {
        return [
            'id' => $id,
            'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Owner', 'username' => 'owner_' . $owner],
            'user_chat_id' => $owner,
            'date' => 1765700000,
            'rights' => ['can_reply' => true, 'can_read_messages' => true],
            'is_enabled' => true,
        ];
    }

    private function businessMessage(string $text, int $id): array
    {
        return [
            'business_connection_id' => 'bc-1',
            'message_id' => $id,
            'from' => ['id' => self::CLIENT, 'is_bot' => false, 'first_name' => 'Client'],
            'chat' => ['id' => self::CLIENT, 'type' => 'private', 'first_name' => 'Client'],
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
