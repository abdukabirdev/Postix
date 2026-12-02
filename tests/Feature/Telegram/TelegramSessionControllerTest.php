<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Support\LoginCodeBox;
use App\Jobs\Telegram\AuthTelegramAccountJob;
use App\Jobs\Telegram\CheckTelegramAccountJob;
use App\Jobs\Telegram\CompleteTelegramAccountLoginJob;
use App\Jobs\Telegram\LearnTelegramUsernamesJob;
use App\Jobs\Telegram\ReadTelegramLoginCodeJob;
use App\Jobs\Telegram\LogoutTelegramAccountJob;
use App\Jobs\Telegram\VerifyTelegramAccountCodeJob;
use App\Models\Role;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramAccountProcess;
use App\Models\Telegram\TelegramAccountSpamCheck;
use App\Models\Telegram\TelegramListener;
use App\Application\Telegram\Services\ListenerSpamCheck;
use App\Jobs\Telegram\StartSpamBotCheckJob;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelegramSessionControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The project migrations are MySQL-only (duplicate index names across
         * tables), so only the tables these endpoints touch are created here.
         */
        foreach (['telegram_account_processes', 'telegram_accounts', 'users', 'roles', 'telegram_account_spam_checks', 'telegram_listeners', 'telegram_group_invite_logs'] as $table) {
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

        Schema::create('telegram_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('phone')->unique();
            $table->unsignedBigInteger('telegram_user_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('username')->nullable();
            $table->string('session_path')->nullable();
            $table->boolean('is_authorized')->default(false);
            $table->timestamp('authorized_at')->nullable();
            $table->string('status')->nullable();
            $table->string('password_hint')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_account_processes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('telegram_account_id');
            $table->string('process', 100);
            $table->unsignedInteger('successes')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->boolean('is_available')->default(true);
            $table->boolean('is_busy')->default(false);
            $table->timestamp('busy_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_11_10_120000_create_telegram_account_spam_checks_table.php'))->up();
        (require base_path('database/migrations/2026_12_02_100100_add_stage_to_telegram_account_spam_checks.php'))->up();

        Schema::create('telegram_listeners', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->unsignedBigInteger('telegram_account_id')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->json('duties')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_group_invite_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('telegram_account_id')->nullable();
            $table->string('event', 32);
            $table->json('context')->nullable();
            $table->timestamps();
        });

        Queue::fake();

        $role = Role::query()->create(['name' => 'driverCheck']);

        $this->actingAs(
            User::query()->create([
                'name' => 'Checker',
                'email' => 'checker@example.test',
                'password' => 'secret',
                'role_id' => $role->id,
            ])
        );
    }

    private function account(array $attributes = []): TelegramAccount
    {
        return TelegramAccount::query()->create([
            'phone' => '+998900000001',
            'session_path' => null,
            'is_authorized' => false,
            'status' => TelegramAccount::STATUS_CREATED,
            ...$attributes,
        ]);
    }

    public function test_other_roles_are_turned_away(): void
    {
        $role = Role::query()->create(['name' => 'user']);

        $this->actingAs(User::query()->create(['name' => 'U', 'role_id' => $role->id]));

        $this->getJson('/api/telegram/sessions')->assertForbidden();
    }

    public function test_index_lists_accounts_with_state_counters(): void
    {
        $this->account([
            'phone' => '+998900000001',
            'is_authorized' => true,
            'status' => TelegramAccount::STATUS_SUCCESS,
            'username' => 'alpha',
        ]);
        $this->account(['phone' => '+998900000002', 'status' => TelegramAccount::STATUS_CODE_SENT]);
        $this->account(['phone' => '+998900000003', 'status' => TelegramAccount::STATUS_REVOKED]);
        $this->account(['phone' => '+998900000004', 'status' => TelegramAccount::STATUS_LOGGED_OUT]);

        $this->getJson('/api/telegram/sessions')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('stats.total', 4)
            ->assertJsonPath('stats.authorized', 1)
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('stats.problem', 1)
            ->assertJsonPath('stats.logged_out', 1);

        $this->getJson('/api/telegram/sessions?state=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.phone', '+998900000002')
            ->assertJsonPath('data.0.awaiting_code', true)
            /* The counters ignore the state filter. */
            ->assertJsonPath('stats.total', 4);

        $this->getJson('/api/telegram/sessions?search=@alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.username', 'alpha');
    }

    public function test_index_filters_by_typed_ids_and_by_username(): void
    {
        foreach (range(1, 6) as $n) {
            $this->account([
                'phone' => '+99890000000' . $n,
                'is_authorized' => true,
                'status' => TelegramAccount::STATUS_SUCCESS,
                'username' => $n % 2 === 0 ? 'user' . $n : null,
            ]);
        }

        $ids = fn (string $query) => collect($this->getJson('/api/telegram/sessions?sort=id&direction=asc&' . $query)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([1, 3, 4, 5], $ids('ids=' . urlencode('#1, 3 4-5')));
        $this->assertSame([2, 3, 4], $ids('ids=4-2'));
        $this->assertSame([1, 3, 5], $ids('username=none'));
        $this->assertSame([2, 4, 6], $ids('username=has'));
        $this->assertSame([3], $ids('username=none&ids=2-3'));
    }

    public function test_the_login_code_is_read_by_a_background_command_and_handed_to_the_page(): void
    {
        $account = $this->account(['is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        $this->getJson("/api/telegram/sessions/{$account->id}/login-code")
            ->assertOk()
            ->assertJsonPath('state', null);

        $this->postJson("/api/telegram/sessions/{$account->id}/login-code")
            ->assertOk()
            ->assertJsonPath('state', LoginCodeBox::PENDING);

        Queue::assertPushed(ReadTelegramLoginCodeJob::class, fn (ReadTelegramLoginCodeJob $job) => $job->accountId === $account->id);

        /* What the command writes is what the page gets; the status of the account is left alone. */
        LoginCodeBox::put($account->id, ['state' => LoginCodeBox::FOUND, 'code' => '54321', 'sent_at' => now()->toIso8601String()]);

        $this->getJson("/api/telegram/sessions/{$account->id}/login-code")
            ->assertOk()
            ->assertJsonPath('state', LoginCodeBox::FOUND)
            ->assertJsonPath('code', '54321');

        $this->assertSame(TelegramAccount::STATUS_SUCCESS, $account->fresh()->status);

        /* A command that never answered is told as such. */
        LoginCodeBox::pending($account->id);
        $this->travel(3)->minutes();

        $this->getJson("/api/telegram/sessions/{$account->id}/login-code")
            ->assertJsonPath('state', LoginCodeBox::FAILED)
            ->assertJsonPath('error', 'timeout');
    }

    public function test_the_login_code_is_not_read_from_a_session_somebody_holds(): void
    {
        $listener = $this->account(['phone' => '+998900000001', 'is_authorized' => true, 'status' => 'running']);
        config(['services.telegram.driver_check_account_id' => $listener->id]);

        $this->postJson("/api/telegram/sessions/{$listener->id}/login-code")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'listener_running');

        $busy = $this->account(['phone' => '+998900000002', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);
        TelegramAccountProcess::query()->create([
            'telegram_account_id' => $busy->id,
            'process' => 'group_invite',
            'is_busy' => true,
            'busy_at' => now(),
        ]);

        $this->postJson("/api/telegram/sessions/{$busy->id}/login-code")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'process_busy');

        $out = $this->account(['phone' => '+998900000003', 'is_authorized' => false, 'status' => TelegramAccount::STATUS_LOGGED_OUT]);

        $this->postJson("/api/telegram/sessions/{$out->id}/login-code")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'not_authorized');

        Queue::assertNotPushed(ReadTelegramLoginCodeJob::class);
    }

    public function test_the_code_is_found_in_telegrams_message_in_any_language(): void
    {
        $this->assertSame('48213', LoginCodeBox::codeIn('Login code: 48213. Do not give this code to anyone, even if they say they are from Telegram!'));
        $this->assertSame('90517', LoginCodeBox::codeIn('Код для входа в Telegram: 90517. Не давайте код никому.'));
        $this->assertSame('123456', LoginCodeBox::codeIn("Kirish kodi: 123456\n\nBu kodni hech kimga bermang."));
        $this->assertNull(LoginCodeBox::codeIn('New login. Dear Ali, we detected a login into your account from a new device on 28/11/2026 at 12:00:00 UTC.'));
    }

    public function test_learning_usernames_queues_one_check_of_the_accounts_without_one(): void
    {
        $this->account(['phone' => '+998900000001', 'is_authorized' => true, 'username' => 'known']);
        $this->account(['phone' => '+998900000002', 'is_authorized' => true]);
        $this->account(['phone' => '+998900000003', 'is_authorized' => true, 'username' => '']);
        $this->account(['phone' => '+998900000004', 'is_authorized' => false]);

        $this->postJson('/api/telegram/sessions/usernames')
            ->assertOk()
            ->assertJsonPath('accounts', 2);

        Queue::assertPushed(LearnTelegramUsernamesJob::class, 1);
    }

    public function test_learning_usernames_queues_nothing_when_every_account_has_one(): void
    {
        $this->account(['phone' => '+998900000001', 'is_authorized' => true, 'username' => 'known']);

        $this->postJson('/api/telegram/sessions/usernames')
            ->assertOk()
            ->assertJsonPath('accounts', 0);

        Queue::assertNotPushed(LearnTelegramUsernamesJob::class);
    }

    public function test_an_authorized_account_with_a_disabled_process_is_a_problem(): void
    {
        $account = $this->account(['is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        TelegramAccountProcess::query()->create([
            'telegram_account_id' => $account->id,
            'process' => 'resolver_phone',
            'is_available' => false,
        ]);

        $this->getJson('/api/telegram/sessions?state=problem')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.processes.0.process', 'resolver_phone');
    }

    public function test_store_starts_a_login_and_queues_the_cli_command(): void
    {
        $this->postJson('/api/telegram/sessions', ['phone' => '998 90 123-45-67'])
            ->assertCreated()
            ->assertJsonPath('data.phone', '+998901234567')
            ->assertJsonPath('data.status', TelegramAccount::STATUS_PROCESSING)
            ->assertJsonPath('data.is_in_flight', true);

        Queue::assertPushedOn('telegram', AuthTelegramAccountJob::class, function (AuthTelegramAccountJob $job): bool {
            return $job->phone === '+998901234567';
        });
    }

    public function test_store_refuses_an_authorized_or_busy_account(): void
    {
        $this->account(['phone' => '+998900000001', 'is_authorized' => true]);
        $this->account(['phone' => '+998900000002', 'status' => TelegramAccount::STATUS_PROCESSING]);

        $this->postJson('/api/telegram/sessions', ['phone' => '+998900000001'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'already_authorized');

        $this->postJson('/api/telegram/sessions', ['phone' => '+998900000002'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'busy');

        Queue::assertNothingPushed();
    }

    public function test_a_stale_in_flight_login_may_be_started_over(): void
    {
        $account = $this->account(['status' => TelegramAccount::STATUS_PROCESSING]);

        TelegramAccount::query()->whereKey($account->id)->update([
            'updated_at' => now()->subSeconds(TelegramAccount::STALE_AFTER_SECONDS + 5),
        ]);

        $this->getJson("/api/telegram/sessions/{$account->id}")
            ->assertJsonPath('data.is_stale', true);

        $this->postJson('/api/telegram/sessions', ['phone' => $account->phone])
            ->assertCreated();

        Queue::assertPushed(AuthTelegramAccountJob::class);
    }

    public function test_code_is_only_taken_while_one_is_awaited(): void
    {
        $account = $this->account(['status' => TelegramAccount::STATUS_PROCESSING]);

        $this->postJson("/api/telegram/sessions/{$account->id}/code", ['code' => '12345'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'not_waiting_code');

        $account->update(['status' => TelegramAccount::STATUS_CODE_SENT]);

        $this->postJson("/api/telegram/sessions/{$account->id}/code", ['code' => '12 345'])
            ->assertOk()
            ->assertJsonPath('data.status', TelegramAccount::STATUS_VERIFYING);

        Queue::assertPushed(VerifyTelegramAccountCodeJob::class, function (VerifyTelegramAccountCodeJob $job): bool {
            return $job->code === '12345';
        });
    }

    public function test_password_waits_encrypted_in_the_cache_not_in_the_job(): void
    {
        $account = $this->account(['status' => TelegramAccount::STATUS_NEED_PASSWORD, 'password_hint' => 'cat']);

        $this->getJson("/api/telegram/sessions/{$account->id}")
            ->assertJsonPath('data.awaiting_password', true)
            ->assertJsonPath('data.password_hint', 'cat');

        $this->postJson("/api/telegram/sessions/{$account->id}/password", ['password' => 's3cret'])
            ->assertOk()
            ->assertJsonPath('data.status', TelegramAccount::STATUS_VERIFYING);

        Queue::assertPushed(CompleteTelegramAccountLoginJob::class, function (CompleteTelegramAccountLoginJob $job) use ($account): bool {
            return $job->accountId === $account->id
                && ! str_contains(serialize($job), 's3cret');
        });

        $cached = Cache::get(TelegramAccount::passwordCacheKey($account->id));

        $this->assertNotSame('s3cret', $cached);
        $this->assertSame('s3cret', Crypt::decryptString($cached));
    }

    public function test_a_wrong_password_can_be_retried(): void
    {
        $account = $this->account(['status' => TelegramAccount::STATUS_PASSWORD_INVALID]);

        $this->postJson("/api/telegram/sessions/{$account->id}/password", ['password' => 'again'])
            ->assertOk();

        Queue::assertPushed(CompleteTelegramAccountLoginJob::class);
    }

    public function test_check_and_logout_need_an_idle_authorized_account(): void
    {
        $account = $this->account();

        $this->postJson("/api/telegram/sessions/{$account->id}/check")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'not_authorized');

        $account->update(['is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        $this->postJson("/api/telegram/sessions/{$account->id}/check")
            ->assertOk()
            ->assertJsonPath('data.status', TelegramAccount::STATUS_CHECKING);

        Queue::assertPushed(CheckTelegramAccountJob::class);

        /* The check is still running. */
        $this->postJson("/api/telegram/sessions/{$account->id}/logout")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'busy');

        $account->refresh()->update(['status' => TelegramAccount::STATUS_SUCCESS]);

        $this->postJson("/api/telegram/sessions/{$account->id}/logout")
            ->assertOk()
            ->assertJsonPath('data.status', TelegramAccount::STATUS_LOGGING_OUT);

        Queue::assertPushed(LogoutTelegramAccountJob::class, function (LogoutTelegramAccountJob $job) use ($account): bool {
            return $job->accountId === $account->id;
        });
    }

    public function test_the_running_listener_and_busy_accounts_are_not_checked(): void
    {
        $listener = $this->account([
            'phone' => '+998900000001',
            'is_authorized' => true,
            'status' => 'running',
        ]);

        config(['services.telegram.driver_check_account_id' => $listener->id]);

        $this->getJson("/api/telegram/sessions/{$listener->id}")
            ->assertJsonPath('data.is_listening', true);

        $this->postJson("/api/telegram/sessions/{$listener->id}/check")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'listener_running');

        $resolver = $this->account([
            'phone' => '+998900000002',
            'is_authorized' => true,
            'status' => TelegramAccount::STATUS_SUCCESS,
        ]);

        $process = TelegramAccountProcess::query()->create([
            'telegram_account_id' => $resolver->id,
            'process' => 'resolver_phone',
            'is_busy' => true,
            'busy_at' => now(),
        ]);

        $this->postJson("/api/telegram/sessions/{$resolver->id}/check")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'process_busy');

        /* A busy flag nobody released for ages no longer blocks. */
        $process->update(['busy_at' => now()->subHour()]);

        $this->postJson("/api/telegram/sessions/{$resolver->id}/check")->assertOk();

        Queue::assertPushed(CheckTelegramAccountJob::class, 1);
    }

    public function test_a_check_remembers_the_status_the_listener_wrote(): void
    {
        $account = $this->account(['is_authorized' => true, 'status' => 'stopped']);

        $this->postJson("/api/telegram/sessions/{$account->id}/check")->assertOk();

        $this->assertSame(
            'stopped',
            Cache::get(TelegramAccount::statusBeforeCheckCacheKey($account->id)),
        );
    }

    public function test_only_an_account_without_a_live_session_can_be_deleted(): void
    {
        $account = $this->account(['is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        $this->deleteJson("/api/telegram/sessions/{$account->id}")
            ->assertStatus(409)
            ->assertJsonPath('reason', 'still_authorized');

        $account->update(['is_authorized' => false, 'status' => TelegramAccount::STATUS_LOGGED_OUT]);

        $this->deleteJson("/api/telegram/sessions/{$account->id}")->assertOk();

        $this->assertDatabaseMissing('telegram_accounts', ['id' => $account->id]);
    }

    public function test_a_process_can_be_switched_off_and_back_on(): void
    {
        $account = $this->account(['is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        $this->putJson("/api/telegram/sessions/{$account->id}/processes/resolver_phone", ['is_available' => false])
            ->assertOk()
            ->assertJsonPath('data.processes.0.is_available', false);

        TelegramAccountProcess::query()->update([
            'is_busy' => true,
            'busy_at' => now()->subHour(),
            'consecutive_failures' => 5,
        ]);

        $this->putJson("/api/telegram/sessions/{$account->id}/processes/resolver_phone", ['is_available' => true])
            ->assertOk()
            ->assertJsonPath('data.processes.0.is_available', true)
            ->assertJsonPath('data.processes.0.is_busy', false)
            ->assertJsonPath('data.processes.0.consecutive_failures', 0);

        $this->putJson("/api/telegram/sessions/{$account->id}/processes/nope", ['is_available' => true])
            ->assertNotFound();
    }

    public function test_the_list_tells_spam_listener_and_added_people_and_filters_by_spam(): void
    {
        $free = $this->account(['phone' => '+998900000011', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);
        $limited = $this->account(['phone' => '+998900000012', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);
        $over = $this->account(['phone' => '+998900000013', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);
        $never = $this->account(['phone' => '+998900000014', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);

        /* The latest answer counts: limited once, free now. */
        TelegramAccountSpamCheck::query()->create(['telegram_account_id' => $free->id, 'status' => 'limited']);
        TelegramAccountSpamCheck::query()->create(['telegram_account_id' => $free->id, 'status' => 'free', 'text' => 'Good news']);
        TelegramAccountSpamCheck::query()->create(['telegram_account_id' => $limited->id, 'status' => 'limited', 'limited_until' => now()->addDays(3), 'text' => 'limited until']);
        TelegramAccountSpamCheck::query()->create(['telegram_account_id' => $over->id, 'status' => 'limited', 'limited_until' => now()->subDay()]);

        TelegramListener::query()->create(['key' => 'zanjeer', 'name' => 'Zanjeer', 'telegram_account_id' => $limited->id, 'is_enabled' => true, 'duties' => []]);

        foreach ([[$free->id, 3, 2], [$free->id, 4, 1], [$limited->id, 9, 20]] as [$account, $invited, $daysAgo]) {
            (new \App\Models\Telegram\TelegramGroupInviteLog())->forceFill(['telegram_account_id' => $account, 'event' => 'batch', 'context' => ['invited' => $invited], 'created_at' => now()->subDays($daysAgo)])->save();
        }

        $rows = collect($this->getJson('/api/telegram/sessions?per_page=50')
            ->assertOk()
            ->assertJsonPath('stats.spam_limited', 1)
            ->json('data'))->keyBy('id');

        $this->assertSame('free', $rows[$free->id]['spam']['status']);
        $this->assertFalse($rows[$limited->id]['spam']['limited'] === false);
        $this->assertFalse($rows[$over->id]['spam']['limited']);
        $this->assertNull($rows[$never->id]['spam']);
        $this->assertSame('Zanjeer', $rows[$limited->id]['listener']);
        $this->assertSame(7, $rows[$free->id]['added_into_groups']);
        /* Older than 14 days is not counted. */
        $this->assertSame(0, $rows[$limited->id]['added_into_groups']);

        $ids = fn (string $spam) => collect($this->getJson("/api/telegram/sessions?spam={$spam}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$limited->id], $ids('limited'));
        $this->assertSame([$free->id, $over->id], $ids('free'));
        $this->assertSame([$never->id], $ids('unchecked'));
    }

    public function test_spam_is_asked_by_a_job_or_by_the_listener_that_holds_the_account(): void
    {
        $plain = $this->account(['phone' => '+998900000021', 'is_authorized' => true, 'status' => TelegramAccount::STATUS_SUCCESS]);
        $held = $this->account(['phone' => '+998900000022', 'is_authorized' => true, 'status' => 'running']);
        $primary = $this->account(['phone' => '+998900000023', 'is_authorized' => true, 'status' => 'running']);

        config(['services.telegram.driver_check_account_id' => $primary->id]);
        TelegramListener::query()->create(['key' => 'zanjeer', 'name' => 'Zanjeer', 'telegram_account_id' => $held->id, 'is_enabled' => true, 'duties' => []]);

        $this->postJson("/api/telegram/sessions/{$plain->id}/spam-check")->assertOk();
        Queue::assertPushed(StartSpamBotCheckJob::class, fn (StartSpamBotCheckJob $job) => $job->accountId === $plain->id);

        $this->postJson("/api/telegram/sessions/{$held->id}/spam-check")->assertOk();
        $this->assertTrue(app(ListenerSpamCheck::class)->asking($held->id));
        Queue::assertPushed(StartSpamBotCheckJob::class, 1);

        $this->postJson("/api/telegram/sessions/{$primary->id}/spam-check")->assertStatus(409);

        $this->postJson('/api/telegram/sessions/spam-check')->assertOk();
        Queue::assertPushed(StartSpamBotCheckJob::class, fn (StartSpamBotCheckJob $job) => $job->accountId === null);
    }

    public function test_the_listener_asks_spambot_and_keeps_the_answer(): void
    {
        $held = $this->account(['phone' => '+998900000031', 'is_authorized' => true, 'status' => 'running']);

        $api = new class
        {
            public object $messages;

            public function __construct()
            {
                $this->messages = new class
                {
                    public array $sent = [];

                    public array $history = [];

                    public function sendMessage(array $p): array { $this->sent[] = $p; return []; }

                    public function getHistory(array $p): array { return ['messages' => $this->history]; }
                };
            }
        };

        $check = app(ListenerSpamCheck::class);
        $check->ask($held->id);

        $check->tick($api, $held->id);
        $this->assertSame('/start', $api->messages->sent[0]['message']);

        /* An old answer is not this one. */
        $api->messages->history = [['_' => 'message', 'out' => false, 'date' => now()->subDay()->getTimestamp(), 'message' => 'Good news, no limits are currently applied to your account.']];
        $check->tick($api, $held->id);
        $this->assertSame(0, TelegramAccountSpamCheck::query()->count());

        $api->messages->history = [['_' => 'message', 'out' => false, 'date' => now()->getTimestamp(), 'message' => 'Unfortunately, your account is now limited until 5 Dec 2026, 10:00 UTC.']];
        $check->tick($api, $held->id);

        $answer = TelegramAccountSpamCheck::query()->sole();
        $this->assertSame('limited', $answer->status);
        $this->assertSame('2026-12-05 10:00', $answer->limited_until->format('Y-m-d H:i'));
        $this->assertFalse($check->asking($held->id));
    }
}
