<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\SenderBotCargo;
use App\Application\Telegram\Services\SenderBotDelivery;
use App\Application\Telegram\Services\SenderBotPosts;
use App\Application\Telegram\Services\SenderBotRelay;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApi;
use App\Models\Telegram\TelegramSenderBotCargo;
use App\Models\Telegram\TelegramSenderBotCargoRound;
use App\Models\Telegram\TelegramSenderBotEvent;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Telegram\TelegramSenderBotSend;
use App\Models\Telegram\TelegramSenderBotUser;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The cargo requests from the channel go by their status in the CRM (the
 * owner, 12-10): asked before each round, an actual one goes again and
 * again; one that is not any more is stopped, its copies stay in the
 * groups (12-14).
 */
final class SenderBotCrmTest extends TestCase
{
    private const TOKEN = '123456789:AAccccccccccccccccccccccccccccccccc';

    private const MANAGER = 7001;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    /** @var list<array<string, mixed>> the CRM's queries asked */
    private array $asked = [];

    /** custom_id => [query_status_id, cancelled_at]; missing = the CRM has no such request */
    private array $crm = [];

    private bool $crmDown = false;

    /** The CRM refuses our login (the password changed, 12-14 on prod). */
    private bool $loginRefused = false;

    /** Telegram calls the server cannot connect for (cURL error 7), the next ones go. */
    private int $telegramRefuses = 0;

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

        config([
            'services.telegram.sender_bot_group_gap' => 0,
            'services.telegram.sender_bot_pause' => 0,
            'services.crm.api_url' => 'https://crm.test/api',
            'services.crm.email' => 'bot@example.test',
            'services.crm.password' => 'secret',
        ]);
        Cache::forget('crm_api_token');

