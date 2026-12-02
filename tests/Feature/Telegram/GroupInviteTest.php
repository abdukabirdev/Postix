<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\GroupInviteService;
use App\Application\Telegram\Services\GroupInviteSettings;
use App\Application\Telegram\Services\JoinBotSettings;
use App\Application\Telegram\Services\MadelineService;
use App\Application\Telegram\Services\PeopleActivity;
use App\Application\Telegram\Support\AccountAge;
use App\Application\Telegram\Support\MemberCount;
use App\Application\Telegram\Support\PhoneCountry;
use App\Application\Telegram\Support\SessionProbe;
use App\Application\Telegram\Support\SpamBotAsker;
use App\Application\Telegram\Support\UsernameLookup;
use ArrayObject;
use danog\MadelineProto\API;
use danog\MadelineProto\Exception as MadelineException;
use danog\MadelineProto\Namespace\Blacklist;
use Mockery;
use ReflectionClass;
use App\Enums\Telegram\TelegramAccountProcess as ProcessEnum;
use App\Application\Telegram\Services\GroupInviteBase;
use App\Http\Controllers\Api\Telegram\GroupInviteAccountController;
use App\Http\Controllers\Api\Telegram\GroupInviteAnalysisController;
use App\Http\Controllers\Api\Telegram\GroupInviteController;
use App\Http\Controllers\Api\Telegram\GroupInviteGroupController;
use App\Http\Controllers\Api\Telegram\GroupInvitePeopleController;
use App\Http\Controllers\Api\Telegram\GroupInviteRankingController;
use App\Models\Role;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramAccountContact;
use App\Models\Telegram\TelegramAccountProcess;
use App\Models\Telegram\TelegramAccountSpamCheck;
use App\Models\Telegram\TelegramGroupInvite;
use App\Models\Telegram\TelegramGroupInviteLog;
use App\Models\Telegram\TelegramInviteGroup;
use App\Models\Telegram\TelegramJoinRequest;
use App\Models\Telegram\TelegramScrapedUser;
use App\Models\Telegram\TelegramSetting;
use App\Models\User;
use danog\MadelineProto\RPCError\RateLimitError;
use danog\MadelineProto\RPCErrorException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Who an account may invite - its contacts, then people with a @username -
 * the one-try claim, what is remembered on a person, how an error is told
 * apart, and how an account rests after a flood. The Telegram call itself
 * is not here.
 */
final class GroupInviteTest extends TestCase
{
    private GroupInviteService $service;

    /** @var ArrayObject<int, int> every person looked up in the group */
    private ArrayObject $checks;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.driver_check_account_id' => null]);

        Schema::create('telegram_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->nullable();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->string('session_path')->nullable();
            $table->boolean('is_authorized')->default(true);
            $table->string('status')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_account_processes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('telegram_account_id');
            $table->string('process');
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

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_10_14_100000_create_telegram_contact_sync_tables.php'))->up();
        (include database_path('migrations/2026_10_17_100000_create_telegram_account_contacts_state_tables.php'))->up();
        (include database_path('migrations/2026_10_29_120000_create_telegram_group_invite_tables.php'))->up();
        (include database_path('migrations/2026_10_29_140000_add_invite_flags_to_telegram_tables.php'))->up();
        (include database_path('migrations/2026_10_29_160000_check_telegram_group_invites.php'))->up();
        (include database_path('migrations/2026_10_30_100000_keep_telegram_group_invite_history.php'))->up();
        (include database_path('migrations/2026_11_02_110000_create_telegram_join_requests_table.php'))->up();
        (include database_path('migrations/2026_11_10_110000_create_telegram_group_member_events_table.php'))->up();
        (include database_path('migrations/2026_11_10_120000_create_telegram_account_spam_checks_table.php'))->up();
        (include database_path('migrations/2026_10_20_100000_create_telegram_group_join_tables.php'))->up();
        (include database_path('migrations/2026_11_16_100000_add_activity_to_telegram_scraped_users_table.php'))->up();
        (include database_path('migrations/2026_11_16_100100_add_members_welcome_to_telegram_invite_groups_table.php'))->up();
        (include database_path('migrations/2026_12_02_100000_add_our_posted_at_to_telegram_scraped_users.php'))->up();
        (include database_path('migrations/2026_12_02_100100_add_stage_to_telegram_account_spam_checks.php'))->up();

        DB::table('telegram_accounts')->insert([
            ['id' => 1, 'phone' => '+998900000001', 'telegram_user_id' => 9001, 'session_path' => '/sessions/1'],
            ['id' => 2, 'phone' => '+998900000002', 'telegram_user_id' => 9002, 'session_path' => '/sessions/2'],
        ]);

        /* Every session answers, wherever the tests run. */
        $this->probe();

        /* @SpamBot says every account is free, unless a test says otherwise. */
        $this->spamBot("Good news, no limits are currently applied to your account. You're free as a bird!");

        /* Everybody may be invited unless a test says otherwise: the activity rule has tests of its own. */
        $this->app->make(GroupInviteSettings::class)->save([
            ...$this->app->make(GroupInviteSettings::class)->current(),
            'invite_who' => PeopleActivity::WHO_ALL,
        ]);
    }

    public function test_defaults_are_twenty_at_a_time_eighty_times_a_day_then_usernames(): void
    {
        $values = $this->app->make(GroupInviteSettings::class)->current();

        $this->assertSame(20, $values['batch_size']);
        $this->assertSame(80, $values['batches_per_day']);
        $this->assertTrue($values['use_usernames']);
        $this->assertSame(100, $values['usernames_per_day']);
    }

    public function test_only_this_accounts_untried_contacts_are_candidates(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);
        $other = TelegramAccount::query()->find(2);

        $mine = $this->person(101, 'Ali');
        $bot = $this->person(102, 'Bot', true);
        $theirs = $this->person(103, 'Vali');
        $done = $this->person(104, 'Done');
        $own = $this->person(9001, 'Us');
        $refuses = $this->person(105, 'Private');
        $refuses->update(['can_add_to_group' => false]);

        foreach ([$mine, $bot, $done, $own, $refuses] as $person) {
            $this->hold(1, $person);
        }
        $this->hold(2, $theirs);

        TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $done->id,
            'telegram_account_id' => 1,
            'status' => TelegramGroupInvite::STATUS_INVITED,
            'attempted_at' => now(),
        ]);

        $this->assertSame([101], $this->service->candidates($account, $group, 20)->pluck('telegram_user_id')->all());
        $this->assertSame([103], $this->service->candidates($other, $group, 20)->pluck('telegram_user_id')->all());
    }

    public function test_a_person_is_claimed_once_and_telegrams_answer_stays_on_the_person(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $riders = TelegramInviteGroup::query()->create(['link' => 'riders', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $first = $this->person(201, 'One');
        $second = $this->person(202, 'Two');
        $this->hold(1, $first);
        $this->hold(1, $second);

        $batch = (string) Str::uuid();
        $claimed = $this->service->claim($account, $group, collect([$first, $second]), $batch);

        $this->assertCount(2, $claimed);
        $this->assertCount(0, $this->service->candidates($account, $group, 20));
        $this->assertCount(0, $this->service->claim($account, $group, collect([$first]), (string) Str::uuid()));

        $this->assertSame(
            ['invited' => 1, 'not_added' => 0, 'already' => 0, 'sent' => 0, 'failed' => 1, 'left' => 0],
            $this->service->settle($batch, [202 => 'missing_invitee'], [201 => ['status' => TelegramGroupInvite::STATUS_INVITED, 'error' => null]]),
        );

        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, $this->inviteOf($first)->status);
        $this->assertNotNull($this->inviteOf($first)->checked_at);
        $this->assertSame('missing_invitee', $this->inviteOf($second)->error);

        $this->assertTrue($first->fresh()->can_add_to_group);
        $this->assertFalse($second->fresh()->can_add_to_group);
        $this->assertSame('missing_invitee', $second->fresh()->add_to_group_error);

        /* Privacy keeps us out of every group: the other one does not try them. */
        $this->assertSame([201], $this->service->candidates($account, $riders, 20)->pluck('telegram_user_id')->all());
    }

    public function test_a_released_claim_can_be_tried_again_and_a_failure_cannot(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $person = $this->person(301, 'Retry');
        $this->hold(1, $person);

        $batch = (string) Str::uuid();
        $this->service->claim($account, $group, collect([$person]), $batch);
        $this->service->releaseBatch($batch);

        $this->assertSame([301], $this->service->candidates($account, $group, 20)->pluck('telegram_user_id')->all());

        $failed = (string) Str::uuid();
        $this->service->claim($account, $group, collect([$person]), $failed);
        $this->service->failBatch($failed, 'USER_KICKED');

        $this->assertSame([], $this->service->candidates($account, $group, 20)->pluck('telegram_user_id')->all());
        $this->assertNull($person->fresh()->can_add_to_group);

        TelegramGroupInvite::query()->where('status', TelegramGroupInvite::STATUS_FAILED)->delete();

        $this->assertSame([301], $this->service->candidates($account, $group, 20)->pluck('telegram_user_id')->all());

        $refused = (string) Str::uuid();
        $this->service->claim($account, $group, collect([$person]), $refused);
        $this->service->failBatch($refused, 'USER_CHANNELS_TOO_MUCH', true);

        $this->assertFalse($person->fresh()->can_add_to_group);
    }

    public function test_people_with_a_username_are_everybodys_once_contacts_run_out(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $older = $this->person(401, 'Older', false, 'older');
        $newer = $this->person(402, 'Newer', false, 'newer');
        $this->person(403, 'NoName');
        $this->person(404, 'Bot', true, 'some_bot');
        $this->person(9002, 'Us', false, 'our_account');
        $this->person(405, 'Private', false, 'private')->update(['can_add_to_group' => false]);
        $tried = $this->person(406, 'Tried', false, 'tried');

        TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $tried->id,
            'status' => TelegramGroupInvite::STATUS_FAILED,
            'attempted_at' => now(),
        ]);

        $this->assertSame([402, 401], $this->service->usernameCandidates($account, $group, 20)->pluck('telegram_user_id')->all());

        $batch = (string) Str::uuid();
        $this->service->claim($account, $group, collect([$older, $newer]), $batch, TelegramGroupInvite::VIA_USERNAME);

        $this->assertSame(TelegramGroupInvite::VIA_USERNAME, $this->inviteOf($older)->via);
        $this->assertSame(0, $this->service->resolvesToday(1));

        $this->service->settle($batch, []);

        $this->assertSame(2, $this->service->resolvesToday(1));
        $this->assertSame(0, $this->service->resolvesToday(2));
    }

    public function test_the_days_calls_are_counted_from_the_log(): void
    {
        $call = fn (int $accountId, string $event = TelegramGroupInviteLog::EVENT_CALL) => TelegramGroupInviteLog::query()->create([
            'run_id' => 'run',
            'telegram_account_id' => $accountId,
            'event' => $event,
            'message' => 'x',
        ]);

        $call(1);
        $call(1);
        $call(1, 'flood');
        $call(2);
        $call(1)->forceFill(['created_at' => now()->subDay()])->save();

        $this->assertSame(2, $this->service->callsToday(1));
        $this->assertSame([1 => 2, 2 => 1], TelegramGroupInviteLog::callsToday());
    }

    public function test_an_error_is_told_apart_by_whose_it_is(): void
    {
        $rpc = fn (string $code, int $status = 400) => RPCErrorException::make($code, $status, '');

        /* The person's deleted account is not our own account's. */
        $this->assertSame(GroupInviteService::KIND_PERSON, GroupInviteService::classify($rpc('INPUT_USER_DEACTIVATED')));
        $this->assertSame(GroupInviteService::KIND_DEAD, GroupInviteService::classify($rpc('USER_DEACTIVATED', 401)));
        $this->assertSame(GroupInviteService::KIND_DEAD, GroupInviteService::classify($rpc('AUTH_KEY_UNREGISTERED', 401)));

        $this->assertSame(GroupInviteService::KIND_PERSON, GroupInviteService::classify($rpc('USER_PRIVACY_RESTRICTED', 403)));
        $this->assertSame(GroupInviteService::KIND_PERSON_HERE, GroupInviteService::classify($rpc('USER_KICKED')));
        $this->assertSame(GroupInviteService::KIND_ALREADY, GroupInviteService::classify($rpc('USER_ALREADY_PARTICIPANT')));
        /* Left the group: not junk, only not by this call. */
        $this->assertSame(GroupInviteService::KIND_NOT_ADDED, GroupInviteService::classify($rpc('USER_NOT_MUTUAL_CONTACT')));

        $this->assertSame(GroupInviteService::KIND_SPAM, GroupInviteService::classify($rpc('PEER_FLOOD')));
        /* "Could not add participants": the account may add nobody, not the person's refusal. */
        $this->assertSame(GroupInviteService::KIND_LIMITED, GroupInviteService::classify($rpc('CHAT_MEMBER_ADD_FAILED')));
        $this->assertSame(GroupInviteService::KIND_WAIT, GroupInviteService::classify(new RateLimitError('FLOOD_WAIT_30', 30, 420, '')));

        $this->assertSame(GroupInviteService::KIND_GROUP_DENIED, GroupInviteService::classify($rpc('CHAT_ADMIN_REQUIRED')));
        $this->assertSame(GroupInviteService::KIND_GROUP_GONE, GroupInviteService::classify($rpc('USERS_TOO_MUCH')));

        /* A missing @name is the group's at the join, the person's at the lookup. */
        $this->assertSame(GroupInviteService::KIND_GROUP_GONE, GroupInviteService::classify($rpc('USERNAME_NOT_OCCUPIED'), GroupInviteService::STEP_JOIN));
        $this->assertSame(GroupInviteService::KIND_PERSON_HERE, GroupInviteService::classify($rpc('USERNAME_NOT_OCCUPIED'), GroupInviteService::STEP_RESOLVE));

        /* An unknown refusal is somebody in the call; anything else is passing trouble. */
        $this->assertSame(GroupInviteService::KIND_PERSON_HERE, GroupInviteService::classify($rpc('SOMETHING_NEW')));
        $this->assertSame(GroupInviteService::KIND_GROUP_DENIED, GroupInviteService::classify($rpc('SOMETHING_NEW'), GroupInviteService::STEP_JOIN));
        $this->assertSame(GroupInviteService::KIND_TRANSIENT, GroupInviteService::classify(new RuntimeException('Connection reset')));

        /* MadelineProto may wrap the error. */
        $this->assertSame(GroupInviteService::KIND_SPAM, GroupInviteService::classify(new RuntimeException('wrapped', 0, $rpc('PEER_FLOOD'))));
    }

    public function test_a_peer_flood_rests_the_account_longer_each_time_and_lowers_its_cap(): void
    {
        $account = TelegramAccount::query()->find(1);
        $config = $this->app->make(GroupInviteSettings::class)->current();

        for ($i = 0; $i < 10; $i++) {
            TelegramGroupInviteLog::query()->create([
                'run_id' => 'run',
                'telegram_account_id' => 1,
                'event' => TelegramGroupInviteLog::EVENT_CALL,
                'message' => 'x',
            ]);
        }

        $this->service->spamLimited($account, $config, 'PEER_FLOOD');
        $meta = $this->service->meta($account);

        $this->assertSame(1, $meta['peer_floods']);
        $this->assertSame(7, $meta['cap']);
        $this->assertSame(7, $this->service->dailyCap($account, $config));
        $this->assertEqualsWithDelta(24 * 3600 + 900, strtotime($meta['rest_until']) - time(), 905);

        $this->service->spamLimited($account, $config, 'PEER_FLOOD');
        $meta = $this->service->meta($account);

        $this->assertSame(2, $meta['peer_floods']);
        $this->assertSame(4, $meta['cap']);
        $this->assertEqualsWithDelta(48 * 3600 + 900, strtotime($meta['rest_until']) - time(), 905);

        /* A clean day after: a quarter more, one flood fewer to remember. */
        $state = TelegramAccountProcess::query()
            ->where('telegram_account_id', 1)
            ->where('process', ProcessEnum::GroupInvite->value)
            ->first();
        $state->update(['meta' => [...$state->meta, 'clean_day' => now()->subDay()->toDateString()]]);

        $this->assertSame(5, $this->service->dailyCap($account, $config));
        $this->assertSame(1, $this->service->meta($account)['peer_floods']);
        $this->assertArrayNotHasKey('clean_day', $this->service->meta($account));
    }

    public function test_a_call_refused_for_one_person_is_split_until_that_person_is_found(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach ([501, 502, 503, 504] as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        $calls = $this->fakeTelegram(invite: function (array $users) {
            if (in_array(503, $users, true)) {
                throw RPCErrorException::make('USER_CHANNELS_TOO_MUCH', 400, '');
            }

            return $this->added($users);
        });

        $totals = $this->service->run();

        /* 4 refused, 2 in, 2 refused, 1 refused, 1 in. */
        $this->assertSame([[501, 502, 503, 504], [501, 502], [503, 504], [503], [504]], $calls->getArrayCopy());
        $this->assertSame(['accounts' => 1, 'batches' => 5, 'invited' => 3, 'not_added' => 0, 'already' => 0, 'sent' => 0, 'failed' => 1, 'left' => 0, 'stayed' => 0, 'back' => 0], $totals);
        /* Telegram's own message named everybody added: nobody had to be looked up. */
        $this->assertCount(0, $this->checks);
        $this->assertSame(5, $this->service->callsToday(1));

        $this->assertSame(
            [501 => 'invited', 502 => 'invited', 503 => 'failed', 504 => 'invited'],
            TelegramGroupInvite::query()->with('user')->get()->mapWithKeys(fn ($row) => [$row->user->telegram_user_id => $row->status])->sortKeys()->all(),
        );
        $this->assertFalse(TelegramScrapedUser::query()->where('telegram_user_id', 503)->value('can_add_to_group'));
        $this->assertSame(-1000000000777, TelegramInviteGroup::query()->value('telegram_chat_id'));
    }

    public function test_without_contacts_an_account_invites_people_by_their_username(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $this->person(601, 'Alpha', false, 'alpha');
        $this->person(602, 'Beta', false, 'beta');

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            resolve: fn (string $username) => match ($username) {
                'alpha' => ['_' => 'user', 'id' => 601],
                /* The name is somebody else's by now. */
                'beta' => ['_' => 'user', 'id' => 999],
            },
        );

        $this->service->run();

        $this->assertSame([[601]], $calls->getArrayCopy());

        $alpha = TelegramGroupInvite::query()->whereHas('user', fn ($q) => $q->where('telegram_user_id', 601))->first();
        $beta = TelegramGroupInvite::query()->whereHas('user', fn ($q) => $q->where('telegram_user_id', 602))->first();

        $this->assertSame([TelegramGroupInvite::STATUS_INVITED, TelegramGroupInvite::VIA_USERNAME], [$alpha->status, $alpha->via]);
        $this->assertSame([TelegramGroupInvite::STATUS_FAILED, 'USERNAME_OWNER_CHANGED'], [$beta->status, $beta->error]);
        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 602)->value('can_add_to_group'));
        /* Either account may take them: neither has contacts of its own. */
        $this->assertSame(2, $this->service->resolvesToday($alpha->telegram_account_id));
        $this->assertSame($alpha->telegram_account_id, $beta->telegram_account_id);
        $this->assertSame($group->id, $alpha->invite_group_id);
    }

    public function test_a_peer_flood_gives_the_people_back_and_rests_the_account(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(701, 'One'));

        $this->fakeTelegram(invite: fn () => throw RPCErrorException::make('PEER_FLOOD', 400, ''));

        $totals = $this->service->run();

        $this->assertSame(0, $totals['batches']);
        $this->assertSame(0, TelegramGroupInvite::query()->count());
        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 701)->value('can_add_to_group'));

        $meta = $this->service->meta(TelegramAccount::query()->find(1));

        $this->assertSame(GroupInviteService::KIND_SPAM, $meta['rest_kind']);
        $this->assertSame(1, $meta['peer_floods']);
        $this->assertGreaterThan(now()->addHours(23)->timestamp, strtotime($meta['rest_until']));

        /* Resting, it is not taken by the next run. */
        $this->assertSame(['accounts' => 0, 'batches' => 0, 'invited' => 0, 'not_added' => 0, 'already' => 0, 'sent' => 0, 'failed' => 0, 'left' => 0, 'stayed' => 0, 'back' => 0], $this->service->run());
    }

    public function test_could_not_add_participants_gives_the_people_back_and_rests_the_account_a_day_with_its_cap(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(701, 'One'));
        $this->hold(1, $this->person(702, 'Two'));
        $this->hold(1, $this->person(703, 'Three'));
        $config = $this->app->make(GroupInviteSettings::class)->current();

        $this->fakeTelegram(invite: fn () => throw RPCErrorException::make('CHAT_MEMBER_ADD_FAILED', 400, ''));

        $totals = $this->service->run();

        /* Not split, nobody written off: the call was refused to the account. */
        $this->assertSame(0, $totals['batches']);
        $this->assertSame(0, $totals['failed']);
        $this->assertSame(0, TelegramGroupInvite::query()->count());
        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 701)->value('can_add_to_group'));

        $account = TelegramAccount::query()->find(1);
        $meta = $this->service->meta($account);

        $this->assertSame(GroupInviteService::KIND_LIMITED, $meta['rest_kind']);
        $this->assertSame('CHAT_MEMBER_ADD_FAILED', $meta['rest_reason']);
        $this->assertSame(1, $meta['add_limits']);
        $this->assertArrayNotHasKey('cap', $meta);
        $cap = $this->service->dailyCap($account, $config);
        $this->assertEqualsWithDelta(24 * 3600 + 900, strtotime($meta['rest_until']) - time(), 905);

        /* Again within the week: twice as long, the cap as it was. After a quiet week: a day again. */
        $this->service->addLimited($account, 'CHAT_MEMBER_ADD_FAILED');
        $meta = $this->service->meta($account);

        $this->assertSame(2, $meta['add_limits']);
        $this->assertSame($cap, $this->service->dailyCap($account, $config));
        $this->assertEqualsWithDelta(48 * 3600 + 900, strtotime($meta['rest_until']) - time(), 905);

        $state = TelegramAccountProcess::query()
            ->where('telegram_account_id', 1)
            ->where('process', ProcessEnum::GroupInvite->value)
            ->first();
        $state->update(['meta' => [...$state->meta, 'add_limited_at' => now()->subDays(8)->toIso8601String()]]);

        $this->service->addLimited($account, 'CHAT_MEMBER_ADD_FAILED');
        $meta = $this->service->meta($account);

        $this->assertSame(1, $meta['add_limits']);
        $this->assertEqualsWithDelta(24 * 3600 + 900, strtotime($meta['rest_until']) - time(), 905);
    }

    public function test_a_session_that_does_not_answer_rests_and_the_run_goes_on_with_the_others(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(801, 'One'));
        $this->hold(2, $this->person(802, 'Two'));

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $asked = $this->probe([1 => SessionProbe::HUNG]);

        $totals = $this->service->run();

        /* The run did not stand on #1: #2 invited its person. */
        $this->assertSame([[802]], $calls->getArrayCopy());
        $this->assertSame(1, $totals['invited']);
        /* #1 once; #2 for its invites and again to read the members list after them. */
        $this->assertSame([1, 2, 2], collect($asked->getArrayCopy())->sort()->values()->all());

        $meta = $this->service->meta(TelegramAccount::query()->find(1));

        $this->assertSame([GroupInviteService::KIND_HUNG, GroupInviteService::SESSION_HUNG], [$meta['rest_kind'], $meta['rest_reason']]);
        $this->assertGreaterThan(now()->addHours(19)->timestamp, strtotime($meta['rest_until']));
        $this->assertArrayHasKey('hung_at', $meta);
        $this->assertNull(TelegramGroupInvite::query()->whereHas('user', fn ($q) => $q->where('telegram_user_id', 801))->first());

        $stop = TelegramGroupInviteLog::query()->where('telegram_account_id', 1)->whereIn('event', TelegramGroupInviteLog::STOP_EVENTS)->sole();
        $this->assertSame(['flood', GroupInviteService::KIND_HUNG, GroupInviteService::SESSION_HUNG], [$stop->event, $stop->context['kind'], $stop->context['rpc']]);

        /* Resting, it is not even asked by the next run. */
        $asked->exchangeArray([]);
        $this->service->run();

        $this->assertNotContains(1, $asked->getArrayCopy());
    }

    public function test_a_session_that_hangs_again_within_days_is_put_on_hold(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(811, 'One'));

        TelegramAccountProcess::query()->create([
            'telegram_account_id' => 1,
            'process' => ProcessEnum::GroupInvite->value,
            'meta' => ['hung_at' => now()->subDays(2)->toIso8601String()],
        ]);

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $this->probe([1 => SessionProbe::HUNG]);

        $this->service->run();

        $state = TelegramAccountProcess::query()->where('telegram_account_id', 1)->where('process', ProcessEnum::GroupInvite->value)->sole();

        $this->assertFalse($state->is_available);
        $this->assertSame(GroupInviteService::SESSION_HUNG, $state->disabled_reason);
        $this->assertSame(['disabled', GroupInviteService::KIND_HUNG], [
            TelegramGroupInviteLog::query()->where('telegram_account_id', 1)->whereIn('event', TelegramGroupInviteLog::STOP_EVENTS)->value('event'),
            TelegramGroupInviteLog::query()->where('telegram_account_id', 1)->whereIn('event', TelegramGroupInviteLog::STOP_EVENTS)->sole()->context['kind'],
        ]);
    }

    public function test_a_session_that_hung_long_ago_only_rests_again(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(821, 'One'));

        TelegramAccountProcess::query()->create([
            'telegram_account_id' => 1,
            'process' => ProcessEnum::GroupInvite->value,
            'meta' => ['hung_at' => now()->subDays(4)->toIso8601String()],
        ]);

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $this->probe([1 => SessionProbe::HUNG]);

        $this->service->run();

        $state = TelegramAccountProcess::query()->where('telegram_account_id', 1)->where('process', ProcessEnum::GroupInvite->value)->sole();

        $this->assertTrue($state->is_available);
        $this->assertSame(GroupInviteService::KIND_HUNG, $state->meta['rest_kind']);
    }

    public function test_a_probe_that_says_no_leaves_the_session_to_the_run(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(831, 'One'));

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        /* What every probe said on 05.11 11:11: its own fault, not the session's. */
        $this->probe([1 => [SessionProbe::FAILED, 'You cannot use this method directly, use the getPwrChat, getInfo, getFullInfo methods instead']]);

        $totals = $this->service->run();

        $this->assertSame([[831]], $calls->getArrayCopy());
        $this->assertSame(1, $totals['invited']);

        $state = TelegramAccountProcess::query()->where('telegram_account_id', 1)->where('process', ProcessEnum::GroupInvite->value)->sole();

        $this->assertTrue($state->is_available);
        $this->assertSame(0, $state->consecutive_failures);
        $this->assertSame(0, TelegramGroupInviteLog::query()->where('event', 'failed')->count());
    }

    public function test_a_session_that_fails_to_start_is_the_accounts_error_as_before(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(841, 'One'));

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        $madeline = Mockery::mock(MadelineService::class);
        $madeline->shouldReceive('for')->andReturnUsing(function () use ($madeline) {
            $madeline->lastError = RPCErrorException::make('AUTH_KEY_UNREGISTERED', 401, '');

            return null;
        });
        $this->app->instance(MadelineService::class, $madeline);

        $this->probe([1 => [SessionProbe::FAILED, 'AUTH_KEY_UNREGISTERED']]);

        $this->service->run();

        $state = TelegramAccountProcess::query()->where('telegram_account_id', 1)->where('process', ProcessEnum::GroupInvite->value)->sole();

        $this->assertFalse($state->is_available);
        $this->assertSame('AUTH_KEY_UNREGISTERED', $state->disabled_reason);
        $this->assertFalse((bool) TelegramAccount::query()->find(1)->is_authorized);
    }

    public function test_a_stop_keeps_what_the_account_did_before_it(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach ([1001, 1002, 1003] as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        $tries = 0;
        $this->fakeTelegram(invite: function (array $users) use (&$tries) {
            if (++$tries === 3) {
                throw RPCErrorException::make('PEER_FLOOD', 400, '');
            }

            return $this->added($users);
        });

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'batch_size' => 1]);

        $this->service->run();

        $stop = TelegramGroupInviteLog::query()->whereIn('event', TelegramGroupInviteLog::STOP_EVENTS)->sole();
        $counters = $stop->context['counters'];

        $this->assertSame(['flood', GroupInviteService::KIND_SPAM, 'PEER_FLOOD'], [$stop->event, $stop->context['kind'], $stop->context['rpc']]);
        $this->assertSame([2, 2, 0, 2], [$counters['calls'], $counters['invited'], $counters['failed'], $counters['calls_today']]);
        $this->assertSame([GroupInviteService::STEP_INVITE, TelegramGroupInvite::VIA_CONTACT, 1], [$counters['step'], $counters['via'], $counters['size']]);
        $this->assertSame(0, $counters['peer_floods_before']);
        $this->assertNull($counters['since']);
    }

    public function test_a_short_flood_wait_is_waited_out_on_the_spot(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(801, 'One'));

        $tries = 0;
        $calls = $this->fakeTelegram(invite: function (array $users) use (&$tries) {
            if (++$tries === 1) {
                throw new RateLimitError('FLOOD_WAIT_1', 1, 420, '');
            }

            return $this->added($users);
        });

        $totals = $this->service->run();

        $this->assertCount(2, $calls);
        $this->assertSame(1, $totals['invited']);
        $this->assertArrayNotHasKey('rest_until', $this->service->meta(TelegramAccount::query()->find(1)));
    }

    public function test_a_clean_answer_is_not_trusted_each_person_is_looked_up(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach ([1101 => 'Named', 1102 => 'Private', 1103 => 'Dropped', 1104 => 'Member', 1105 => 'Joined'] as $id => $name) {
            $this->hold(1, $this->person($id, $name));
        }

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => [
                ...$this->added([1101]),
                'missing_invitees' => [['_' => 'missingInvitee', 'user_id' => 1102, 'premium_would_allow_invite' => false]],
            ],
            member: fn (int $id) => match ($id) {
                /* Telegram said nothing and left them out. */
                1103 => throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, ''),
                1104 => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->subDays(30)->timestamp]],
                /* In by the call, though no "added" message named them. */
                1105 => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            },
        );

        $totals = $this->service->run();

        $this->assertCount(1, $calls);
        $this->assertSame(['invited' => 2, 'not_added' => 1, 'already' => 1, 'sent' => 0, 'failed' => 1], array_intersect_key($totals, array_flip(['invited', 'not_added', 'already', 'sent', 'failed'])));

        /* Neither the one the message named nor the one Telegram listed as missing is looked up. */
        $this->assertSame([1103, 1104, 1105], $this->checks->getArrayCopy());

        $this->assertSame([
            1101 => [TelegramGroupInvite::STATUS_INVITED, null],
            1102 => [TelegramGroupInvite::STATUS_FAILED, 'missing_invitee'],
            1103 => [TelegramGroupInvite::STATUS_NOT_ADDED, GroupInviteService::NOT_IN_GROUP],
            1104 => [TelegramGroupInvite::STATUS_ALREADY, null],
            1105 => [TelegramGroupInvite::STATUS_INVITED, null],
        ], TelegramGroupInvite::query()->with('user')->get()
            ->mapWithKeys(fn ($row) => [$row->user->telegram_user_id => [$row->status, $row->error]])
            ->sortKeys()
            ->all());

        /* Junk is refused everywhere; the dropped one could still be added elsewhere. */
        $this->assertFalse(TelegramScrapedUser::query()->where('telegram_user_id', 1102)->value('can_add_to_group'));
        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 1103)->value('can_add_to_group'));

        /* The member count before and after: the message added one. */
        $group->refresh();
        $this->assertSame([100, 101], [$group->members_before, $group->members_after]);

        $members = TelegramGroupInviteLog::query()->where('event', TelegramGroupInviteLog::EVENT_MEMBERS)->sole();
        $this->assertSame([100, 101, 1, 2, 1], [
            $members->context['before'],
            $members->context['after'],
            $members->context['grew'],
            $members->context['invited'],
            $members->context['not_added'],
        ]);
    }

    public function test_batches_that_add_nobody_rest_the_account_until_the_next_run_then_until_tomorrow(): void
    {
        /* The default schedule: 05:00, 11:00, 17:00, 23:00. */
        $this->travelTo(now()->setTime(12, 0));

        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach (range(1201, 1212) as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        /* Held quietly: every call "succeeds", nobody gets in. */
        $calls = $this->fakeTelegram(invite: fn () => ['missing_invitees' => []]);

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'batch_size' => 1, 'excluded_accounts' => [2]]);

        $totals = $this->service->run();

        $this->assertCount(5, $calls);
        $this->assertSame([0, 5], [$totals['invited'], $totals['not_added']]);
        $this->assertSame(5, TelegramGroupInvite::query()->where('status', TelegramGroupInvite::STATUS_NOT_ADDED)->count());

        /* The first time in a day it may only have been unlucky: it sits out until a minute before the 17:00 run. */
        $meta = $this->service->meta(TelegramAccount::query()->find(1));
        $this->assertSame(['empty', 'NOBODY_ADDED'], [$meta['rest_kind'], $meta['rest_reason']]);
        $this->assertSame(now()->setTime(16, 59)->format('Y-m-d H:i'), Carbon::parse($meta['rest_until'])->format('Y-m-d H:i'));

        /* A run before then: the rest is not lifted at its start, the account sits it out... */
        $this->travelTo(now()->setTime(16, 0));
        $this->service->run();
        $this->assertCount(5, $calls);

        /* ...and the same again after it: now it rests until tomorrow. */
        $this->travelTo(now()->setTime(17, 0));
        $this->service->run();

        $this->assertCount(10, $calls);
        $this->assertTrue(Carbon::parse($this->service->meta(TelegramAccount::query()->find(1))['rest_until'])->isTomorrow());
    }

    public function test_batches_telegram_refused_outright_do_not_count_as_nobody_added(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach (range(1251, 1257) as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        /* Unlucky with the people: privacy keeps every one of them out, and Telegram says so. */
        $calls = $this->fakeTelegram(invite: fn (array $users) => [
            'missing_invitees' => array_map(fn (int $id) => ['_' => 'missingInvitee', 'user_id' => $id, 'premium_would_allow_invite' => false], $users),
        ]);

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'batch_size' => 1, 'excluded_accounts' => [2]]);

        $totals = $this->service->run();

        $this->assertCount(7, $calls);
        $this->assertSame(7, $totals['failed']);
        $this->assertArrayNotHasKey('rest_until', $this->service->meta(TelegramAccount::query()->find(1)));
    }

    public function test_four_runs_a_day_and_a_scheduled_run_makes_its_share_of_the_days_calls(): void
    {
        $settings = $this->app->make(GroupInviteSettings::class);
        $values = $settings->current();

        $this->assertSame(4, $values['runs_per_day']);
        $this->assertSame(['05:00', '11:00', '17:00', '23:00'], GroupInviteSettings::times($values));
        $this->assertSame(['00:30', '08:30', '16:30'], GroupInviteSettings::times([...$values, 'schedule_at' => '16:30', 'runs_per_day' => 3]));

        $this->travelTo(now()->setTime(11, 0));
        $this->assertTrue($settings->dueNow());
        $this->travelTo(now()->setTime(11, 1));
        $this->assertFalse($settings->dueNow());
        $this->assertSame('17:00', $settings->nextRun()?->format('H:i'));

        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach (range(1271, 1290) as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $settings->save([...$settings->current(), 'batch_size' => 1, 'batches_per_day' => 8, 'warm_up' => false, 'excluded_accounts' => [2]]);

        /* 8 a day over 4 runs: a scheduled run makes 2 calls with the account. */
        $this->service->run(trigger: 'schedule');
        $this->assertCount(2, $calls);

        $this->service->run(trigger: 'schedule');
        $this->assertCount(4, $calls);

        /* From the panel: what is left of the day. */
        $this->service->run();
        $this->assertCount(8, $calls);

        $this->service->run(trigger: 'schedule');
        $this->assertCount(8, $calls);
    }

    public function test_a_new_account_warms_up_from_half_the_calls_to_all_of_them(): void
    {
        $values = $this->app->make(GroupInviteSettings::class)->current();
        $ten = [...$values, 'batches_per_day' => 10];

        $this->assertTrue($values['warm_up']);
        $this->assertSame([5, 6, 7, 9, 10, 10], array_map(fn (int $day) => GroupInviteSettings::warmCap($day, $ten), [1, 2, 3, 4, 5, 6]));
        $this->assertSame(10, GroupInviteSettings::warmCap(1, [...$ten, 'warm_up' => false]));

        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach (range(1301, 1320) as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'batch_size' => 1, 'batches_per_day' => 10, 'excluded_accounts' => [2]]);

        /* Its first day of inviting: half of the 10. */
        $this->travelTo(now()->setTime(10, 0));
        $this->service->run();
        $this->assertCount(5, $calls);
        $this->assertSame(now()->toDateString(), $this->service->meta(TelegramAccount::query()->find(1))['first_day']);

        /* The next day: 60%. */
        $this->travelTo(now()->addDay());
        $this->service->run();
        $this->assertCount(11, $calls);

        $row = collect($this->app->make(GroupInviteAccountController::class)->index(new Request)->getData(true)['accounts'])->firstWhere('id', 1);
        $this->assertSame([2, 60, 6], [$row['warm_day'], $row['warm_percent'], $row['cap']]);

        /* From the fifth day all of it. */
        $this->travelTo(now()->addDays(3));
        $row = collect($this->app->make(GroupInviteAccountController::class)->index(new Request)->getData(true)['accounts'])->firstWhere('id', 1);
        $this->assertSame([null, 100, 10], [$row['warm_day'], $row['warm_percent'], $row['cap']]);
    }

    public function test_an_account_asked_to_join_goes_on_once_our_bot_approved_it(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(1295, 'Ali'));

        $joins = new ArrayObject;
        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            join: function () use ($joins) {
                $joins[] = true;

                /* The group takes members by request; once approved, the account is in. */
                throw RPCErrorException::make(count($joins) === 1 ? 'INVITE_REQUEST_SENT' : 'USER_ALREADY_PARTICIPANT', 400, '');
            },
        );

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'excluded_accounts' => [2]]);

        /* Our bot is not in the group: it cannot make its own link there, the group's own one is used. */
        Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'])]);

        /* Our bot is on and asking Telegram; it has approved account 1. */
        TelegramSetting::set(JoinBotSettings::KEY, ['token' => '123456:' . str_repeat('a', 35), 'enabled' => true, 'bot' => ['id' => 5, 'username' => 'our_bot', 'name' => 'Bot']]);
        TelegramSetting::set(JoinBotSettings::STATE_KEY, ['polled_at' => now()->toIso8601String()]);
        TelegramJoinRequest::query()->create([
            'chat_id' => -1000000000777,
            'telegram_user_id' => 9001,
            'telegram_account_id' => 1,
            'status' => TelegramJoinRequest::STATUS_APPROVED,
        ]);

        $totals = $this->service->run();

        $this->assertCount(2, $joins);
        $this->assertCount(1, $calls);
        $this->assertSame(1, $totals['invited']);
        $this->assertSame('chat not found', TelegramGroupInviteLog::query()->where('context->reason', 'no_bot_link')->sole()->context['rpc']);
    }

    public function test_an_account_not_in_the_group_asks_to_join_by_our_bots_link_and_the_bot_lets_it_in(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => '+GroupOwnHash', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $this->hold(1, $this->person(1297, 'Ali'));

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'excluded_accounts' => [2]]);

        TelegramSetting::set(JoinBotSettings::KEY, ['token' => '123456:' . str_repeat('a', 35), 'enabled' => true, 'bot' => ['id' => 5, 'username' => 'our_bot', 'name' => 'Bot']]);

        $bot = new ArrayObject;
        Http::fake(function (HttpRequest $request) use ($bot) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $bot[] = ['method' => $method, 'params' => $request->data()];

            return Http::response(match ($method) {
                'createChatInviteLink' => ['ok' => true, 'result' => ['invite_link' => 'https://t.me/+BotLink_1']],
                default => ['ok' => true, 'result' => true],
            });
        });

        /* Not in the group until the bot let it in; the group's own link is never used. */
        $messages = new class($bot)
        {
            public array $used = [];

            public function __construct(private ArrayObject $bot) {}

            public function checkChatInvite(mixed ...$args): array
            {
                $this->used[] = 'check:' . $args['hash'];
                $in = collect($this->bot)->contains('method', 'approveChatJoinRequest');

                return $in
                    ? ['_' => 'chatInviteAlready', 'chat' => ['_' => 'channel', 'id' => 777, 'title' => 'Drivers']]
                    : ['_' => 'chatInvite', 'title' => 'Drivers'];
            }

            public function importChatInvite(mixed ...$args): never
            {
                $this->used[] = 'import:' . $args['hash'];

                throw RPCErrorException::make('INVITE_REQUEST_SENT', 400, '');
            }
        };

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users), messages: $messages);

        $totals = $this->service->run();

        $this->assertSame(['check:BotLink_1', 'import:BotLink_1', 'check:BotLink_1'], $messages->used);
        $this->assertCount(1, $calls);
        $this->assertSame(1, $totals['invited']);

        /* The bot made one link that takes requests, and let account 1 in by its Telegram id. */
        $link = collect($bot)->firstWhere('method', 'createChatInviteLink')['params'];
        $this->assertSame([-1000000000777, true], [$link['chat_id'], $link['creates_join_request']]);
        $this->assertSame(['chat_id' => -1000000000777, 'user_id' => 9001], collect($bot)->firstWhere('method', 'approveChatJoinRequest')['params']);
        $this->assertSame(['-1000000000777' => 'https://t.me/+BotLink_1'], $this->app->make(JoinBotSettings::class)->links());

        /* Written on the bot's page, reported to the owner, the group stays on. */
        $this->assertSame([1, $group->id], [TelegramJoinRequest::query()->sole()->telegram_account_id, TelegramJoinRequest::query()->sole()->invite_group_id]);
        $reports = collect($bot)->where('method', 'sendMessage')->pluck('params');
        $this->assertSame([JoinBotSettings::DEFAULT_REPORT_CHAT], $reports->pluck('chat_id')->unique()->values()->all());
        $this->assertTrue($reports->contains(fn (array $p) => str_contains($p['text'], '+998900000001')));
        $this->assertSame(1, TelegramGroupInviteLog::query()->where('event', 'joined')->count());
        $this->assertTrue($group->fresh()->is_active);
    }

    public function test_an_account_already_in_the_group_is_told_so_by_the_bots_link_and_asks_nothing(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $this->hold(1, $this->person(1298, 'Ali'));

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'excluded_accounts' => [2]]);

        TelegramSetting::set(JoinBotSettings::KEY, ['token' => '123456:' . str_repeat('a', 35), 'enabled' => true, 'bot' => ['id' => 5, 'username' => 'our_bot', 'name' => 'Bot']]);
        TelegramSetting::set(JoinBotSettings::LINKS_KEY, ['bot_id' => 5, 'chats' => ['-1000000000777' => 'https://t.me/+Kept']]);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);

        $messages = new class
        {
            public array $used = [];

            public function checkChatInvite(mixed ...$args): array
            {
                $this->used[] = 'check:' . $args['hash'];

                return ['_' => 'chatInviteAlready', 'chat' => ['_' => 'channel', 'id' => 777, 'title' => 'Drivers']];
            }
        };

        $joins = new ArrayObject;
        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            join: function () use ($joins) {
                $joins[] = true;
            },
            messages: $messages,
        );

        $this->service->run();

        /* The kept link, no new one, no join request, no join by the group's @name. */
        $this->assertSame(['check:Kept'], $messages->used);
        $this->assertCount(0, $joins);
        $this->assertCount(1, $calls);
        Http::assertNothingSent();
    }

    public function test_a_bot_added_by_a_call_and_the_bots_already_in_the_group_may_not_write(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $spam = $this->person(1301, 'Spam');
        $this->hold(1, $spam);

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'excluded_accounts' => [2]]);

        TelegramSetting::set(JoinBotSettings::KEY, ['token' => '123456:' . str_repeat('a', 35), 'enabled' => true, 'bot' => ['id' => 5, 'username' => 'our_bot', 'name' => 'Bot']]);
        TelegramSetting::set(JoinBotSettings::LINKS_KEY, ['bot_id' => 5, 'chats' => ['-1000000000777' => 'https://t.me/+Kept']]);

        $bot = new ArrayObject;
        Http::fake(function (HttpRequest $request) use ($bot) {
            $bot[] = ['method' => basename(parse_url($request->url(), PHP_URL_PATH)), 'params' => $request->data()];

            return Http::response(['ok' => true, 'result' => true]);
        });

        $messages = new class
        {
            public function checkChatInvite(mixed ...$args): array
            {
                return ['_' => 'chatInviteAlready', 'chat' => ['_' => 'channel', 'id' => 777, 'title' => 'Drivers']];
            }
        };

        /* The base did not know 1301 is a bot; Telegram's answer says so. 7001 sits in the group already, 7002 is an admin's bot. */
        $this->fakeTelegram(
            invite: fn (array $users) => [
                ...$this->added($users),
                'updates' => [...$this->added($users)['updates'], 'users' => [['_' => 'user', 'id' => 1301, 'bot' => true, 'first_name' => 'Spam', 'username' => 'spam_bot']]],
            ],
            messages: $messages,
            bots: [['id' => 7001], ['id' => 7002, 'admin' => true]],
        );

        $this->service->run();

        $muted = collect($bot)->where('method', 'restrictChatMember')->pluck('params');
        $this->assertSame([7001, 1301], $muted->pluck('user_id')->all());
        $this->assertSame([-1000000000777], $muted->pluck('chat_id')->unique()->values()->all());
        $this->assertFalse($muted->first()['permissions']['can_send_messages']);
        $this->assertNotContains(true, $muted->first()['permissions']);

        /* Marked a bot: never tried anywhere again. Written in the log, reported to the owner. */
        $this->assertTrue($spam->fresh()->is_bot);
        $this->assertSame(2, TelegramGroupInviteLog::query()->where('event', 'bot_muted')->count());
        $this->assertTrue(collect($bot)->where('method', 'sendMessage')->contains(fn (array $c) => str_contains($c['params']['text'], 'Spam (@spam_bot, ID 1301)')));
    }

    public function test_a_dead_link_of_a_group_our_accounts_are_in_does_not_switch_the_group_off(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => '+DeadHash', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $this->hold(1, $this->person(1299, 'Ali'));

        $messages = new class
        {
            public function importChatInvite(mixed ...$args): never
            {
                throw RPCErrorException::make('INVITE_HASH_EXPIRED', 400, '');
            }

            public function checkChatInvite(mixed ...$args): never
            {
                throw RPCErrorException::make('INVITE_HASH_EXPIRED', 400, '');
            }
        };

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users), messages: $messages);

        $this->service->run();

        /* This account could not get in; the group is still the one people are added into. */
        $this->assertCount(0, $calls);
        $this->assertTrue($group->fresh()->is_active);
        $this->assertSame('INVITE_HASH_EXPIRED', $group->fresh()->last_error);
        $this->assertSame($group->id, TelegramInviteGroup::current()?->id);
        $this->assertTrue(TelegramGroupInviteLog::query()->where('context->reason', 'denied')->where('context->rpc', 'INVITE_HASH_EXPIRED')->exists());
        $this->assertFalse(TelegramGroupInviteLog::query()->where('context->reason', 'group_off')->exists());
    }

    public function test_accounts_that_may_not_write_in_the_group_do_not_make_the_run_leave_it(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);

        DB::table('telegram_accounts')->insert([
            ['id' => 3, 'phone' => '+998900000003', 'telegram_user_id' => 9003, 'session_path' => '/sessions/3'],
            ['id' => 4, 'phone' => '+998900000004', 'telegram_user_id' => 9004, 'session_path' => '/sessions/4'],
        ]);

        foreach ([1, 2, 3, 4] as $accountId) {
            $this->hold($accountId, $this->person(2300 + $accountId, "P{$accountId}"));
        }

        /* 28.11 08:00: the first three accounts the run took were muted in the group; the fourth may add. */
        $tries = 0;
        $calls = $this->fakeTelegram(invite: function (array $users) use (&$tries) {
            if (++$tries <= 3) {
                throw RPCErrorException::make('CHAT_WRITE_FORBIDDEN', 403, '');
            }

            return $this->added($users);
        });

        $totals = $this->service->run();

        $this->assertCount(4, $calls);
        $this->assertSame(1, $totals['invited']);
        $this->assertSame(3, TelegramGroupInviteLog::query()->where('context->reason', 'denied')->where('context->rpc', 'CHAT_WRITE_FORBIDDEN')->count());
        $this->assertFalse(TelegramGroupInviteLog::query()->where('context->reason', 'group_left')->exists());
        $this->assertTrue($group->fresh()->is_active);
    }

    public function test_an_account_that_turns_out_not_to_be_in_the_group_joins_by_its_link_and_adds(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $person = $this->person(2401, 'Ali');
        $this->hold(1, $person);

        DB::table('telegram_account_processes')->insert([
            'telegram_account_id' => 2,
            'process' => ProcessEnum::GroupInvite->value,
            'is_available' => false,
        ]);

        /* 28.11: the join step took it for a member (its first join "worked"), Telegram did not. */
        $joined = false;
        $refused = false;
        $tries = 0;
        $calls = $this->fakeTelegram(
            invite: function (array $users) use (&$joined, &$refused, &$tries) {
                $tries++;

                if (! $joined) {
                    $refused = true;

                    throw RPCErrorException::make('CHAT_WRITE_FORBIDDEN', 403, '');
                }

                return $this->added($users);
            },
            join: function () use (&$joined, &$refused) {
                $joined = $refused;
            },
            self: function () use (&$joined) {
                if (! $joined) {
                    throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, '');
                }

                return ['participant' => ['_' => 'channelParticipantSelf']];
            },
        );

        $totals = $this->service->run();

        $this->assertSame(2, $tries);
        $this->assertCount(2, $calls);
        $this->assertSame(1, $totals['invited']);
        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, $this->inviteOf($person)->status);
        $this->assertTrue(TelegramGroupInviteLog::query()->where('context->reason', 'not_member')->where('telegram_account_id', 1)->exists());
        $this->assertTrue(TelegramGroupInviteLog::query()->where('event', 'joined')->where('context->via', 'recheck')->exists());
        $this->assertFalse(TelegramGroupInviteLog::query()->where('context->reason', 'denied')->exists());
        $this->assertTrue($group->fresh()->is_active);
    }

    public function test_an_account_in_the_group_that_may_not_write_is_left_for_the_run(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $person = $this->person(2402, 'Ali');
        $this->hold(1, $person);

        DB::table('telegram_account_processes')->insert([
            'telegram_account_id' => 2,
            'process' => ProcessEnum::GroupInvite->value,
            'is_available' => false,
        ]);

        $calls = $this->fakeTelegram(
            invite: fn () => throw RPCErrorException::make('CHAT_WRITE_FORBIDDEN', 403, ''),
            self: fn () => ['participant' => ['_' => 'channelParticipantBanned', 'banned_rights' => ['_' => 'chatBannedRights', 'send_messages' => true]]],
        );

        $this->service->run();

        /* Asked once, not joined again: muted, it is left for this run. */
        $this->assertCount(1, $calls);
        $this->assertTrue(TelegramGroupInviteLog::query()->where('context->reason', 'member_muted')->where('context->participant', 'channelParticipantBanned')->exists());
        $this->assertTrue(TelegramGroupInviteLog::query()->where('context->reason', 'denied')->where('context->rpc', 'CHAT_WRITE_FORBIDDEN')->exists());
        $this->assertFalse(TelegramGroupInviteLog::query()->where('event', 'joined')->exists());
    }

    public function test_a_dead_link_of_a_group_nobody_has_been_in_switches_it_off(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => '+DeadHash', 'is_active' => true]);
        $this->hold(1, $this->person(1300, 'Ali'));

        $messages = new class
        {
            public function importChatInvite(mixed ...$args): never
            {
                throw RPCErrorException::make('INVITE_HASH_EXPIRED', 400, '');
            }
        };

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users), messages: $messages);

        $this->service->run();

        $this->assertFalse($group->fresh()->is_active);
    }

    public function test_an_account_asked_to_join_without_our_bot_cannot_invite_there(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(1296, 'Ali'));

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            join: fn () => throw RPCErrorException::make('INVITE_REQUEST_SENT', 400, ''),
        );

        $this->service->run();

        $this->assertCount(0, $calls);
        $this->assertSame(1, TelegramGroupInviteLog::query()->where('message', 'like', 'INVITE_REQUEST_SENT%')->count());
    }

    public function test_left_the_group_is_not_added_here_and_not_refused_elsewhere(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $left = $this->person(1301, 'Left'));
        $this->hold(1, $member = $this->person(1302, 'Member'));

        $this->fakeTelegram(invite: function (array $users) {
            if (count($users) > 1) {
                throw RPCErrorException::make('USER_NOT_MUTUAL_CONTACT', 400, '');
            }

            throw RPCErrorException::make($users === [1301] ? 'USER_NOT_MUTUAL_CONTACT' : 'USER_ALREADY_PARTICIPANT', 400, '');
        });

        $this->service->run();

        $this->assertSame([TelegramGroupInvite::STATUS_NOT_ADDED, 'USER_NOT_MUTUAL_CONTACT'], [$this->inviteOf($left)->status, $this->inviteOf($left)->error]);
        $this->assertNull($left->fresh()->can_add_to_group);
        $this->assertSame(TelegramGroupInvite::STATUS_ALREADY, $this->inviteOf($member)->status);
    }

    public function test_people_sent_earlier_are_checked_and_nobody_is_invited(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $sentAt = now()->subHours(2);

        foreach ([1401, 1402, 1403, 1404] as $id) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => 1,
                'status' => TelegramGroupInvite::STATUS_SENT,
                'attempted_at' => $sentAt,
            ]);
        }

        /* An untried contact: a check invites nobody. */
        $this->hold(1, $this->person(1405, 'Untried'));

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => match ($id) {
                1401 => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => $sentAt->timestamp + 5]],
                1402 => throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, ''),
                1403 => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->subDays(10)->timestamp]],
                1404 => ['participant' => ['_' => 'channelParticipantLeft', 'peer' => $id]],
            },
        );

        $this->service->run(checkOnly: true);

        $this->assertCount(0, $calls);
        $this->assertSame([1401, 1402, 1403, 1404], $this->checks->getArrayCopy());
        $this->assertSame(
            [1401 => 'invited', 1402 => 'not_added', 1403 => 'already', 1404 => 'not_added'],
            TelegramGroupInvite::query()->with('user')->where('status', '!=', TelegramGroupInvite::STATUS_PENDING)->get()
                ->mapWithKeys(fn ($row) => [$row->user->telegram_user_id => $row->status])
                ->sortKeys()
                ->all(),
        );
        $this->assertSame(1, TelegramGroupInviteLog::query()->where('event', TelegramGroupInviteLog::EVENT_CHECK)->count());
        /* The time of the call stays the call's. */
        $this->assertSame($sentAt->timestamp, TelegramGroupInvite::query()->whereHas('user', fn ($q) => $q->where('telegram_user_id', 1401))->first()->attempted_at->timestamp);
    }

    public function test_a_group_that_shows_its_members_to_admins_only_leaves_people_unchecked(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach ([1501, 1502, 1503] as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        $this->fakeTelegram(
            invite: fn () => ['missing_invitees' => []],
            member: fn () => throw RPCErrorException::make('CHAT_ADMIN_REQUIRED', 400, ''),
        );

        $totals = $this->service->run();

        /* Looked up once; the others are not tried in this run. */
        $this->assertCount(1, $this->checks);
        $this->assertSame(3, $totals['sent']);
        $this->assertSame(
            ['CHECK_CHAT_ADMIN_REQUIRED'],
            TelegramGroupInvite::query()->where('status', TelegramGroupInvite::STATUS_SENT)->distinct()->pluck('error')->all(),
        );
    }

    public function test_a_stop_from_the_panel_ends_the_run_and_gives_the_people_back(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach ([1601, 1602, 1603] as $id) {
            $this->hold(1, $this->person($id, "P{$id}"));
        }

        /* An old stop is not this run's. */
        GroupInviteService::requestStop('*');

        $calls = $this->fakeTelegram(invite: function (array $users) {
            /* "Stop" pressed while the first call is out; the run looks a few seconds later. */
            GroupInviteService::requestStop('*');
            $this->travel(3)->seconds();

            return $this->added($users);
        });

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'batch_size' => 1]);

        $totals = $this->service->run();

        $this->assertCount(1, $calls);
        $this->assertSame(1, $totals['invited']);
        /* Nobody else is held: the next run takes them. */
        $this->assertSame(1, TelegramGroupInvite::query()->count());

        $finished = TelegramGroupInviteLog::query()->where('event', 'finished')->sole();
        $this->assertTrue($finished->context['stopped']);

        $now = TelegramSetting::get(GroupInviteService::NOW_KEY);
        $this->assertSame(['finished', true, 1], [$now['doing'], $now['stopped'], $now['totals']['invited']]);
        $this->assertNotNull($now['finished_at']);
    }

    public function test_the_run_says_what_it_does_and_checks_people_a_part_at_a_time(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        foreach (range(1701, 1725) as $id) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => 1,
                'status' => TelegramGroupInvite::STATUS_SENT,
                'attempted_at' => now()->subHour(),
            ]);
        }

        $seen = [];

        $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: function (int $id) use (&$seen) {
                /* While the check goes on, the page can read how far it is. */
                $seen[] = TelegramSetting::get(GroupInviteService::NOW_KEY);

                throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, '');
            },
        );

        $this->service->run(checkOnly: true);

        $this->assertSame(['checking_sent', 0, 25, '+998900000001', 'Drivers'], [
            $seen[0]['doing'],
            $seen[0]['step']['done'],
            $seen[0]['step']['size'],
            $seen[0]['account'],
            $seen[0]['group'],
        ]);
        $this->assertSame(24, end($seen)['step']['done']);

        /* Written 20, then 5: each part shows on the page as soon as it is checked. */
        $this->assertSame(
            [[20, 20, 25], [5, 25, 25]],
            TelegramGroupInviteLog::query()->where('event', TelegramGroupInviteLog::EVENT_CHECK)->orderBy('id')->get()
                ->map(fn ($log) => [$log->context['size'], $log->context['done'], $log->context['of']])
                ->all(),
        );
    }

    public function test_the_log_of_the_latest_run_is_read_with_the_runs_to_pick_from(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(1801, 'One'));

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        $this->service->run();
        $this->service->run(checkOnly: true);

        $json = $this->app->make(GroupInviteController::class)->logs(request())->getData(true);

        $this->assertCount(2, $json['runs']);
        $this->assertTrue($json['runs'][0]['check_only']);
        $this->assertSame($json['runs'][0]['run_id'], $json['run_id']);
        $this->assertSame(['finished', 'skipped', 'started'], array_column($json['lines'], 'event'));

        $first = $this->app->make(GroupInviteController::class)
            ->logs(request()->merge(['run_id' => $json['runs'][1]['run_id']]))
            ->getData(true);

        $batch = collect($first['lines'])->firstWhere('event', TelegramGroupInviteLog::EVENT_CALL);
        /* The join told the group's title. */
        $this->assertSame(['+998900000001', 'Drivers', 1], [$batch['account'], $batch['group'], $batch['context']['invited']]);
    }

    public function test_the_page_shows_how_each_account_stands_and_resume_clears_it(): void
    {
        $account = TelegramAccount::query()->find(1);
        $settings = $this->app->make(GroupInviteSettings::class);
        $config = $settings->save([...$settings->current(), 'warm_up' => false]);

        $this->service->spamLimited($account, $config, 'PEER_FLOOD');
        $this->person(901, 'Private')->update(['can_add_to_group' => false]);

        $controller = $this->app->make(GroupInviteAccountController::class);
        $json = $controller->index(new Request)->getData(true);
        $row = collect($json['accounts'])->firstWhere('id', 1);

        $this->assertSame(GroupInviteService::KIND_SPAM, $row['rest_kind']);
        $this->assertNotNull($row['rest_until']);
        $this->assertTrue($row['cap_lowered']);
        $this->assertSame(40, $row['cap']);
        $this->assertSame(1, $this->app->make(GroupInviteController::class)->show(new Request)->getData(true)['base']['cannot']);

        $controller->enable($account);
        $row = collect($controller->index(new Request)->getData(true)['accounts'])->firstWhere('id', 1);

        $this->assertNull($row['rest_until']);
        $this->assertFalse($row['cap_lowered']);
    }

    public function test_the_page_tells_how_each_account_adds_in_the_last_days(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $tried = function (int $accountId, int $from, int $count, string $status, Carbon $at) use ($group): void {
            foreach (range($from, $from + $count - 1) as $id) {
                TelegramGroupInvite::query()->create([
                    'invite_group_id' => $group->id,
                    'scraped_user_id' => $this->person($id, "P{$id}")->id,
                    'telegram_account_id' => $accountId,
                    'status' => $status,
                    'attempted_at' => $at,
                ]);
            }
        };

        /* Account 1 lately: 2 in, 30 quietly left out, 1 not looked up yet. Its good start a week ago does not count. */
        $tried(1, 5001, 2, TelegramGroupInvite::STATUS_INVITED, now()->subDay());
        $tried(1, 5101, 30, TelegramGroupInvite::STATUS_NOT_ADDED, now()->subDays(2));
        $tried(1, 5201, 1, TelegramGroupInvite::STATUS_SENT, now()->subHour());
        $tried(1, 5301, 20, TelegramGroupInvite::STATUS_INVITED, now()->subDays(7));
        /* Account 2: one added who left since, one refused by privacy. */
        $tried(2, 5401, 1, TelegramGroupInvite::STATUS_LEFT, now()->subHours(5));
        $tried(2, 5501, 1, TelegramGroupInvite::STATUS_FAILED, now()->subHours(5));

        $json = $this->app->make(GroupInviteAccountController::class)->index(new Request)->getData(true);
        $rows = collect($json['accounts'])->keyBy('id');

        $this->assertSame(GroupInviteAccountController::RECENT_DAYS, $json['recent_days']);
        $this->assertSame(['tried' => 32, 'added' => 2, 'not_added' => 30], $rows[1]['recent']);
        $this->assertSame(22, $rows[1]['added']);
        $this->assertSame(['tried' => 2, 'added' => 1, 'not_added' => 0], $rows[2]['recent']);

        /* For the tables by country and by age. */
        $this->assertSame(['code' => '998', 'region' => 'UZ'], $rows[1]['country']);
        $this->assertSame([9001, 'lt1'], [$rows[1]['telegram_user_id'], $rows[1]['age']]);
        $this->assertSame(AccountAge::bands(), $json['age_bands']);
    }

    public function test_the_ranking_counts_each_accounts_people_day_by_day_and_how_often_telegram_stopped_it(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $tried = function (int $accountId, int $from, int $count, string $status, Carbon $at) use ($group): void {
            foreach (range($from, $from + $count - 1) as $id) {
                TelegramGroupInvite::query()->create([
                    'invite_group_id' => $group->id,
                    'scraped_user_id' => $this->person($id, "P{$id}")->id,
                    'telegram_account_id' => $accountId,
                    'status' => $status,
                    'attempted_at' => $at,
                ]);
            }
        };

        /* Account 1: today 3 in (one left since) and 1 quietly left out; two days ago 2 in, 1 refused. Not looked up yet and before the period - not counted. */
        $tried(1, 6001, 2, TelegramGroupInvite::STATUS_INVITED, now()->startOfDay()->addHour());
        $tried(1, 6011, 1, TelegramGroupInvite::STATUS_LEFT, now()->startOfDay()->addHour());
        $tried(1, 6021, 1, TelegramGroupInvite::STATUS_NOT_ADDED, now()->startOfDay()->addHour());
        $tried(1, 6031, 2, TelegramGroupInvite::STATUS_INVITED, now()->subDays(2));
        $tried(1, 6041, 1, TelegramGroupInvite::STATUS_FAILED, now()->subDays(2));
        $tried(1, 6051, 1, TelegramGroupInvite::STATUS_SENT, now()->subHour());
        $tried(1, 6061, 9, TelegramGroupInvite::STATUS_INVITED, now()->subDays(10));
        /* Account 2: one already in the group. */
        $tried(2, 6101, 1, TelegramGroupInvite::STATUS_ALREADY, now()->subDay());

        $stop = fn (int $accountId, string $event, array $context) => TelegramGroupInviteLog::query()->create([
            'run_id' => 'r1',
            'telegram_account_id' => $accountId,
            'event' => $event,
            'message' => 'x',
            'context' => $context,
        ]);

        $stop(1, 'flood', ['kind' => 'wait', 'rpc' => 'FLOOD_WAIT_3458', 'seconds' => 3496]);
        $stop(1, 'flood', ['kind' => 'wait', 'rpc' => 'FLOOD_WAIT_61', 'seconds' => 90]);
        $stop(1, 'flood', ['kind' => 'spam', 'rpc' => 'PEER_FLOOD']);
        $stop(1, 'rest', ['kind' => 'empty', 'rpc' => 'NOBODY_ADDED']);
        $stop(1, 'flood', ['kind' => 'wait', 'seconds' => 80000])->forceFill(['created_at' => now()->subDays(10)])->save();

        $json = $this->app->make(GroupInviteRankingController::class)
            ->show(Request::create('/', 'GET', ['days' => 7]))
            ->getData(true);
        $rows = collect($json['accounts'])->keyBy('id');

        $this->assertSame(7, $json['period']['days']);
        $this->assertCount(7, $json['dates']);
        $this->assertSame(now()->toDateString(), $json['dates'][6]);

        $one = $rows[1];
        $this->assertSame([7, 5, 1, 1, 0], [$one['tried'], $one['added'], $one['not_added'], $one['failed'], $one['already']]);
        $this->assertSame([0, 0, 0, 0, 2, 0, 3], $one['added_by_day']);
        $this->assertSame([0, 0, 0, 0, 3, 0, 4], $one['tried_by_day']);
        $this->assertSame([2, 3496, 1], [$one['floods'], $one['flood_max'], $one['peer_floods']]);
        $this->assertSame(['code' => '998', 'region' => 'UZ'], $one['country']);
        $this->assertSame([9001, 'lt1'], [$one['telegram_user_id'], $one['age']]);

        $this->assertSame([1, 0, 1], [$rows[2]['tried'], $rows[2]['added'], $rows[2]['already']]);
        $this->assertSame([0, 0, 0], [$rows[2]['floods'], $rows[2]['flood_max'], $rows[2]['peer_floods']]);

        /* An unknown period falls back to a week. */
        $other = $this->app->make(GroupInviteRankingController::class)
            ->show(Request::create('/', 'GET', ['days' => 5]))
            ->getData(true);
        $this->assertSame(7, $other['period']['days']);
    }

    public function test_the_day_is_the_ideal_one_and_its_progress_is_the_calls_made_out_of_those_due(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-05 12:00:00'));

        $this->app->make(GroupInviteSettings::class)->save([
            ...$this->app->make(GroupInviteSettings::class)->current(),
            'enabled' => true,
            'schedule_at' => '05:00',
            'runs_per_day' => 4,
            'batch_size' => 3,
            'batches_per_day' => 10,
            'warm_up' => false,
            'excluded_accounts' => [],
        ]);
        DB::table('telegram_accounts')->insert(['id' => 3, 'phone' => '+998900000003', 'telegram_user_id' => 9003, 'session_path' => '/sessions/3']);

        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $calls = function (int $accountId, int $count): void {
            foreach (range(1, $count) as $i) {
                TelegramGroupInviteLog::query()->create(['run_id' => 'r', 'telegram_account_id' => $accountId, 'event' => TelegramGroupInviteLog::EVENT_CALL, 'message' => 'x']);
            }
        };
        $tried = function (int $accountId, int $from, int $count, string $status) use ($group): void {
            foreach (range($from, $from + $count - 1) as $id) {
                TelegramGroupInvite::query()->create([
                    'invite_group_id' => $group->id,
                    'scraped_user_id' => $this->person($id, "P{$id}")->id,
                    'telegram_account_id' => $accountId,
                    'status' => $status,
                    'attempted_at' => now()->subHour(),
                ]);
            }
        };

        /* #1: 5 of its 10 calls. */
        $calls(1, 5);
        $tried(1, 7001, 4, TelegramGroupInvite::STATUS_INVITED);
        $tried(1, 7011, 8, TelegramGroupInvite::STATUS_NOT_ADDED);
        /* #2: its cap lowered to 4 after PEER_FLOOD and resting now; 6 calls count as the 4 due. */
        $calls(2, 6);
        $tried(2, 7101, 6, TelegramGroupInvite::STATUS_INVITED);
        TelegramAccountProcess::query()->create([
            'telegram_account_id' => 2,
            'process' => ProcessEnum::GroupInvite->value,
            'meta' => ['cap' => 4, 'rest_until' => now()->setTime(18, 0)->toIso8601String(), 'rest_kind' => 'wait'],
        ]);
        /* #3: switched off for the invites - still in the ideal day, none of its calls made. */
        TelegramAccountProcess::query()->create(['telegram_account_id' => 3, 'process' => ProcessEnum::GroupInvite->value, 'is_available' => false]);

        $config = $this->app->make(GroupInviteSettings::class)->current();
        $day = $this->app->make(\App\Application\Telegram\Services\GroupInviteDayProgress::class)->today($config);

        $this->assertSame(['max' => 72, 'due' => 24, 'made' => 9, 'tried' => 18, 'added' => 10, 'accounts' => 3, 'batch_size' => 3], $day);

        /* The page reads it without moving anybody's cap. */
        $json = $this->app->make(GroupInviteController::class)->show(new Request)->getData(true);

        $this->assertSame(72, $json['progress']['max']);
        $this->assertSame(4, TelegramAccountProcess::query()->where('telegram_account_id', 2)->value('meta')['cap']);

        Carbon::setTestNow();
    }

    public function test_an_accounts_country_is_told_by_its_calling_code_and_its_age_by_its_telegram_id(): void
    {
        $this->assertSame(['code' => '998', 'region' => 'UZ'], PhoneCountry::of('+998 88 400 02 48'));
        $this->assertSame(['code' => '90', 'region' => 'TR'], PhoneCountry::of('+90 539 193 72 69'));
        $this->assertSame(['code' => '93', 'region' => 'AF'], PhoneCountry::of('+937 446 833 59'));
        $this->assertSame(['code' => '98', 'region' => 'IR'], PhoneCountry::of('989909316453'));
        $this->assertSame(['code' => '91', 'region' => 'IN'], PhoneCountry::of('+917 083 794 864'));
        $this->assertSame(['code' => '1', 'region' => 'US'], PhoneCountry::of('+1 307 414 3326'));
        $this->assertSame(['code' => '77', 'region' => 'KZ'], PhoneCountry::of('+77011234567'));
        $this->assertSame(['code' => '7', 'region' => 'RU'], PhoneCountry::of('+79161234567'));
        $this->assertSame(['code' => '888', 'region' => null], PhoneCountry::of('+888 0123 4567'));
        $this->assertNull(PhoneCountry::of(null));
        $this->assertNull(PhoneCountry::of('+0 12'));

        $this->assertSame('lt1', AccountAge::band(123_456_789));
        $this->assertSame('b1_5', AccountAge::band(1_987_654_321));
        $this->assertSame('b5_6', AccountAge::band(5_123_456_789));
        $this->assertSame('b7_8', AccountAge::band('7712345678'));
        $this->assertSame('b8', AccountAge::band(8_100_000_000));
        $this->assertSame(AccountAge::UNKNOWN, AccountAge::band(null));
        $this->assertSame('unknown', collect(AccountAge::bands())->last());
    }

    public function test_a_link_is_stored_once_without_the_host(): void
    {
        $this->assertSame('drivers', TelegramInviteGroup::normalizeLink('https://t.me/drivers'));
        $this->assertSame('+AbCd', TelegramInviteGroup::normalizeLink('https://t.me/+AbCd'));

        $group = TelegramInviteGroup::query()->create([
            'link' => TelegramInviteGroup::normalizeLink('@drivers'),
        ]);

        $again = TelegramInviteGroup::query()->firstOrCreate([
            'link' => TelegramInviteGroup::normalizeLink('t.me/drivers'),
        ]);

        $this->assertSame($group->id, $again->id);
        $this->assertSame(1, TelegramInviteGroup::query()->count());
    }

    public function test_a_deleted_group_is_archived_with_its_history_and_comes_back_when_added_again(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $added = $this->person(2101, 'Added'));

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        $this->service->run();
        $this->assertCount(1, $calls);

        $groups = $this->app->make(GroupInviteGroupController::class);
        $groups->destroy($group);

        /* Archived, not gone: the person's row in it stays. */
        $this->assertSame(0, TelegramInviteGroup::query()->count());
        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, $this->inviteOf($added)->status);

        $listed = collect($groups->index(new Request)->getData(true)['groups'])->firstWhere('id', $group->id);
        $this->assertNotNull($listed['archived_at']);
        $this->assertSame(1, $listed['added']);

        /* An archived group is not invited into. */
        $this->hold(1, $this->person(2102, 'New'));
        $this->service->run();
        $this->assertCount(1, $calls);

        /* The same link added again brings it back, and nobody is tried a second time for it. */
        $response = $groups->store(request()->merge(['link' => 'https://t.me/drivers']));
        $this->assertSame($group->id, $response->getData(true)['data']['id']);
        $this->assertSame(1, TelegramInviteGroup::query()->count());

        $this->service->run();

        $this->assertCount(2, $calls);
        $this->assertSame([2102], $calls[1]);
    }

    public function test_people_added_before_go_first_and_the_proven_audience_takes_only_them(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $this->hold(1, $this->person(2201, 'Unknown'));
        $this->hold(1, $proven = $this->person(2202, 'Proven'));
        $this->hold(1, $junk = $this->person(2203, 'Junk'));

        $proven->update(['can_add_to_group' => true]);
        $junk->update(['can_add_to_group' => false, 'add_to_group_error' => 'USER_PRIVACY_RESTRICTED']);

        $group = TelegramInviteGroup::query()->firstOrFail();
        $this->assertSame([2202, 2201], $this->service->candidates(TelegramAccount::query()->find(1), $group, 10)->pluck('telegram_user_id')->all());

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        $settings = $this->app->make(GroupInviteSettings::class);
        $settings->save([...$settings->current(), 'audience' => GroupInviteSettings::AUDIENCE_PROVEN]);

        $this->service->run();

        $this->assertSame([[2202]], $calls->getArrayCopy());
    }

    public function test_whoever_an_account_added_before_is_invited_again_by_it_and_its_other_contacts_follow(): void
    {
        $old = TelegramInviteGroup::query()->create(['link' => 'old', 'is_active' => false]);
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        [$one, $two] = [TelegramAccount::query()->find(1), TelegramAccount::query()->find(2)];

        /* Still in the old group: who left it is not invited anywhere (2026-11-18). */
        $added = function (TelegramScrapedUser $person, int $account, string $status = TelegramGroupInvite::STATUS_INVITED) use ($old): void {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $old->id,
                'scraped_user_id' => $person->id,
                'telegram_account_id' => $account,
                'status' => $status,
                'attempted_at' => now()->subDay(),
            ]);
            $person->update(['can_add_to_group' => true]);
        };

        /* Account 1's contacts: one it added, one account 2 added (by @username), one nobody added yet. */
        $this->hold(1, $own = $this->person(2501, 'Own'));
        $this->hold(1, $theirs = $this->person(2502, 'Theirs', false, 'theirs'));
        $this->hold(1, $this->person(2503, 'Fresh'));
        $added($own, 1);
        $added($theirs, 2, TelegramGroupInvite::STATUS_INVITED);

        /* Its own proven first, then the rest of its contacts; account 2's person waits for account 2. */
        $this->assertSame([2501, 2503], $this->service->candidates($one, $group, 10)->pluck('telegram_user_id')->all());
        $this->assertSame([2502], $this->service->usernameCandidates($two, $group, 10)->pluck('telegram_user_id')->all());
        $this->assertSame([], $this->service->usernameCandidates($one, $group, 10)->pluck('telegram_user_id')->all());

        /* Account 2 is taken out of the invites (its session died): its people are anybody's. */
        TelegramAccountProcess::query()->create([
            'telegram_account_id' => 2,
            'process' => ProcessEnum::GroupInvite->value,
            'is_available' => false,
            'disabled_reason' => 'AUTH_KEY_UNREGISTERED',
        ]);
        $this->service->run(checkOnly: true);

        $this->assertSame([2501, 2502, 2503], $this->service->candidates($one, $group, 10)->pluck('telegram_user_id')->all());
    }

    public function test_proven_is_only_whom_our_call_added(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $row = fn (TelegramScrapedUser $person, string $status) => TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $person->id,
            'telegram_account_id' => 1,
            'status' => $status,
            'attempted_at' => now(),
        ]);

        $added = $this->person(2601, 'Added');
        $left = $this->person(2602, 'Left');
        $notAdded = $this->person(2603, 'NotAdded');
        $already = $this->person(2604, 'Already');
        $noRow = $this->person(2605, 'NoRow');
        $refused = $this->person(2606, 'Refused');

        foreach ([$added, $left, $notAdded, $already, $noRow] as $person) {
            $person->update(['can_add_to_group' => true]);
        }
        $refused->update(['can_add_to_group' => false, 'add_to_group_error' => 'USER_PRIVACY_RESTRICTED']);

        $row($added, TelegramGroupInvite::STATUS_INVITED);
        $row($left, TelegramGroupInvite::STATUS_LEFT);
        $row($notAdded, TelegramGroupInvite::STATUS_NOT_ADDED);
        $row($already, TelegramGroupInvite::STATUS_ALREADY);
        $row($refused, TelegramGroupInvite::STATUS_FAILED);

        (include database_path('migrations/2026_11_04_100000_proven_only_if_added_telegram_group_invites.php'))->up();

        $flags = TelegramScrapedUser::query()->orderBy('telegram_user_id')->pluck('can_add_to_group', 'telegram_user_id')->all();
        $this->assertSame([2601 => true, 2602 => true, 2603 => null, 2604 => null, 2605 => null, 2606 => false], $flags);
    }

    public function test_the_base_tells_who_can_who_cannot_who_was_tried_and_who_not_yet(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $this->person(2301, 'Can')->update(['can_add_to_group' => true]);
        $this->person(2302, 'Cannot')->update(['can_add_to_group' => false, 'add_to_group_error' => 'USER_PRIVACY_RESTRICTED']);

        TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $this->person(2303, 'Tried')->id,
            'telegram_account_id' => 1,
            'status' => TelegramGroupInvite::STATUS_NOT_ADDED,
            'error' => GroupInviteService::NOT_IN_GROUP,
            'attempted_at' => now(),
        ]);

        $this->hold(1, $this->person(2304, 'Contact'));
        $this->person(2305, 'Named', username: 'named');
        $this->person(2306, 'Nobody');
        $this->person(2307, 'Bot', bot: true);
        /* One of our own accounts is never in the base. */
        $this->person(9001, 'Ours');

        $base = $this->app->make(GroupInviteBase::class);
        $config = $this->app->make(GroupInviteSettings::class)->current();

        $this->assertSame([
            'total' => 6,
            'processed' => 3,
            'can' => 1,
            'cannot' => 1,
            'tried' => 1,
            'untried' => 3,
            'untried_reachable' => 2,
            'untried_unreachable' => 1,
            'green' => 0,
            'red' => 0,
            'unchecked' => 6,
        ], $base->counts($config));

        /* For the group: the one added before, and the two never tried an account can reach. */
        $this->assertSame(['proven' => 0, 'other' => 2], $base->queue($group, $config));

        $people = $this->app->make(GroupInvitePeopleController::class);
        $tried = $people->index(Request::create('/', 'GET', ['flag' => 'tried']))->getData(true);

        $this->assertSame(1, $people->index(Request::create('/', 'GET', ['flag' => 'tried', 'part' => 'total']))->getData(true)['total']);
        $this->assertSame('tried', $tried['data'][0]['flag']);
        /* A group without a title yet is shown by its link. */
        $this->assertSame([TelegramGroupInvite::STATUS_NOT_ADDED, 'drivers'], [$tried['data'][0]['groups'][0]['status'], $tried['data'][0]['groups'][0]['title']]);

        $unreachable = $people->index(Request::create('/', 'GET', ['flag' => 'untried', 'reach' => 'unreachable']))->getData(true);
        $this->assertSame([2306], array_column($unreachable['data'], 'telegram_user_id'));
    }

    public function test_who_left_looks_up_everybody_added_and_marks_those_gone(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $addedAt = now()->subDays(7);

        foreach ([2401, 2402, 2403] as $id) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => 1,
                'status' => TelegramGroupInvite::STATUS_INVITED,
                'attempted_at' => $addedAt,
                'checked_at' => $addedAt,
            ]);
        }

        /* Looked up an hour ago: not again. */
        TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $this->person(2404, 'Fresh')->id,
            'telegram_account_id' => 1,
            'status' => TelegramGroupInvite::STATUS_INVITED,
            'attempted_at' => $addedAt,
            'checked_at' => now()->subHour(),
        ]);

        $this->hold(1, $this->person(2405, 'Untried'));

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => match ($id) {
                2401 => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => $addedAt->timestamp]],
                2402 => throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, ''),
                2403 => ['participant' => ['_' => 'channelParticipantLeft', 'peer' => $id]],
            },
        );

        $totals = $this->service->run(whoLeft: true);

        $this->assertCount(0, $calls);
        $this->assertSame([2401, 2402, 2403], $this->checks->getArrayCopy());
        $this->assertSame([1, 2], [$totals['stayed'], $totals['left']]);

        $rows = TelegramGroupInvite::query()->with('user')->get()->keyBy(fn ($row) => $row->user->telegram_user_id);

        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, $rows[2401]->status);
        $this->assertTrue($rows[2401]->checked_at->isToday());
        $this->assertSame([TelegramGroupInvite::STATUS_LEFT, TelegramGroupInvite::STATUS_LEFT], [$rows[2402]->status, $rows[2403]->status]);
        $this->assertNotNull($rows[2402]->left_at);
        $this->assertNull($rows[2404]->left_at);

        /* The groups page: added stays 4, of them 2 left. */
        $listed = collect($this->app->make(GroupInviteGroupController::class)->index(new Request)->getData(true)['groups'])->sole();
        $this->assertSame([4, 2, 2], [$listed['added'], $listed['invited'], $listed['left']]);
        $this->assertNotNull($listed['left_checked_at']);

        $overview = $this->app->make(GroupInviteController::class)->show(new Request)->getData(true);
        $this->assertSame(2, $overview['last_left_check']['left']);
    }

    public function test_who_left_reads_the_members_list_once_and_brings_back_who_returned(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $addedAt = now()->subDays(7);

        /* telegram id => the account that added them, where they stand */
        $tries = [
            2501 => [1, TelegramGroupInvite::STATUS_INVITED],
            2502 => [1, TelegramGroupInvite::STATUS_INVITED],
            2503 => [1, TelegramGroupInvite::STATUS_LEFT],
            2504 => [1, TelegramGroupInvite::STATUS_LEFT],
            2505 => [2, TelegramGroupInvite::STATUS_INVITED],
            2506 => [2, TelegramGroupInvite::STATUS_INVITED],
        ];

        foreach ($tries as $id => [$accountId, $status]) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => $accountId,
                'status' => $status,
                'attempted_at' => $addedAt,
                /* Looked up an hour ago: the list does not wait for that. */
                'checked_at' => $id === 2506 ? now()->subHour() : $addedAt,
                'left_at' => $status === TelegramGroupInvite::STATUS_LEFT ? $addedAt : null,
            ]);
        }

        /* 450 people, three pages: ours on the last one. */
        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            list: [...range(30000, 30446), 2501, 2503, 2505],
        );

        $totals = $this->service->run(whoLeft: true);

        $this->assertCount(0, $calls);
        $this->assertSame([], $this->checks->getArrayCopy());
        $this->assertSame([1, 2, 2, 1], [$totals['accounts'], $totals['stayed'], $totals['left'], $totals['back']]);

        $rows = TelegramGroupInvite::query()->with('user')->get()->keyBy(fn ($row) => $row->user->telegram_user_id);

        /* On the list: in, whichever account added them. */
        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, $rows[2501]->status);
        $this->assertTrue($rows[2505]->checked_at->isToday());

        /* Off the list: left. */
        $this->assertSame([TelegramGroupInvite::STATUS_LEFT, TelegramGroupInvite::STATUS_LEFT], [$rows[2502]->status, $rows[2506]->status]);
        $this->assertTrue($rows[2502]->left_at->isToday());

        /* Left and on the list again: back in. Left and still off it: as it was. */
        $this->assertSame([TelegramGroupInvite::STATUS_INVITED, null], [$rows[2503]->status, $rows[2503]->left_at]);
        $this->assertSame(TelegramGroupInvite::STATUS_LEFT, $rows[2504]->status);
        $this->assertSame($addedAt->toDateString(), $rows[2504]->left_at->toDateString());

        $line = TelegramGroupInviteLog::query()->where('event', TelegramGroupInviteLog::EVENT_CHECK)->sole();
        $this->assertSame(['left', true, true, 450, 450], [
            $line->context['mode'],
            $line->context['list'],
            $line->context['whole'],
            $line->context['read'],
            $line->context['members'],
        ]);

        $listed = collect($this->app->make(GroupInviteGroupController::class)->index(new Request)->getData(true)['groups'])->sole();
        $this->assertSame([6, 3, 3], [$listed['added'], $listed['invited'], $listed['left']]);
        $this->assertNotNull($listed['left_checked_at']);
    }

    public function test_a_members_list_given_in_part_settles_who_is_on_it_and_looks_the_rest_up_one_by_one(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $addedAt = now()->subDays(7);

        foreach ([2601 => TelegramGroupInvite::STATUS_INVITED, 2602 => TelegramGroupInvite::STATUS_INVITED, 2603 => TelegramGroupInvite::STATUS_LEFT] as $id => $status) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => 1,
                'status' => $status,
                'attempted_at' => $addedAt,
                'checked_at' => $addedAt,
                'left_at' => $status === TelegramGroupInvite::STATUS_LEFT ? $addedAt : null,
            ]);
        }

        /* The group has 500, its list shows 3 (members hidden): nobody off it is taken for gone. */
        $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            list: [2601, 2603, 40000],
            members: 500,
        );

        $totals = $this->service->run(whoLeft: true);

        $this->assertSame([2602], $this->checks->getArrayCopy());
        $this->assertSame([1, 1, 1], [$totals['stayed'], $totals['left'], $totals['back']]);

        $rows = TelegramGroupInvite::query()->with('user')->get()->keyBy(fn ($row) => $row->user->telegram_user_id);

        $this->assertSame(
            [TelegramGroupInvite::STATUS_INVITED, TelegramGroupInvite::STATUS_LEFT, TelegramGroupInvite::STATUS_INVITED],
            [$rows[2601]->status, $rows[2602]->status, $rows[2603]->status],
        );

        $line = TelegramGroupInviteLog::query()
            ->where('event', TelegramGroupInviteLog::EVENT_CHECK)
            ->get()
            ->first(fn ($line) => ! empty($line->context['list']));

        $this->assertSame([false, 3, 500, 1], [$line->context['whole'], $line->context['read'], $line->context['members'], $line->context['unchecked']]);
    }

    public function test_an_invite_run_reads_who_left_before_it_invites_and_when_it_is_done(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $addedAt = now()->subDays(7);

        foreach ([2701, 2702] as $id) {
            TelegramGroupInvite::query()->create([
                'invite_group_id' => $group->id,
                'scraped_user_id' => $this->person($id, "P{$id}")->id,
                'telegram_account_id' => 1,
                'status' => TelegramGroupInvite::STATUS_INVITED,
                'attempted_at' => $addedAt,
                'checked_at' => $addedAt,
            ]);
        }

        $this->hold(1, $this->person(2703, 'New'));

        /* 2702 is gone; 2703 is on the list once the run has added them. */
        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            list: [2701, 2703],
        );

        $totals = $this->service->run();

        $this->assertSame([[2703]], $calls->getArrayCopy());
        $this->assertSame([1, 1, 0], [$totals['invited'], $totals['left'], $totals['stayed']]);

        $rows = TelegramGroupInvite::query()->with('user')->get()->keyBy(fn ($row) => $row->user->telegram_user_id);
        $this->assertSame(
            [TelegramGroupInvite::STATUS_INVITED, TelegramGroupInvite::STATUS_LEFT, TelegramGroupInvite::STATUS_INVITED],
            [$rows[2701]->status, $rows[2702]->status, $rows[2703]->status],
        );
        $this->assertTrue($rows[2703]->checked_at->isToday());

        $auto = TelegramGroupInviteLog::query()
            ->where('event', TelegramGroupInviteLog::EVENT_CHECK)
            ->orderBy('id')
            ->get()
            ->filter(fn ($line) => isset($line->context['auto']))
            ->map(fn ($line) => [$line->context['auto'], $line->context['left'], $line->context['stayed']])
            ->values()
            ->all();

        $this->assertSame([['before', 1, 1], ['after', 0, 2]], $auto);

        /* The overview's last "who left" is the one after the run. */
        $overview = $this->app->make(GroupInviteController::class)->show(new Request)->getData(true);
        $this->assertSame([0, 2], [$overview['last_left_check']['left'], $overview['last_left_check']['stayed']]);
    }

    public function test_the_report_api_answers_only_to_its_token_and_shows_no_phone(): void
    {
        $url = '/api/telegram/report/group-invites';
        $token = str_repeat('a1', 20);

        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $this->hold(1, $this->person(2901, 'One'));
        $this->hold(1, $this->person(2902, 'Two'));

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $this->service->run();

        /* No token in .env: the address does not exist. */
        config(['services.telegram.report_token' => null]);
        $this->getJson($url, ['Authorization' => "Bearer {$token}"])->assertNotFound();

        /* Too short to count as one. */
        config(['services.telegram.report_token' => 'short']);
        $this->getJson($url, ['Authorization' => 'Bearer short'])->assertNotFound();

        config(['services.telegram.report_token' => $token]);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url, ['Authorization' => 'Bearer ' . strrev($token)])->assertNotFound();

        $response = $this->getJson("{$url}?days=2&lines=50", ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertStringNotContainsString('998900000001', $response->getContent());
        $this->assertSame('invite', $response->json('runs.0.mode'));
        $this->assertSame([1, 1, 2], [
            $response->json('runs.0.accounts.0.account_id'),
            $response->json('runs.0.accounts.0.calls'),
            $response->json('runs.0.accounts.0.added'),
        ]);
        $this->assertSame(2, $response->json('hours.0.added'));

        $accounts = collect($response->json('accounts'))->keyBy('id');
        /* The heavy parts only when asked for. */
        $this->assertSame([null, null, 1], [$accounts[1]['contacts'], $accounts[1]['contacts_untried'], $accounts[1]['calls_today']]);
        $this->assertNull($response->json('history'));

        $response = $this->getJson("{$url}?days=2&lines=50&full=1", ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertStringNotContainsString('998900000001', $response->getContent());

        $accounts = collect($response->json('accounts'))->keyBy('id');
        $this->assertSame([2, 0, 1], [$accounts[1]['contacts'], $accounts[1]['contacts_untried'], $accounts[1]['calls_today']]);
        $this->assertSame(0, $accounts[2]['contacts']);

        /* The other header works as well. */
        $this->getJson($url, ['X-Report-Token' => $token])->assertOk();
    }

    public function test_the_report_tells_what_people_left_out_once_get_on_the_next_try(): void
    {
        Carbon::setTestNow('2026-11-04 11:00:00');

        $old = TelegramInviteGroup::query()->create(['link' => 'old', 'is_active' => false]);
        $new = TelegramInviteGroup::query()->create(['link' => 'new', 'is_active' => true]);
        [$p1, $p2, $p3, $p4, $p5] = collect(range(1, 5))->map(fn (int $i) => $this->person(4100 + $i, "P{$i}"))->all();

        $try = fn (TelegramInviteGroup $group, TelegramScrapedUser $person, int $account, string $status, string $at) => DB::table('telegram_group_invites')->insert([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $person->id,
            'telegram_account_id' => $account,
            'status' => $status,
            'via' => 'contact',
            'attempted_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        /* Yesterday, the old group: p1 added, p2 and p3 left out. */
        $try($old, $p1, 1, TelegramGroupInvite::STATUS_LEFT, '2026-11-03 10:00:00');
        $try($old, $p2, 2, TelegramGroupInvite::STATUS_NOT_ADDED, '2026-11-03 10:00:00');
        $try($old, $p3, 2, TelegramGroupInvite::STATUS_NOT_ADDED, '2026-11-03 10:00:00');

        /* Today, the new group: account 1 adds whomever it tries, account 2 nobody. */
        $try($new, $p1, 2, TelegramGroupInvite::STATUS_NOT_ADDED, '2026-11-04 10:00:00');
        $try($new, $p2, 1, TelegramGroupInvite::STATUS_INVITED, '2026-11-04 10:00:00');
        $try($new, $p3, 2, TelegramGroupInvite::STATUS_NOT_ADDED, '2026-11-04 10:01:00');
        $try($new, $p4, 2, TelegramGroupInvite::STATUS_NOT_ADDED, '2026-11-04 10:02:00');
        $try($new, $p5, 1, TelegramGroupInvite::STATUS_INVITED, '2026-11-04 10:03:00');

        $history = $this->app->make(\App\Application\Telegram\Services\GroupInviteReport::class)->build(1, 0, full: true)['history'];

        $here = $history['current_group'];
        $this->assertSame([$new->id, 5, 2, 3], [$here['group_id'], $here['total']['tried'], $here['total']['added'], $here['total']['not_added']]);
        $this->assertSame([1, 0, 1], [$here['total']['by_elsewhere']['added']['tried'], $here['total']['by_elsewhere']['added']['added'], $here['total']['by_elsewhere']['added']['not_added']]);
        $this->assertSame([2, 1, 1], [$here['total']['by_elsewhere']['not_added']['tried'], $here['total']['by_elsewhere']['not_added']['added'], $here['total']['by_elsewhere']['not_added']['not_added']]);
        $this->assertSame([2, 1, 1], [$here['total']['by_elsewhere']['new']['tried'], $here['total']['by_elsewhere']['new']['added'], $here['total']['by_elsewhere']['new']['not_added']]);

        $accounts = collect($here['accounts'])->keyBy('account_id');
        $this->assertSame([3, 0, 3], [$accounts[2]['tried'], $accounts[2]['added'], $accounts[2]['not_added']]);
        $this->assertSame([1, 1, 1], [$accounts[2]['by_elsewhere']['added']['not_added'], $accounts[2]['by_elsewhere']['not_added']['not_added'], $accounts[2]['by_elsewhere']['new']['not_added']]);
        $this->assertSame([2, 2], [$accounts[1]['tried'], $accounts[1]['added']]);

        /* p2 left out, then added by an account that added somebody else that day; p3 left out twice, the second time by one that added nobody. */
        $second = $history['second_try'];
        $this->assertSame(2, $second['not_added']['tries']);
        $this->assertSame(1, $second['not_added']['working']['added']);
        $this->assertSame(1, $second['not_added']['quiet']['not_added']);
        $this->assertSame([1, 1], [$second['added']['tries'], $second['added']['quiet']['not_added']]);
    }

    public function test_one_accounts_channel_invalid_on_a_call_does_not_switch_a_known_group_off(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $this->hold(1, $this->person(3101, 'One'));
        $this->hold(2, $this->person(3102, 'Two'));

        /* Whichever account calls first has a stale session; the other one adds. */
        $first = true;
        $calls = $this->fakeTelegram(invite: function (array $users) use (&$first) {
            if ($first) {
                $first = false;

                throw RPCErrorException::make('CHANNEL_INVALID', 400, '');
            }

            return $this->added($users);
        });

        $this->service->run();

        $this->assertCount(2, $calls);
        $this->assertTrue($group->fresh()->is_active);
        $this->assertFalse(TelegramGroupInviteLog::query()->where('context->reason', 'group_off')->exists());
        $this->assertTrue(TelegramGroupInviteLog::query()->where('context->reason', 'denied')->where('context->rpc', 'CHANNEL_INVALID')->exists());

        /* The first account's person is given back for another account; the second's is in. */
        $this->assertSame([TelegramGroupInvite::STATUS_INVITED], TelegramGroupInvite::query()->pluck('status')->all());
    }

    public function test_a_full_group_is_switched_off_whoever_finds_it_full(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'telegram_chat_id' => -1000000000777, 'is_active' => true]);
        $this->hold(1, $this->person(3201, 'One'));

        $this->fakeTelegram(invite: fn (array $users) => throw RPCErrorException::make('USERS_TOO_MUCH', 400, ''));

        $this->service->run();

        $this->assertFalse($group->fresh()->is_active);
        $this->assertSame('USERS_TOO_MUCH', $group->fresh()->last_error);
    }

    public function test_an_account_a_dead_run_left_busy_is_freed_by_the_next_run(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $person = $this->person(3001, 'Waiting');
        $this->hold(2, $person);

        /* A run killed in the middle never gave account 2 back. */
        DB::table('telegram_account_processes')->insert([
            'telegram_account_id' => 2,
            'process' => ProcessEnum::GroupInvite->value,
            'is_available' => true,
            'is_busy' => true,
            'busy_at' => now()->subDays(5),
        ]);

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));

        $this->service->run();

        $this->assertSame([[3001]], $calls->getArrayCopy());
        $this->assertSame(2, $this->inviteOf($person)->telegram_account_id);

        $line = TelegramGroupInviteLog::query()->where('event', 'released')->sole();
        $this->assertSame([2], $line->context['accounts']);

        $this->assertFalse((bool) DB::table('telegram_account_processes')->where('telegram_account_id', 2)->value('is_busy'));
    }

    public function test_a_check_run_does_not_read_the_members_lists(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        TelegramGroupInvite::query()->create([
            'invite_group_id' => $group->id,
            'scraped_user_id' => $this->person(2801, 'P2801')->id,
            'telegram_account_id' => 1,
            'status' => TelegramGroupInvite::STATUS_INVITED,
            'attempted_at' => now()->subDays(7),
            'checked_at' => now()->subDays(7),
        ]);

        $this->fakeTelegram(invite: fn (array $users) => $this->added($users), list: []);

        $totals = $this->service->run(checkOnly: true);

        $this->assertSame(0, $totals['left']);
        $this->assertSame(TelegramGroupInvite::STATUS_INVITED, TelegramGroupInvite::query()->sole()->status);
        $this->assertFalse(TelegramGroupInviteLog::query()->where('event', TelegramGroupInviteLog::EVENT_CHECK)->exists());
    }

    public function test_the_analysis_tells_after_how_many_people_each_kind_of_stop_comes(): void
    {
        /* Batches are how the adding is done; the page counts the people tried: added, left out, refused. */
        foreach ([10, 20, 60] as $calls) {
            TelegramGroupInviteLog::query()->create([
                'run_id' => 'r1',
                'telegram_account_id' => 1,
                'event' => 'flood',
                'message' => 'PEER_FLOOD',
                'context' => ['kind' => 'spam', 'rpc' => 'PEER_FLOOD', 'counters' => ['calls' => $calls, 'invited' => $calls, 'not_added' => $calls, 'invited_today' => 1, 'not_added_today' => 2]],
            ]);
        }

        TelegramGroupInviteLog::query()->create([
            'run_id' => 'r1',
            'telegram_account_id' => 2,
            'event' => 'rest',
            'message' => 'NOBODY_ADDED',
            'context' => ['kind' => 'empty', 'rpc' => 'NOBODY_ADDED', 'counters' => ['calls' => 5]],
        ]);

        foreach (range(1, 3) as $i) {
            TelegramGroupInviteLog::query()->create([
                'run_id' => 'r1',
                'telegram_account_id' => 1,
                'event' => TelegramGroupInviteLog::EVENT_CALL,
                'context' => ['invited' => 1],
            ]);
        }

        $json = $this->app->make(GroupInviteAnalysisController::class)->show(request())->getData(true);
        $spam = collect($json['reasons'])->firstWhere('kind', 'spam');

        $this->assertSame([3, 1, 60, 40, 20, 120, 30, 3], [
            $spam['stops'],
            $spam['accounts'],
            (int) $spam['calls_avg'],
            (int) $spam['calls_median'],
            $spam['calls_min'],
            $spam['calls_max'],
            (int) $spam['invited_avg'],
            (int) $spam['tried_today_avg'],
        ]);
        $stop = collect($json['stops'])->firstWhere('counters.calls', 20);
        $this->assertSame([40, 20, 3], [$stop['counters']['tried'], $stop['counters']['invited'], $stop['counters']['tried_today']]);
        $this->assertSame(1, collect($json['reasons'])->firstWhere('kind', 'empty')['stops']);
        $this->assertSame([4, 3], [$json['totals']['stops'], $json['totals']['calls']]);

        $today = collect($json['days'])->firstWhere('account_id', 1);
        $this->assertSame([3, 3], [$today['calls'], $today['stops']]);
        $this->assertCount(30, $json['trend']);
    }

    public function test_an_account_is_left_out_at_once_and_the_settings_page_keeps_it_out(): void
    {
        $accounts = $this->app->make(GroupInviteAccountController::class);
        $accounts->update(request()->merge(['excluded' => true]), TelegramAccount::query()->find(2));

        $settings = $this->app->make(GroupInviteSettings::class);
        $this->assertContains(2, $settings->current()['excluded_accounts']);

        /* The settings page sends no accounts: they stay as they are. */
        $form = collect($settings->current())->except('excluded_accounts')->all();
        $this->app->make(GroupInviteController::class)->updateSettings(new \Illuminate\Http\Request($form));

        $this->assertContains(2, $settings->current()['excluded_accounts']);
        $this->assertTrue(collect($accounts->index(new Request)->getData(true)['accounts'])->firstWhere('id', 2)['excluded']);
    }

    public function test_a_new_group_queues_everybody_but_the_junk_and_takes_over_from_the_old_one(): void
    {
        $a = TelegramInviteGroup::query()->create(['link' => 'group_a', 'is_active' => true]);

        /* Group A, 100 people: 50 added, 20 left out without an answer, 20 refused (junk), 10 not tried. */
        $outcomes = [
            ...array_fill(0, 50, TelegramGroupInvite::STATUS_INVITED),
            ...array_fill(0, 20, TelegramGroupInvite::STATUS_NOT_ADDED),
            ...array_fill(0, 20, TelegramGroupInvite::STATUS_FAILED),
            ...array_fill(0, 10, null),
        ];

        foreach ($outcomes as $i => $status) {
            $this->hold(1, $person = $this->person(3000 + $i, "P{$i}"));

            if ($status === null) {
                continue;
            }

            TelegramGroupInvite::query()->create([
                'invite_group_id' => $a->id,
                'scraped_user_id' => $person->id,
                'telegram_account_id' => 1,
                'status' => $status,
                'error' => $status === TelegramGroupInvite::STATUS_FAILED ? 'USER_PRIVACY_RESTRICTED' : null,
                'attempted_at' => now()->subDay(),
                'checked_at' => now()->subDay(),
            ]);

            if ($status !== TelegramGroupInvite::STATUS_NOT_ADDED) {
                $person->update(['can_add_to_group' => $status === TelegramGroupInvite::STATUS_INVITED]);
            }
        }

        $config = $this->app->make(GroupInviteSettings::class)->current();
        $base = $this->app->make(GroupInviteBase::class);

        $this->assertSame(
            ['total' => 100, 'processed' => 90, 'can' => 50, 'cannot' => 20, 'tried' => 20, 'untried' => 10],
            array_intersect_key($base->counts($config), array_flip(['total', 'processed', 'can', 'cannot', 'tried', 'untried'])),
        );

        /* Group B is added: it becomes the current one, A goes off, its history stays. */
        $this->app->make(GroupInviteGroupController::class)->store(request()->merge(['link' => 'group_b']));
        $b = TelegramInviteGroup::query()->where('link', 'group_b')->sole();

        $this->assertSame($b->id, TelegramInviteGroup::current()->id);
        $this->assertFalse($a->fresh()->is_active);
        $this->assertSame(100 - 10, TelegramGroupInvite::query()->where('invite_group_id', $a->id)->count());

        /* Everybody but the junk waits for B: the 50 added before go first. */
        $this->assertSame(['proven' => 50, 'other' => 30], $base->queue($b, $config));

        $calls = $this->fakeTelegram(invite: fn (array $users) => $this->added($users));
        $this->service->run();

        $invited = collect($calls->getArrayCopy())->flatten();

        $this->assertCount(80, $invited);
        $this->assertSame(range(3000, 3049), $invited->take(50)->sort()->values()->all());
        $this->assertSame([], $invited->intersect(range(3070, 3089))->values()->all());
        $this->assertSame(80, TelegramGroupInvite::query()->where('invite_group_id', $b->id)->count());
        /* Nobody went into A in the meantime. */
        $this->assertSame(90, TelegramGroupInvite::query()->where('invite_group_id', $a->id)->count());
    }

    public function test_one_group_at_a_time_switching_one_on_switches_the_other_off(): void
    {
        $a = TelegramInviteGroup::query()->create(['link' => 'group_a', 'is_active' => true]);
        $b = TelegramInviteGroup::query()->create(['link' => 'group_b', 'is_active' => false]);

        $groups = $this->app->make(GroupInviteGroupController::class);

        $groups->update(request()->merge(['is_active' => true]), $b);
        $this->assertSame([false, true], [$a->fresh()->is_active, $b->fresh()->is_active]);

        /* An archived group that was current comes back waiting while another is current. */
        $groups->destroy($b->fresh());
        $groups->update(request()->merge(['is_active' => true]), $a->fresh());
        TelegramInviteGroup::query()->onlyTrashed()->whereKey($b->id)->update(['is_active' => true]);
        $groups->restore($b->id);

        $this->assertSame([true, false], [$a->fresh()->is_active, $b->fresh()->is_active]);
        $this->assertSame($a->id, $groups->index(new Request)->getData(true)['current_id']);
    }

    public function test_every_page_of_the_section_opens_with_its_tabs(): void
    {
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

        /* The layout loads the signed-in user's avatar. */
        Schema::create('images', function (Blueprint $table): void {
            $table->id();
            $table->string('path')->nullable();
            $table->morphs('imageable');
            $table->timestamps();
        });

        $role = Role::query()->create(['name' => 'driverCheck']);
        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));

        /* The pages of the section and of the group bot, each in the left menu. */
        foreach (['', '/groups', '/people', '/accounts', '/log', '/analysis', '/settings', '/bot', '/bot/reports', '/bot/requests', '/bot/members', '/spam', '/spam/messages'] as $page) {
            $this->get('/driver-check/group-invites' . $page)
                ->assertOk()
                ->assertSee(__('driver_check.tree.pages.invites_people'))
                ->assertSee(__('driver_check.tree.pages.bot_connection'));
        }

        foreach (['', '/groups', '/people', '/accounts', '/logs', '/analysis', '/settings', '/bot', '/bot/groups', '/bot/members', '/bot/members?days=3&event=removed&who=ours'] as $endpoint) {
            $this->getJson('/api/telegram/group-invites' . $endpoint)->assertOk();
        }

        $this->get('/api/telegram/group-invites/analysis/export?type=stops')->assertOk();
    }

    /*
    |--------------------------------------------------------------------------
    | Only people who live in Telegram are invited (2026-11-16)
    |--------------------------------------------------------------------------
    */

    public function test_a_person_is_green_when_anything_is_known_of_them_and_red_when_they_left_our_group(): void
    {
        $activity = $this->app->make(PeopleActivity::class);
        $now = now();

        foreach ([3101, 3102, 3103, 3104, 3105, 3106, 3107, 3108, 3109] as $id) {
            $this->person($id, "P{$id}");
        }

        /* 3108 was added into one of our groups and left it. */
        $ours = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        TelegramGroupInvite::query()->create([
            'invite_group_id' => $ours->id,
            'scraped_user_id' => TelegramScrapedUser::query()->where('telegram_user_id', 3108)->value('id'),
            'telegram_account_id' => 1,
            'status' => TelegramGroupInvite::STATUS_LEFT,
            'left_at' => $now,
        ]);

        $activity->observe([
            ['_' => 'user', 'id' => 3101, 'status' => ['_' => 'userStatusOnline', 'expires' => $now->timestamp + 60]],
            ['_' => 'user', 'id' => 3102, 'status' => ['_' => 'userStatusOffline', 'was_online' => $now->copy()->subDays(10)->timestamp]],
            ['_' => 'user', 'id' => 3103, 'status' => ['_' => 'userStatusRecently']],
            ['_' => 'user', 'id' => 3104, 'status' => ['_' => 'userStatusLastMonth']],
            /* No status on a full user: hidden for good or never there. */
            ['_' => 'user', 'id' => 3105],
            ['_' => 'user', 'id' => 3106, 'status' => ['_' => 'userStatusOffline', 'was_online' => $now->copy()->subDays(30)->timestamp]],
            ['_' => 'user', 'id' => 3108, 'status' => ['_' => 'userStatusOnline', 'expires' => $now->timestamp + 60]],
            /* A "min" user tells nothing. */
            ['_' => 'user', 'id' => 3109, 'min' => true],
        ], [3106 => $now->copy()->subDays(2)->timestamp]);

        $activity->observe([['_' => 'user', 'id' => 3107, 'status' => ['_' => 'userStatusLastMonth']]], ourGroup: true);

        $people = TelegramScrapedUser::query()->get()->keyBy('telegram_user_id');

        /* Online today, ten days ago, a month ago, never shown - all taken (the owner, 2026-11-18). */
        $this->assertSame(
            [3101 => true, 3102 => true, 3103 => true, 3104 => true, 3105 => true, 3106 => true, 3107 => true, 3108 => false, 3109 => null],
            $people->map(fn ($p) => $p->invite_ok)->all(),
        );
        $this->assertSame('recently', $people[3103]->seen_status);
        $this->assertNotNull($people[3106]->last_posted_at);
        $this->assertNotNull($people[3107]->our_group_at);

        /* Somebody new to the base: written only when asked, and with authors given only the authors. */
        $activity->observe([['_' => 'user', 'id' => 3201, 'first_name' => 'Silent'], ['_' => 'user', 'id' => 3202, 'first_name' => 'Writer']], [3202 => $now->timestamp], insert: true, authorsOnly: true);
        $activity->observe([['_' => 'user', 'id' => 3203, 'first_name' => 'Nobody']]);
        /* Our own accounts never come in. */
        $activity->observe([['_' => 'user', 'id' => 9001, 'status' => ['_' => 'userStatusRecently']]], ourGroup: true, insert: true);

        $this->assertSame([3202], TelegramScrapedUser::query()->whereIn('telegram_user_id', [3201, 3202, 3203, 9001])->pluck('telegram_user_id')->all());
        $this->assertTrue(TelegramScrapedUser::query()->where('telegram_user_id', 3202)->first()->invite_ok);
    }

    public function test_who_left_our_group_turns_red_who_came_back_or_was_red_by_the_old_rule_turns_green(): void
    {
        $activity = $this->app->make(PeopleActivity::class);
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $left = $this->person(3301, 'Left');
        $left->forceFill(['last_seen_at' => now()->subDay(), 'activity_checked_at' => now(), 'invite_ok' => true])->save();
        $leftRow = TelegramGroupInvite::query()->create(['invite_group_id' => $group->id, 'scraped_user_id' => $left->id, 'telegram_account_id' => 1, 'status' => TelegramGroupInvite::STATUS_LEFT, 'left_at' => now()]);

        /* Red by the 11-16 rule: not online lately. */
        $away = $this->person(3302, 'Away');
        $away->forceFill(['last_seen_at' => now()->subDays(20), 'seen_status' => 'last_month', 'activity_checked_at' => now(), 'invite_ok' => false])->save();

        $nothing = $this->person(3303, 'Nothing known');
        $nothing->forceFill(['activity_checked_at' => now(), 'invite_ok' => false])->save();

        $unchecked = $this->person(3304, 'Unchecked');

        $this->assertSame(['green' => 1, 'red' => 1], $activity->recompute());
        $this->assertFalse($left->fresh()->invite_ok);
        $this->assertTrue($away->fresh()->invite_ok);
        $this->assertNull($nothing->fresh()->invite_ok);
        $this->assertNull($unchecked->fresh()->invite_ok);

        /* Back in the group: green again. */
        $leftRow->update(['status' => TelegramGroupInvite::STATUS_INVITED, 'left_at' => null]);

        $this->assertSame(['green' => 1, 'red' => 0], $activity->recompute());
        $this->assertTrue($left->fresh()->invite_ok);
    }

    public function test_who_left_one_of_our_groups_is_never_invited_into_another(): void
    {
        $first = TelegramInviteGroup::query()->create(['link' => 'first', 'is_active' => false]);
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $stays = $this->person(3311, 'Stays');
        $left = $this->person(3312, 'Left');

        foreach ([$stays, $left] as $person) {
            $person->forceFill(['invite_ok' => true, 'seen_status' => 'online', 'activity_checked_at' => now()])->save();
            $this->hold(1, $person);
        }

        TelegramGroupInvite::query()->create(['invite_group_id' => $first->id, 'scraped_user_id' => $left->id, 'telegram_account_id' => 1, 'status' => TelegramGroupInvite::STATUS_LEFT, 'left_at' => now()]);

        /* Even with "only active" off. */
        $this->assertSame([$stays->id], $this->service->candidates($account, $group, 10)->modelKeys());

        $this->onlyActive();

        $this->assertSame([$stays->id], $this->service->candidates($account, $group, 10)->modelKeys());
    }

    public function test_with_only_active_on_red_and_unchecked_people_are_not_invited(): void
    {
        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $green = $this->person(3401, 'Green');
        $red = $this->person(3402, 'Red');
        $unchecked = $this->person(3403, 'Unchecked');
        $green->forceFill(['invite_ok' => true, 'activity_checked_at' => now()])->save();
        $red->forceFill(['invite_ok' => false, 'activity_checked_at' => now()])->save();

        foreach ([$green, $red, $unchecked] as $person) {
            $this->hold(1, $person);
        }

        $this->assertCount(3, $this->service->candidates($account, $group, 10));

        $this->onlyActive();

        $this->assertSame([$green->id], $this->service->candidates($account, $group, 10)->modelKeys());

        /* The page's queue counts the green ones only. */
        $config = $this->app->make(GroupInviteSettings::class)->current();
        $this->assertSame(['proven' => 0, 'other' => 1], $this->app->make(GroupInviteBase::class)->queue($group, $config));

        $counts = $this->app->make(GroupInviteBase::class)->counts($config);
        $this->assertSame([1, 1, 1], [$counts['green'], $counts['red'], $counts['unchecked']]);
    }

    public function test_before_it_invites_an_account_looks_at_its_contacts_and_invites_the_ones_it_knows(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $online = $this->person(3501, 'Online');
        $gone = $this->person(3502, 'Gone');
        /* Not among the contacts Telegram gave: nothing known. */
        $unknown = $this->person(3503, 'Unknown');
        $this->hold(1, $online);
        $this->hold(1, $gone);
        $this->hold(1, $unknown);

        $this->onlyActive();

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
            contacts: new class
            {
                public function getContacts(mixed ...$args): array
                {
                    return ['contacts' => [], 'users' => [
                        ['_' => 'user', 'id' => 3501, 'status' => ['_' => 'userStatusOnline']],
                        ['_' => 'user', 'id' => 3502, 'status' => ['_' => 'userStatusLastMonth']],
                    ]];
                }
            },
        );

        $this->service->run();

        /* Online now or a month ago - both taken; nothing known - not. */
        $this->assertTrue($online->fresh()->invite_ok);
        $this->assertTrue($gone->fresh()->invite_ok);
        $this->assertNull($unknown->fresh()->invite_ok);
        $this->assertEqualsCanonicalizing([3501, 3502], array_merge(...$calls->getArrayCopy()));
        $this->assertNull(TelegramGroupInvite::query()->where('scraped_user_id', $unknown->id)->first());
        $this->assertFalse($this->app->make(PeopleActivity::class)->dueFor(TelegramAccount::query()->find(1)));

        $line = TelegramGroupInviteLog::query()->get()->first(fn ($log) => ($log->context['mode'] ?? null) === 'activity');
        $this->assertNotNull($line);
        $this->assertSame(2, $line->context['contacts']);
    }

    public function test_the_activity_check_reads_who_wrote_in_the_groups_and_invites_nobody(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        DB::table('telegram_scrape_groups')->insert([
            /* Its chat id is known, but an account that never met the group reads it by its @name. */
            'id' => 1, 'title' => 'Board', 'link' => 'cargo_board', 'type' => 'database', 'telegram_chat_id' => -1001234567890,
            'join_status' => 'joined', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $known = $this->person(3601, 'Known');
        $this->hold(1, $this->person(3602, 'Contact'));

        $asked = new ArrayObject;

        $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            messages: new class($asked)
            {
                public function __construct(private ArrayObject $asked) {}

                public function getHistory(mixed ...$args): array
                {
                    $this->asked[] = $args['peer'];

                    return [
                        'messages' => [
                            ['_' => 'message', 'id' => 30, 'date' => now()->subHour()->timestamp, 'from_id' => 3601],
                            ['_' => 'message', 'id' => 29, 'date' => now()->subDay()->timestamp, 'from_id' => 3603],
                            /* Too old to count, and a post as the group itself. */
                            ['_' => 'message', 'id' => 28, 'date' => now()->subDays(5)->timestamp, 'from_id' => 3604],
                            ['_' => 'message', 'id' => 27, 'date' => now()->subHour()->timestamp, 'from_id' => -1001],
                        ],
                        'users' => [
                            ['_' => 'user', 'id' => 3601, 'first_name' => 'Known'],
                            ['_' => 'user', 'id' => 3603, 'first_name' => 'Newcomer', 'username' => 'newcomer'],
                            ['_' => 'user', 'id' => 3604, 'first_name' => 'Old'],
                        ],
                    ];
                }
            },
            contacts: new class
            {
                public function getContacts(mixed ...$args): array
                {
                    return ['contacts' => [], 'users' => [['_' => 'user', 'id' => 3602, 'status' => ['_' => 'userStatusLastWeek']]]];
                }
            },
        );

        $totals = $this->service->run(activity: true);

        $this->assertSame(0, $totals['invited']);
        $this->assertSame(0, TelegramGroupInvite::query()->count());
        /* One account read the group; the other found it read already. */
        $this->assertSame(['@cargo_board'], $asked->getArrayCopy());

        $people = TelegramScrapedUser::query()->get()->keyBy('telegram_user_id');

        $this->assertTrue($people[3601]->invite_ok);
        $this->assertNotNull($known->fresh()->last_posted_at);
        $this->assertTrue($people[3602]->invite_ok);
        $this->assertSame('last_week', $people[3602]->seen_status);
        $this->assertTrue($people[3603]->invite_ok);
        $this->assertSame('newcomer', $people[3603]->username);
        $this->assertFalse($people->has(3604));

        $run = $this->app->make(GroupInviteController::class)->logs(Request::create('/', 'GET'))->getData(true)['runs'][0];
        $this->assertTrue($run['activity_check']);
    }

    public function test_a_look_that_fails_does_not_keep_the_account_from_inviting(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $green = $this->person(3901, 'Green');
        $green->forceFill(['invite_ok' => true, 'activity_checked_at' => now(), 'last_seen_at' => now()])->save();
        $this->hold(1, $green);

        $this->onlyActive();

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
            contacts: new class
            {
                public function getContacts(mixed ...$args): never
                {
                    throw RPCErrorException::make('FLOOD_WAIT_100', 420, '');
                }
            },
        );

        $this->service->run();

        $this->assertSame([[3901]], $calls->getArrayCopy());
        /* Not asked again every run: tried once is a look for the day. */
        $this->assertFalse($this->app->make(PeopleActivity::class)->dueFor(TelegramAccount::query()->find(1)));
    }

    public function test_members_of_our_welcome_group_are_green_and_come_into_the_base(): void
    {
        $welcome = TelegramInviteGroup::query()->create(['link' => 'cargo', 'title' => 'Cargo Connect UZ', 'is_active' => false, 'members_welcome' => true]);
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $member = $this->person(3701, 'Member');

        $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            list: [3701, 3702],
            listUsers: [3702 => ['_' => 'user', 'id' => 3702, 'first_name' => 'Fresh', 'status' => ['_' => 'userStatusLastMonth']]],
        );

        $this->service->run(whoLeft: true);

        $this->assertTrue($member->fresh()->invite_ok);
        $this->assertNotNull($member->fresh()->our_group_at);
        $this->assertTrue(TelegramScrapedUser::query()->where('telegram_user_id', 3702)->first()->invite_ok);

        /* Switched off on the groups page: its list is not read any more; who was seen there is known, stays green. */
        $this->app->make(GroupInviteGroupController::class)->update(Request::create('/', 'PATCH', ['members_welcome' => false]), $welcome);

        $this->assertFalse($welcome->fresh()->members_welcome);
        $this->assertTrue($member->fresh()->invite_ok);

        $this->travel(PeopleActivity::OUR_GROUP_DAYS + 1)->days();
        $this->app->make(PeopleActivity::class)->recompute();

        $this->assertTrue($member->fresh()->invite_ok);
    }

    public function test_the_people_page_filters_by_activity(): void
    {
        $this->person(3801, 'Green')->forceFill(['invite_ok' => true, 'activity_checked_at' => now(), 'seen_status' => 'online', 'last_seen_at' => now()])->save();
        $this->person(3802, 'Red')->forceFill(['invite_ok' => false, 'activity_checked_at' => now()])->save();
        $this->person(3803, 'Unchecked');

        $page = fn (array $query) => $this->app->make(GroupInvitePeopleController::class)->index(Request::create('/', 'GET', $query))->getData(true);

        $this->assertSame(['Green'], array_column($page(['activity' => 'green'])['data'], 'name'));
        $this->assertSame(['Unchecked'], array_column($page(['activity' => 'unchecked'])['data'], 'name'));
        $this->assertSame('green', $page(['activity' => 'green'])['data'][0]['activity']);
        $this->assertSame(1, $page(['activity' => 'red', 'part' => 'total'])['total']);
        $this->assertSame(1, $page(['part' => 'meta'])['counts']['green']);
    }

    public function test_the_overview_tells_who_is_worth_inviting(): void
    {
        $this->person(3901, 'Wrote')->forceFill(['invite_ok' => true, 'activity_checked_at' => now(), 'last_posted_at' => now()->subDay()])->save();
        $this->person(3902, 'Online')->forceFill(['invite_ok' => true, 'activity_checked_at' => now(), 'seen_status' => 'online', 'last_seen_at' => now()])->save();
        $this->person(3903, 'Gone')->forceFill(['invite_ok' => false, 'activity_checked_at' => now()->subDays(2)])->save();
        $this->person(3904, 'Unknown');

        TelegramGroupInviteLog::query()->create([
            'run_id' => 'r-activity',
            'event' => TelegramGroupInviteLog::EVENT_CHECK,
            'message' => 'Activity',
            'context' => ['mode' => 'activity', 'contacts' => 40, 'groups' => 3, 'authors' => 12, 'green' => 9, 'new' => 5],
        ]);

        $activity = $this->app->make(GroupInviteController::class)
            ->show(Request::create('/', 'GET', ['part' => 'activity']))
            ->getData(true)['activity'];

        $this->assertSame(2, $activity['green']);
        $this->assertSame(1, $activity['red']);
        $this->assertSame(1, $activity['unchecked']);
        $this->assertSame(3, $activity['checked']);
        $this->assertSame(2, $activity['checked_today']);
        $this->assertSame(['posted' => 1, 'seen' => 1, 'ours' => 0], $activity['why']);
        $this->assertSame(40, $activity['day']['contacts']);
        $this->assertSame(1, $activity['day']['looks']);
    }

    public function test_who_is_inactive_slightly_active_or_active_is_told_by_the_hours_since_they_were_online(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');

        $at = fn (int $hours) => now()->subHours($hours);

        /* The owner's table, 2026-12-02. */
        $this->assertSame(PeopleActivity::WHO_ACTIVE, PeopleActivity::category('online', now()));
        $this->assertSame(PeopleActivity::WHO_ACTIVE, PeopleActivity::category('offline', $at(71)));
        $this->assertSame(PeopleActivity::WHO_ACTIVE, PeopleActivity::category('recently', $at(200)));
        $this->assertSame(PeopleActivity::WHO_LOW, PeopleActivity::category('offline', $at(73)));
        $this->assertSame(PeopleActivity::WHO_LOW, PeopleActivity::category('offline', $at(95)));
        $this->assertSame(PeopleActivity::WHO_INACTIVE, PeopleActivity::category('offline', $at(97)));
        /* Today the 2nd, online on the 25th. */
        $this->assertSame(PeopleActivity::WHO_INACTIVE, PeopleActivity::category('offline', '2026-11-25 10:00:00'));
        $this->assertSame(PeopleActivity::WHO_INACTIVE, PeopleActivity::category('last_week', null));
        $this->assertSame(PeopleActivity::WHO_INACTIVE, PeopleActivity::category('last_month', null));
        $this->assertSame(PeopleActivity::WHO_INACTIVE, PeopleActivity::category('long_ago', null));
        $this->assertNull(PeopleActivity::category(null, null));

        $group = TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        $account = TelegramAccount::query()->find(1);

        $people = [
            'now' => ['online', $at(0)],
            'hidden_recent' => ['recently', $at(48)],
            'two_days' => ['offline', $at(48)],
            'three_and_a_half' => ['offline', $at(84)],
            'week_old' => ['offline', $at(170)],
            'this_week' => ['last_week', $at(144)],
            'long_ago' => ['long_ago', null],
        ];

        $ids = [];

        foreach (array_keys($people) as $i => $name) {
            [$kind, $seen] = $people[$name];
            $person = $this->person(3700 + $i, $name);
            $person->forceFill(['invite_ok' => true, 'seen_status' => $kind, 'last_seen_at' => $seen, 'activity_checked_at' => now()])->save();
            $this->hold(1, $person);
            $ids[$name] = $person->id;
        }

        /* Green but only wrote in our group; and one who left: never. */
        $wrote = $this->person(3790, 'Wrote');
        $wrote->forceFill(['invite_ok' => true, 'last_posted_at' => now(), 'our_posted_at' => now()])->save();
        $this->hold(1, $wrote);
        $left = $this->person(3791, 'Left');
        $left->forceFill(['invite_ok' => false, 'seen_status' => 'long_ago'])->save();
        $this->hold(1, $left);

        $pick = function (string $who) use ($account, $group): array {
            $this->onlyActive($who);

            return $this->service->candidates($account, $group, 50)->pluck('first_name')->sort()->values()->all();
        };

        $this->assertSame(['long_ago', 'this_week', 'week_old'], $pick(PeopleActivity::WHO_INACTIVE));
        $this->assertSame(['three_and_a_half'], $pick(PeopleActivity::WHO_LOW));
        $this->assertSame(['hidden_recent', 'now', 'two_days'], $pick(PeopleActivity::WHO_ACTIVE));
        $this->assertSame(['Wrote'], $pick(PeopleActivity::WHO_WROTE));
        $this->assertCount(8, $pick(PeopleActivity::WHO_GREEN));

        /* The page's numbers: the same split. */
        $config = $this->app->make(GroupInviteSettings::class)->current();
        $this->assertSame(PeopleActivity::WHO_GREEN, $config['invite_who']);
        $this->assertTrue($config['only_active']);

        $this->onlyActive(PeopleActivity::WHO_INACTIVE);
        $config = $this->app->make(GroupInviteSettings::class)->current();
        $this->assertSame(['proven' => 0, 'other' => 3], $this->app->make(GroupInviteBase::class)->queue($group, $config));

        $counts = PeopleActivity::whoCounts($this->app->make(GroupInviteBase::class)->people()->toBase());
        $this->assertSame(
            ['inactive' => 3, 'low_active' => 1, 'active' => 3, 'wrote_ours' => 1, 'unknown_time' => 1],
            $counts,
        );

        Carbon::setTestNow();
    }

    public function test_the_settings_keep_the_choice_and_an_old_only_active_off_means_everybody(): void
    {
        $settings = $this->app->make(GroupInviteSettings::class);

        /* Saved before the choice existed. */
        DB::table('telegram_settings')->where('key', GroupInviteSettings::KEY)->delete();
        TelegramSetting::set(GroupInviteSettings::KEY, ['only_active' => false]);
        $this->assertSame(PeopleActivity::WHO_ALL, $settings->current()['invite_who']);

        TelegramSetting::set(GroupInviteSettings::KEY, ['only_active' => true]);
        $this->assertSame(PeopleActivity::WHO_INACTIVE, $settings->current()['invite_who']);

        /* A fresh panel: the inactive by default. */
        $settings->reset();
        $this->assertSame(PeopleActivity::WHO_INACTIVE, $settings->current()['invite_who']);

        $saved = $settings->save([...$settings->current(), 'invite_who' => PeopleActivity::WHO_ALL]);
        $this->assertFalse($saved['only_active']);

        $saved = $settings->save([...$saved, 'invite_who' => PeopleActivity::WHO_LOW]);
        $this->assertTrue($saved['only_active']);
        $this->assertSame(PeopleActivity::WHO_LOW, $saved['invite_who']);

        $saved = $settings->save([...$saved, 'invite_who' => 'nonsense']);
        $this->assertSame(PeopleActivity::WHO_INACTIVE, $saved['invite_who']);
    }

    public function test_before_inviting_the_inactive_the_contacts_statuses_are_read_again(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');

        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        /* Both were quiet at the last look; one came online since. */
        $back = $this->person(3801, 'Back');
        $quiet = $this->person(3802, 'Quiet');

        foreach ([$back, $quiet] as $person) {
            $person->forceFill(['invite_ok' => true, 'seen_status' => 'offline', 'last_seen_at' => now()->subDays(6), 'activity_checked_at' => now()->subHour()])->save();
            $this->hold(1, $person);
        }

        $this->onlyActive(PeopleActivity::WHO_INACTIVE);

        /* The full look was made lately: only the statuses are read again. */
        TelegramSetting::set('group_invite.activity_accounts', [1 => now()->timestamp, 2 => now()->timestamp]);

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
            contacts: new class
            {
                public function getContacts(mixed ...$args): array
                {
                    return ['contacts' => [], 'users' => [
                        ['_' => 'user', 'id' => 3801, 'status' => ['_' => 'userStatusOnline']],
                        ['_' => 'user', 'id' => 3802, 'status' => ['_' => 'userStatusOffline', 'was_online' => now()->subDays(6)->timestamp]],
                    ]];
                }
            },
        );

        $this->service->run();

        $this->assertSame([3802], array_merge(...$calls->getArrayCopy()));
        $this->assertSame('online', $back->fresh()->seen_status);
        $this->assertNull(TelegramGroupInvite::query()->where('scraped_user_id', $back->id)->first());

        Carbon::setTestNow();
    }

    public function test_a_run_may_be_told_whom_to_invite_besides_the_settings(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);

        $active = $this->person(3851, 'Active');
        $active->forceFill(['invite_ok' => true, 'seen_status' => 'recently', 'last_seen_at' => now()->subDay(), 'activity_checked_at' => now()])->save();
        $inactive = $this->person(3852, 'Inactive');
        $inactive->forceFill(['invite_ok' => true, 'seen_status' => 'long_ago', 'activity_checked_at' => now()])->save();
        $this->hold(1, $active);
        $this->hold(1, $inactive);

        $this->onlyActive(PeopleActivity::WHO_INACTIVE);
        TelegramSetting::set('group_invite.activity_accounts', [1 => now()->timestamp, 2 => now()->timestamp]);

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
        );

        $this->service->run(who: PeopleActivity::WHO_ACTIVE);

        $this->assertSame([3851], array_merge(...$calls->getArrayCopy()));

        $started = TelegramGroupInviteLog::query()->where('event', 'started')->latest('id')->first();
        $this->assertSame(PeopleActivity::WHO_ACTIVE, $started->context['who']);
    }

    public function test_every_session_asks_spambot_before_and_after_and_a_limited_one_invites_nobody(): void
    {
        TelegramInviteGroup::query()->create(['link' => 'drivers', 'is_active' => true]);
        DB::table('telegram_accounts')->where('id', 2)->delete();

        $person = $this->person(3901, 'Person');
        $this->hold(1, $person);

        /* Free before, limited after: the session Telegram limited is named. */
        $asked = $this->spamBot([
            "Good news, no limits are currently applied to your account. You're free as a bird!",
            "I'm afraid some Telegram users found your messages annoying and forwarded them to our team of moderators. Your account is now limited until 5 Dec 2026, 14:23 UTC.",
        ]);

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
        );

        $this->service->run();

        $this->assertSame([3901], array_merge(...$calls->getArrayCopy()));
        $this->assertCount(2, $asked);

        $checks = TelegramAccountSpamCheck::query()->orderBy('id')->get();
        $this->assertSame(['before', 'after'], $checks->pluck('stage')->all());
        $this->assertSame(['free', 'limited'], $checks->pluck('status')->all());
        $this->assertSame('complaints', $checks[1]->reason);
        $this->assertSame($checks[0]->run_id, $checks[1]->run_id);

        $after = TelegramGroupInviteLog::query()->get()->first(fn ($log) => ($log->context['mode'] ?? null) === 'spambot' && ($log->context['stage'] ?? null) === 'after');
        $this->assertTrue($after->context['became_limited']);
        $this->assertSame(1, $after->context['session']['invited']);
        $this->assertStringContainsString('LIMITED DURING THIS SESSION', $after->message);

        /* Limited before it starts: nobody invited this time. */
        $other = $this->person(3902, 'Other');
        $this->hold(1, $other);

        $this->spamBot('Unfortunately, some phone numbers may trigger a harsh response from our anti-spam systems. If you think this is the case with you, you can submit a complaint to our moderators.');

        $calls = $this->fakeTelegram(
            invite: fn (array $users) => $this->added($users),
            member: fn (int $id) => ['participant' => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => now()->timestamp]],
            messages: $this->noHistory(),
        );

        $this->service->run();

        $this->assertSame([], $calls->getArrayCopy());
        $skipped = TelegramGroupInviteLog::query()->where('event', 'skipped')->get()->first(fn ($log) => ($log->context['reason'] ?? null) === 'spambot_limited');
        $this->assertNotNull($skipped);
        $this->assertSame('number', $skipped->context['spambot_reason']);
    }

    public function test_who_writes_in_our_groups_is_noted_for_the_choice(): void
    {
        $known = $this->person(3951, 'Known');

        PeopleActivity::wroteInOurs(['id' => 3951, 'first_name' => 'Known'], now()->timestamp);
        PeopleActivity::wroteInOurs(['id' => 3952, 'first_name' => 'New', 'username' => 'newone'], now()->timestamp);
        /* Our own account and bots are not noted. */
        PeopleActivity::wroteInOurs(['id' => 9001, 'first_name' => 'Ours'], now()->timestamp);
        PeopleActivity::wroteInOurs(['id' => 3953, 'first_name' => 'Bot', 'is_bot' => true], now()->timestamp);

        $this->assertNotNull($known->fresh()->our_posted_at);
        $this->assertTrue($known->fresh()->invite_ok);

        $new = TelegramScrapedUser::query()->where('telegram_user_id', 3952)->first();
        $this->assertNotNull($new);
        $this->assertSame('newone', $new->username);
        $this->assertTrue($new->invite_ok);
        $this->assertNotNull($new->our_posted_at);

        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 9001)->first());
        $this->assertNull(TelegramScrapedUser::query()->where('telegram_user_id', 3953)->first());
    }

    private function onlyActive(string $who = PeopleActivity::WHO_GREEN): void
    {
        $this->app->make(GroupInviteSettings::class)->save([
            ...$this->app->make(GroupInviteSettings::class)->current(),
            'invite_who' => $who,
        ]);

        $this->service = $this->app->make(GroupInviteService::class);
    }

    /**
     * @SpamBot's answer for every account: one text, or one per call in turn.
     *
     * @param string|list<string> $answers
     *
     * @return ArrayObject<int, string> the stages asked, in turn
     */
    private function spamBot(string|array $answers): ArrayObject
    {
        $asked = new ArrayObject;

        $this->app->instance(SpamBotAsker::class, new class((array) $answers, $asked) extends SpamBotAsker
        {
            public function __construct(private array $answers, private ArrayObject $asked) {}

            public function ask(API $api, int $wait): string
            {
                $this->asked[] = $wait;

                return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
            }
        });

        $this->service = $this->app->make(GroupInviteService::class);

        return $asked;
    }

    private function noHistory(): object
    {
        return new class
        {
            public function getHistory(mixed ...$args): array
            {
                return ['messages' => [], 'users' => []];
            }
        };
    }

    /**
     * The session check before a start: every account answers, unless
     * $answers names it (a status, or [status, error]).
     *
     * @param array<int, string|array{0: string, 1: string}> $answers
     *
     * @return ArrayObject<int, int> the accounts asked
     */
    private function probe(array $answers = []): ArrayObject
    {
        $asked = new ArrayObject;

        $this->app->instance(SessionProbe::class, new class($answers, $asked) extends SessionProbe
        {
            public function __construct(private array $answers, private ArrayObject $asked) {}

            public function check(TelegramAccount $account, int $seconds, callable $stopping): array
            {
                $this->asked[] = $account->id;

                [$status, $error] = (array) ($this->answers[$account->id] ?? self::OK) + [1 => null];

                return ['status' => $status, 'error' => $error];
            }
        });

        $this->service = $this->app->make(GroupInviteService::class);

        return $asked;
    }

    private function person(int $telegramId, string $name, bool $bot = false, ?string $username = null): TelegramScrapedUser
    {
        return TelegramScrapedUser::query()->create([
            'telegram_user_id' => $telegramId,
            'first_name' => $name,
            'username' => $username,
            'is_bot' => $bot,
        ]);
    }

    private function hold(int $accountId, TelegramScrapedUser $user): void
    {
        TelegramAccountContact::query()->create([
            'telegram_account_id' => $accountId,
            'scraped_user_id' => $user->id,
            'status' => TelegramAccountContact::STATUS_ADDED,
            'added_at' => now(),
        ]);
    }

    /**
     * What Telegram answers when it added these people: the "added" service
     * message names them.
     *
     * @param list<int> $ids
     *
     * @return array<string, mixed>
     */
    private function added(array $ids): array
    {
        return [
            '_' => 'messages.invitedUsers',
            'updates' => [
                '_' => 'updates',
                'updates' => [[
                    '_' => 'updateNewChannelMessage',
                    'message' => [
                        '_' => 'messageService',
                        'action' => ['_' => 'messageActionChatAddUser', 'users' => $ids],
                    ],
                ]],
            ],
            'missing_invitees' => [],
        ];
    }

    /**
     * A session stand-in: the class is final, but its namespaces are plain
     * properties. Joining always works; the invite, the @username lookups
     * and the member checks answer as the test says - nobody is a member
     * unless $member says so. The group has 100 members, and every one the
     * "added" message names; its members list shows nobody, unless $list
     * gives the telegram ids on it ($members: how many the group says it
     * has, the list's own size by default). No pauses between calls.
     *
     * @param list<int>|null $list
     *
     * @return ArrayObject<int, list<int>> the users of every invite call; $this->checks holds every person looked up
     */
    private function fakeTelegram(
        callable $invite,
        ?callable $resolve = null,
        ?callable $member = null,
        ?array $list = null,
        ?int $members = null,
        ?callable $join = null,
        ?object $messages = null,
        array $bots = [],
        ?object $contacts = null,
        array $listUsers = [],
        ?callable $self = null,
    ): ArrayObject {
        $calls = new ArrayObject;
        $this->checks = new ArrayObject;

        $api = (new ReflectionClass(API::class))->newInstanceWithoutConstructor();

        if ($messages !== null) {
            $api->messages = $messages;
        }

        $api->contacts = $contacts ?? new class
        {
            public function getContacts(mixed ...$args): array
            {
                return ['contacts' => [], 'users' => []];
            }
        };

        $api->channels = new class($invite, $calls, $this->checks, $member, $list, $members, $join, $bots, $listUsers, $self)
        {
            private int $members = 100;

            /** @param list<array{id: int, admin?: bool}> $bots the group's bots */
            public function __construct(
                private $invite,
                private ArrayObject $calls,
                private ArrayObject $checks,
                private $member,
                private ?array $list,
                private ?int $full,
                private $join,
                private array $bots,
                private array $listUsers = [],
                private $self = null,
            ) {}

            /* As MadelineProto: not to be called directly. */
            public function getFullChannel(mixed ...$args): never
            {
                throw new MadelineException(Blacklist::BLACKLIST['channels.getFullChannel']);
            }

            /** What getFullInfo says the group has. */
            public function fullCount(): int
            {
                return $this->full ?? ($this->list !== null ? count($this->list) : $this->members);
            }

            public function joinChannel(mixed ...$args): array
            {
                if ($this->join !== null) {
                    ($this->join)();
                }

                return ['chats' => [['_' => 'channel', 'id' => 777, 'title' => 'Drivers']]];
            }

            public function inviteToChannel(mixed ...$args): mixed
            {
                $this->calls[] = $args['users'];

                $answer = ($this->invite)($args['users']);

                foreach ((array) ($answer['updates']['updates'] ?? []) as $update) {
                    $this->members += count((array) ($update['message']['action']['users'] ?? []));
                }

                return $answer;
            }

            public function getParticipant(mixed ...$args): mixed
            {
                /* The account about itself: a member unless the test says otherwise. */
                if (is_array($args['participant']) && ($args['participant']['_'] ?? null) === 'inputPeerSelf') {
                    return $this->self !== null ? ($this->self)() : ['participant' => ['_' => 'channelParticipantSelf']];
                }

                $this->checks[] = $args['participant'];

                if ($this->member === null) {
                    throw RPCErrorException::make('USER_NOT_PARTICIPANT', 400, '');
                }

                return ($this->member)($args['participant']);
            }

            public function getParticipants(mixed ...$args): array
            {
                if (($args['filter']['_'] ?? null) === 'channelParticipantsBots') {
                    return [
                        'count' => count($this->bots),
                        'participants' => array_map(fn (array $bot) => [
                            '_' => ! empty($bot['admin']) ? 'channelParticipantAdmin' : 'channelParticipant',
                            'user_id' => $bot['id'],
                        ], $this->bots),
                        'users' => array_map(fn (array $bot) => ['_' => 'user', 'id' => $bot['id'], 'bot' => true, 'first_name' => 'Bot ' . $bot['id']], $this->bots),
                    ];
                }

                if ($this->list === null) {
                    return ['count' => $this->members, 'participants' => []];
                }

                $page = array_slice($this->list, (int) ($args['offset'] ?? 0), (int) ($args['limit'] ?? 200));

                return [
                    'count' => count($this->list),
                    'participants' => array_map(fn (int $id) => ['_' => 'channelParticipant', 'user_id' => $id, 'date' => 0], $page),
                    'users' => array_map(fn (int $id) => $this->listUsers[$id] ?? ['_' => 'user', 'id' => $id], $page),
                ];
            }
        };

        $this->app->instance(UsernameLookup::class, new class($resolve) extends UsernameLookup
        {
            public function __construct(private $resolve) {}

            public function user(API $api, string $username): ?array
            {
                return ($this->resolve)($username);
            }
        });

        $this->app->instance(MemberCount::class, new class extends MemberCount
        {
            public function of(API $api, int|string $peer): ?int
            {
                return $api->channels->fullCount();
            }
        });

        $madeline = Mockery::mock(MadelineService::class);
        $madeline->shouldReceive('for')->andReturn($api);
        $this->app->instance(MadelineService::class, $madeline);

        $this->app->make(GroupInviteSettings::class)->save([
            ...$this->app->make(GroupInviteSettings::class)->current(),
            'delay_min' => 0,
            'delay_max' => 0,
        ]);

        $this->service = $this->app->make(GroupInviteService::class);

        return $calls;
    }

    private function inviteOf(TelegramScrapedUser $user): TelegramGroupInvite
    {
        return TelegramGroupInvite::query()->where('scraped_user_id', $user->id)->firstOrFail();
    }
}