        $this->app->make(SenderBotSettings::class)->saveToken(self::TOKEN, ['id' => 900, 'username' => 'our_sender_bot', 'name' => 'Sender']);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_starts_with($url, 'https://crm.test/api/v1/login')) {
                return $this->loginRefused
                    ? Http::response(['success' => false, 'message' => 'Invalid credentials', 'errors' => 401], 400)
                    : Http::response(['token' => 'crm-token']);
            }

            if (str_starts_with($url, 'https://crm.test/api/v1/queries')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $this->asked[] = ['query' => $query, 'auth' => $request->header('Authorization')[0] ?? null];

                if ($this->crmDown) {
                    return Http::response('Server Error', 500);
                }

                $id = (string) ($query['filter']['custom_id'] ?? '');
                $rows = isset($this->crm[$id])
                    ? [['id' => 501, 'custom_id' => $id, 'query_status_id' => $this->crm[$id][0], 'cancelled_at' => $this->crm[$id][1] ?? null]]
                    : [];

                /* The filter matches a part of the number too: a longer one comes along. */
                $rows[] = ['id' => 502, 'custom_id' => $id . '9', 'query_status_id' => 11, 'cancelled_at' => null];

                return Http::response(['success' => true, 'data' => ['current_page' => 1, 'data' => $rows, 'total' => count($rows)]]);
            }

            if ($this->telegramRefuses > 0) {
                $this->telegramRefuses--;

                return Http::failedConnection('cURL error 7: Failed to connect to api.telegram.org port 443 after 0 ms: Connection refused');
            }

            $this->sent[] = ['method' => basename(parse_url($url, PHP_URL_PATH)), 'params' => $request->data()];

            return Http::response(['ok' => true, 'result' => ['message_id' => 77]]);
        });

        TelegramSenderBotGroup::query()->create(['chat_id' => -1001, 'title' => 'Haydovchilar', 'is_active' => true, 'bot_status' => 'administrator']);
        TelegramSenderBotGroup::query()->create(['chat_id' => -1002, 'title' => 'Yuk bor', 'is_active' => true, 'bot_status' => 'administrator']);
    }

    public function test_an_actual_request_goes_again_and_again_and_each_time_is_kept(): void
    {
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');

        $this->dispatch();

        $this->assertSame([-1001, -1002], $this->groupsSent());
        $this->assertSame(['sort' => '-id', 'filter' => ['custom_id' => 'EGS22552']], $this->asked[0]['query']);
        $this->assertSame('Bearer crm-token', $this->asked[0]['auth']);

        /* Past its 5 times: still going while the CRM says it is actual - "Поиск перевозчика" too (12-11). */
        for ($i = 0; $i < 6; $i++) {
            $this->crm['EGS22552'] = [$i < 3 ? 11 : 12];
            $this->travel(61)->minutes();
            $this->dispatch();
        }

        $post->refresh();
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->status);
        $this->assertSame(7, $post->sent_times);
        $this->assertGreaterThan($post->sent_times, $post->times);
        $this->assertSame(14, count($this->groupsSent()));

        $cargo = TelegramSenderBotCargo::query()->sole();
        $this->assertSame(['EGS22552', 12, 501, 7, 14], [$cargo->custom_id, $cargo->crm_status, $cargo->crm_query_id, $cargo->rounds, $cargo->copies]);
        $this->assertNotNull($cargo->first_sent_at);
        $this->assertTrue($cargo->last_sent_at->gt($cargo->first_sent_at));
        $this->assertNull($cargo->removed_at);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], TelegramSenderBotCargoRound::query()->orderBy('id')->pluck('round')->all());
        $this->assertSame([2, 2], [TelegramSenderBotCargoRound::query()->first()->groups, TelegramSenderBotCargoRound::query()->first()->copies]);
    }

    /** 12-22: a group's admin complained of too many posts. */
    public function test_the_more_a_request_went_the_rarer_it_goes(): void
    {
        TelegramSetting::set(SenderBotRelay::SETTINGS_KEY, ['times' => 8, 'interval' => 30]);
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');
        $post->update(['times' => 8, 'interval_minutes' => 30]);
        $pauses = [];

        for ($round = 1; $round <= 31; $round++) {
            $this->dispatch();
            $post->refresh();
            $this->assertSame($round, $post->sent_times);
            $pauses[$round] = $post->interval_minutes;
            $this->assertEqualsWithDelta($post->interval_minutes * 60, now()->diffInSeconds($post->next_at), 2);
            $this->travelTo($post->next_at);
        }

        $this->assertSame(
            array_merge(array_fill(0, 9, 30), array_fill(0, 10, 60), array_fill(0, 10, 120), [240, 240]),
            array_values($pauses),
        );

        /* The manager's "4 times in 4 hours" is kept, then it is rare again. */
        $this->app->make(SenderBotCargo::class)->quick($post);
        $pauses = [];

        for ($i = 0; $i < 4; $i++) {
            $this->dispatch();
            $pauses[] = $post->refresh()->interval_minutes;
            $this->travelTo($post->next_at);
        }

        $this->assertSame([60, 60, 60, 240], $pauses);
    }

    public function test_a_request_that_is_no_longer_actual_is_stopped_and_its_copies_stay(): void
    {
        TelegramSenderBotUser::query()->create(['telegram_user_id' => self::MANAGER, 'language' => 'ru', 'status' => TelegramSenderBotUser::STATUS_APPROVED]);
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');
        $this->dispatch();
        $this->assertSame(2, TelegramSenderBotSend::query()->whereNotNull('message_id')->count());

        /* Between its rounds a carrier offered a rate: the next look at the CRM takes it out. */
        $this->crm['EGS22552'] = [13];
        $this->sent = [];
        $this->travel(6)->minutes();
        $this->dispatch();

        $post->refresh();
        $this->assertSame([TelegramSenderBotPost::STATUS_STOPPED, 'crm'], [$post->status, $post->stopped_by]);
        $this->assertSame([], $this->groupsSent(), 'nothing more goes');

        /* The owner, 12-14: what went stays in the groups. */
        $this->assertNull($post->delete_asked_at);
        $this->assertNull($post->copies_deleted_at);
        $this->assertFalse(collect($this->sent)->contains(fn ($c) => str_starts_with($c['method'], 'deleteMessage')), 'nothing deleted');
        $this->assertSame(2, TelegramSenderBotSend::query()->whereNotNull('message_id')->whereNull('deleted_at')->count());

        $cargo = TelegramSenderBotCargo::query()->sole();
        $this->assertNotNull($cargo->removed_at);
        $this->assertSame(13, $cargo->removed_status);
        $this->assertTrue(TelegramSenderBotEvent::query()->where('type', 'cargo_crm_off')->exists());

        $told = collect($this->sent)->where('method', 'sendMessage')->firstWhere('params.chat_id', self::MANAGER);
        $this->assertNotNull($told, 'the manager in the bot is told');
        $this->assertStringContainsString('EGS22552', $told['params']['text']);
        $this->assertStringContainsString('Ставка перевозчика', $told['params']['text']);
        $this->assertStringContainsString('остаются', $told['params']['text']);

        /* Its manager sends it again ("4 times in 4 hours"): the CRM still says no, it stops once more. */
        $this->sent = [];
        $this->asked = [];
        $this->assertTrue($this->app->make(SenderBotCargo::class)->quick($post->refresh()));
        $this->travel(2)->minutes();
        $this->dispatch();
        $this->dispatch();

        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $post->refresh()->status);
        $this->assertSame([], $this->groupsSent());
        $this->assertCount(1, $this->asked, 'asked once more, not on every look');
        $this->assertFalse(collect($this->sent)->contains(fn ($c) => str_starts_with($c['method'], 'deleteMessage')), 'still nothing deleted');

        /* Stopped and left alone: the CRM is not asked about it any more. */
        $this->asked = [];
        $this->travel(10)->minutes();
        $this->dispatch();
        $this->assertSame([], $this->asked);
    }

    public function test_copies_not_deleted_for_a_moment_of_no_network_are_tried_again(): void
    {
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');
        $this->dispatch();

        /* The admin asks them back (the CRM no longer deletes anything, 12-14). */
        $this->app->make(SenderBotPosts::class)->askDelete($post, TelegramSenderBotEvent::ACTOR_ADMIN);
        $this->sent = [];
        $this->telegramRefuses = 1;
        $this->dispatch();

        /* One group's lot refused: put off a minute, the other one gone. */
        $post->refresh();
        $this->assertNull($post->copies_deleted_at);
        $this->assertSame(1, $post->delete_tries);
        $this->assertSame(1, TelegramSenderBotSend::query()->whereNull('deleted_at')->count());
        $this->assertFalse(TelegramSenderBotEvent::query()->where('type', 'copies_deleted')->exists());

        $this->travel(61)->seconds();
        $this->dispatch();

        $this->assertNotNull($post->refresh()->copies_deleted_at);
        $this->assertSame(0, TelegramSenderBotSend::query()->whereNull('deleted_at')->count(), 'the lot refused once went a minute later');
        $this->assertSame(['deleted' => 2, 'failed' => 0], TelegramSenderBotEvent::query()->where('type', 'copies_deleted')->sole()->data);
        $this->assertFalse(collect($this->sent)->contains('method', 'deleteMessage'), 'never one by one for the network');
    }

    public function test_a_copy_the_server_could_not_connect_for_goes_a_minute_later(): void
    {
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');
        $this->telegramRefuses = 1;

        $this->dispatch();

        $this->assertSame([-1002], $this->groupsSent(), 'the round does not wait for the group without connection');
        $waiting = TelegramSenderBotSend::query()->whereNotNull('retry_at')->sole();
        $this->assertSame(1, $waiting->tries);
        $this->assertEqualsWithDelta(now()->addMinute()->getTimestamp(), $waiting->retry_at->getTimestamp(), 2);

        $this->travel(61)->seconds();
        $this->dispatch();

        $this->assertSame([-1002, -1001], $this->groupsSent());
        $this->assertSame(0, TelegramSenderBotSend::query()->where(fn ($q) => $q->whereNotNull('error')->orWhereNotNull('retry_at'))->count());
        $this->assertSame(1, $post->refresh()->sent_times, 'still one round');
        $this->assertSame([2, 2], [TelegramSenderBotCargo::query()->sole()->copies, TelegramSenderBotCargoRound::query()->sole()->copies]);
    }

    public function test_a_copy_is_put_off_three_times_at_most(): void
    {
        $this->crm['EGS22552'] = [11];
        $post = $this->cargo('EGS22552');
        $this->telegramRefuses = 100;

        $this->dispatch();
        $this->assertSame(TelegramSenderBotPost::STATUS_ACTIVE, $post->refresh()->status, 'not failed while its copies wait for the network');

        foreach ([1, 2, 3] as $minute) {
            $this->travel(61)->seconds();
            $this->dispatch();
        }

        $this->assertSame([3, 3], TelegramSenderBotSend::query()->pluck('tries')->all());
        $this->assertSame(0, TelegramSenderBotSend::query()->whereNotNull('retry_at')->count(), 'given up after 3 times');
        $this->assertSame(2, TelegramSenderBotSend::query()->whereNotNull('error')->count());
        $this->assertSame([], $this->groupsSent());
    }

    public function test_a_cancelled_request_or_one_not_actual_never_goes(): void
    {
        $this->crm['EGS1'] = [17];
        $this->crm['EGS2'] = [11, '2026-12-10 10:00:00'];
        $first = $this->cargo('EGS1');
        $second = $this->cargo('EGS2');

        $this->dispatch();

        $this->assertSame([], $this->groupsSent());
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $first->refresh()->status);
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $second->refresh()->status);
        $this->assertFalse(collect($this->sent)->contains('method', 'deleteMessages'), 'nothing to delete');
        $this->assertSame([0, 0], TelegramSenderBotCargo::query()->orderBy('id')->pluck('rounds')->all());
    }

    public function test_the_crm_down_a_request_goes_as_before_its_times_then_waits_for_the_crm(): void
    {
        SenderBotRelay::save(true, null, 3);
        $this->crmDown = true;
        $post = $this->cargo('EGS22552');

        /* The owner, 12-14: the CRM fails - it goes as it did before the CRM, the channel's times. */
        for ($i = 0; $i < 4; $i++) {
            $this->dispatch();
            $this->travel(61)->minutes();
        }

        $post->refresh();
        $this->assertSame([TelegramSenderBotPost::STATUS_ACTIVE, 3], [$post->status, $post->sent_times], 'not done: it waits for the CRM');
        $this->assertSame(6, count($this->groupsSent()));
        $this->assertNotNull($post->next_at);

        /* The CRM is back and calls it actual: it goes on. */
        $this->crmDown = false;
        $this->crm['EGS22552'] = [11];
        $this->dispatch();

        $this->assertSame(4, $post->refresh()->sent_times);
        $this->assertSame(8, count($this->groupsSent()));
    }

    public function test_the_crm_refusing_our_login_does_not_hold_the_cargo(): void
    {
        $this->loginRefused = true;
        $post = $this->cargo('EGS22552');

        $this->dispatch();

        $this->assertSame([-1001, -1002], $this->groupsSent());
        $this->assertSame(1, $post->refresh()->sent_times);
        $this->assertStringContainsString('Invalid credentials', (string) TelegramSenderBotCargo::query()->sole()->crm_error);
    }

    public function test_the_crm_down_an_old_request_waits_for_it(): void
    {
        $post = $this->cargo('EGS22552');
        $post->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->crmDown = true;

        $this->dispatch();

        $post->refresh();
        $this->assertSame([], $this->groupsSent(), 'a day-old request does not go unchecked');
        $this->assertSame([TelegramSenderBotPost::STATUS_ACTIVE, 0], [$post->status, $post->sent_times]);
        $this->assertEqualsWithDelta(now()->addMinutes(5)->getTimestamp(), $post->next_at->getTimestamp(), 5);
    }

    public function test_the_crm_not_knowing_the_request_holds_the_round(): void
    {
        $post = $this->cargo('EGS22552');

        /* The CRM answers, but no such request yet: it waits. */
        $this->dispatch();
        $this->assertSame([], $this->groupsSent());
        $this->assertSame([TelegramSenderBotPost::STATUS_ACTIVE, 0], [$post->refresh()->status, $post->sent_times]);
        $this->assertEqualsWithDelta(now()->addMinutes(5)->getTimestamp(), $post->next_at->getTimestamp(), 5);

        $this->travel(6)->minutes();
        $this->dispatch();
        $this->assertSame([TelegramSenderBotPost::STATUS_ACTIVE, 0], [$post->refresh()->status, $post->sent_times]);

        /* A day and the CRM never knew it: given up. */
        $this->travel(25)->hours();
        $this->dispatch();
        $this->assertSame(TelegramSenderBotPost::STATUS_STOPPED, $post->refresh()->status);
        $this->assertSame([], $this->groupsSent());
    }

    public function test_without_the_crm_login_a_request_goes_its_times_as_before(): void
    {
        config(['services.crm.email' => '']);
        $post = $this->cargo('EGS22552', times: 2);

        $this->dispatch();
        $this->travel(61)->minutes();
        $this->dispatch();

        $this->assertSame(TelegramSenderBotPost::STATUS_DONE, $post->refresh()->status);
        $this->assertSame(4, count($this->groupsSent()));
        $this->assertSame([], $this->asked, 'the CRM is not asked');
        $this->assertSame(2, TelegramSenderBotCargo::query()->sole()->rounds, 'the rounds are kept all the same');
    }

    private function cargo(string $ref, int $times = 5): TelegramSenderBotPost
    {
        $text = "{$ref}\n\n🇺🇿 Наманган → 🇷🇺 Иваново\n\n📞💬 +998933891467\nALIYEV ALI";

        return TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => null,
            'source_chat_id' => -1001269019477,
            'source_message_id' => 11,
            'kind' => 'text',
            'text' => $text,
            'payload' => ['kind' => 'text', 'text' => $text],
            'times' => $times,
            'interval_minutes' => 60,
            'sent_times' => 0,
            'next_at' => now(),
            'status' => TelegramSenderBotPost::STATUS_ACTIVE,
            'relay_ref' => $ref,
            'until_crm' => true,
            'author_name' => 'ALIYEV ALI',
            'author_phone' => '+998933891467',
            'author_telegram_id' => self::MANAGER,
        ]);
    }

    private function dispatch(): void
    {
        $this->app->make(SenderBotDelivery::class)->dispatch(new BotApi(self::TOKEN), fn () => null);
    }

    /** @return list<int> the groups written into, in order */
    private function groupsSent(): array
    {
        return collect($this->sent)
            ->where('method', 'sendMessage')
            ->pluck('params.chat_id')
            ->filter(fn ($id) => $id < 0)
            ->values()
            ->all();
    }
}
