<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\SenderBotLinks;
use App\Application\Telegram\Services\SenderBotRelay;
use App\Models\Telegram\TelegramLinkClick;
use App\Models\Telegram\TelegramSenderBotGroup;
use App\Models\Telegram\TelegramSenderBotPost;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The page the sender bot's links open: who it is, a button to Telegram, and every visit counted. */
final class TelegramGoPageTest extends TestCase
{
    private const PHONE = 'Mozilla/5.0 (Linux; Android 14; SM-A146B) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 Telegram-Android/11.5';

    protected function setUp(): void
    {
        parent::setUp();

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_11_17_100000_create_telegram_sender_bot_tables.php'))->up();
        (include database_path('migrations/2026_11_17_200000_extend_telegram_sender_bot_tables.php'))->up();
        (include database_path('migrations/2026_12_01_100000_add_control_to_telegram_sender_bot_users_table.php'))->up();
        (include database_path('migrations/2026_12_01_120000_add_relay_to_telegram_sender_bot.php'))->up();
        (include database_path('migrations/2026_12_02_120000_add_operators_to_telegram_sender_bot.php'))->up();
        (include database_path('migrations/2026_12_02_140000_create_telegram_link_clicks_table.php'))->up();
        (include database_path('migrations/2026_12_04_100000_create_telegram_link_visitors_table.php'))->up();
    }

    public function test_links_go_straight_to_telegram_when_the_site_is_off(): void
    {
        /* 12-07..12-16 the site's SSL certificate was dead: the switch brings that back. */
        config(['services.telegram.sender_bot_via_site' => false]);
        $this->assertSame('https://t.me/egs_channel', SenderBotLinks::site('https://t.me/egs_channel', 'c'));
        $this->assertSame('', SenderBotLinks::base());
        $this->assertSame(['url' => 'https://t.me/x'], SenderBotLinks::tag(['url' => 'https://t.me/x'], 1, 1));
    }

    public function test_links_go_through_our_site(): void
    {
        /* 12-16: the certificate is back - through the site by itself, no switch needed. */
        $this->assertSame('https://postixai.uz/t/egs_channel?k=c', SenderBotLinks::site('https://t.me/egs_channel', 'c'));
        $this->assertSame('https://postixai.uz/t/our_bot?k=p&start=p12', SenderBotLinks::site('https://t.me/our_bot?start=p12', 'p'));
        $this->assertSame('https://postixai.uz/t/our_bot?k=b&start=', SenderBotLinks::site('https://t.me/our_bot?start', 'b'));
        $this->assertSame('tg://user?id=5', SenderBotLinks::site('tg://user?id=5', 'a'), 'no t.me name: as it is');
        $this->assertSame('https://example.com/x', SenderBotLinks::site('https://example.com/x', 'a'));
    }

    public function test_each_copy_tags_our_links_with_the_post_and_the_group(): void
    {
        $tagged = SenderBotLinks::tag([
            'entities' => [['type' => 'text_link', 'url' => 'https://postixai.uz/t/ali_uz?k=a'], ['type' => 'bold']],
            'inline_keyboard' => [[['url' => 'https://postixai.uz/t/our_bot?k=b&start='], ['url' => 'https://t.me/x_chan']]],
        ], 12, 3);

        $this->assertSame('https://postixai.uz/t/ali_uz?k=a&p=12&g=3', $tagged['entities'][0]['url']);
        $this->assertSame('https://postixai.uz/t/our_bot?k=b&start=&p=12&g=3', $tagged['inline_keyboard'][0][0]['url']);
        $this->assertSame('https://t.me/x_chan', $tagged['inline_keyboard'][0][1]['url'], 'not our page: as it is');
        $this->assertSame($tagged, SenderBotLinks::tag($tagged, 99, 9), 'tagged once');
        $this->assertNull(SenderBotLinks::tag(null, 1, 1));
    }

    public function test_the_managers_name_is_no_link(): void
    {
        $payload = SenderBotRelay::withLink("EGS1\n📞💬 +998933891467\nMUSAYEV ISMOIL", 'MUSAYEV ISMOIL', 'ismoil_m');

        /* The owner, 12-03: no link on the name. */
        $this->assertSame("EGS1\n📞💬 +998933891467\nMUSAYEV ISMOIL", $payload['text'], 'the text as it is');
        $this->assertSame([], $payload['entities']);

        /* One queued while the name was a link: taken off, the rest stays. */
        $kept = ['kind' => 'text', 'text' => "EGS1\n📞💬 +998933891467\nMUSAYEV ISMOIL", 'entities' => [
            ['type' => 'bold', 'offset' => 0, 'length' => 4],
            ['type' => 'text_link', 'offset' => intdiv(strlen(mb_convert_encoding("EGS1\n📞💬 +998933891467\n", 'UTF-16LE', 'UTF-8')), 2), 'length' => 14, 'url' => 'https://t.me/ismoil_m'],
        ]];
        $this->assertSame([['type' => 'bold', 'offset' => 0, 'length' => 4]], SenderBotRelay::unlinkName($kept, 'MUSAYEV  ISMOIL')['entities']);

        /* The name not in the text: no "✍️ Telegram" line any more (12-07, buttons only). */
        $none = SenderBotRelay::withLink("EGS1\n📞💬 +998933891467", 'NOT IN TEXT', 'ismoil_m');
        $this->assertSame(['kind' => 'text', 'text' => "EGS1\n📞💬 +998933891467", 'entities' => []], $none);

        /* One queued with that line: the line and its link go. */
        $queued = ['kind' => 'text', 'text' => "EGS1\n📞💬 +998933891467\n✍️ Telegram: @ismoil_m\nyuk", 'entities' => [['type' => 'text_link', 'offset' => 30, 'length' => 9, 'url' => 'https://postixai.uz/t/ismoil_m?k=a']]];
        $this->assertSame(['kind' => 'text', 'text' => "EGS1\n📞💬 +998933891467\nyuk", 'entities' => []], SenderBotRelay::withoutLinks($queued));
    }

    public function test_the_page_shows_who_and_its_button_goes_on_to_telegram(): void
    {
        $this->get('/t/egs_channel?k=c')
            ->assertOk()
            ->assertSee('@egs_channel')
            ->assertSee('Boshqa yuklar')
            ->assertSee('href="/t/egs_channel/go?k=c"', false);

        $this->get('/t/egs_channel/go?k=c')->assertRedirect('https://t.me/egs_channel');
        $this->get('/t/egs_channel/go?k=c&auto=1')->assertRedirect('https://t.me/egs_channel');
        $this->get('/t/our_bot/go?k=p&start=p12')->assertRedirect('https://t.me/our_bot?start=p12');
        $this->get('/t/our_bot/go?k=b&start=')->assertRedirect('https://t.me/our_bot?start');
    }

    public function test_the_page_goes_on_by_itself_and_that_is_counted_apart(): void
    {
        $this->withHeader('User-Agent', self::PHONE)->get('/t/ali_uz?k=a&p=5&g=7')
            ->assertOk()
            ->assertSee(trim(json_encode('/t/ali_uz/go?k=a&p=5&g=7&auto=1', JSON_HEX_AMP), '"'), false)
            ->assertSee('Откроется само через');

        $this->withHeader('User-Agent', self::PHONE)->get('/t/ali_uz/go?k=a&auto=1')->assertRedirect('https://t.me/ali_uz');
        $this->withHeader('User-Agent', self::PHONE)->get('/t/ali_uz/go?k=a')->assertRedirect('https://t.me/ali_uz');

        $this->assertSame(['open', 'auto', 'go'], TelegramLinkClick::query()->orderBy('id')->pluck('step')->all());

        $this->signIn();
        $json = $this->getJson(route('api.telegram.sender-bot.links', ['period' => '7d']))->assertOk()->json();
        $this->assertSame(['opens' => 1, 'goes' => 1, 'autos' => 1], array_intersect_key($json['totals'], array_flip(['opens', 'goes', 'autos'])));
        $this->assertSame([1, 1], [$json['links'][0]['autos'], $json['days'][0]['autos']]);
    }

    public function test_only_telegram_names_and_safe_start_values(): void
    {
        $this->get('/t/ab')->assertNotFound();
        $this->get('/t/our_bot?start=' . urlencode('"><script>'))->assertOk()->assertSee('href="/t/our_bot/go?k=a"', false)->assertDontSee('"><script>', false);
        $this->get('/t/our_bot/go?start=' . urlencode('"><script>'))->assertRedirect('https://t.me/our_bot');
    }

    public function test_every_visit_is_counted_with_its_post_and_group(): void
    {
        $post = $this->makePost();
        $group = TelegramSenderBotGroup::query()->create(['chat_id' => -1001, 'title' => 'Yuklar 24/7', 'is_active' => true]);

        $this->withHeader('User-Agent', self::PHONE)->get("/t/ali_uz?k=a&p={$post->id}&g={$group->id}")
            ->assertOk()
            ->assertSee("/t/ali_uz/go?k=a&amp;p={$post->id}&amp;g={$group->id}", false);
        $this->withHeader('User-Agent', self::PHONE)->get("/t/ali_uz/go?k=a&p={$post->id}&g={$group->id}")->assertRedirect('https://t.me/ali_uz');

        $clicks = TelegramLinkClick::query()->orderBy('id')->get();
        $this->assertSame(['open', 'go'], $clicks->pluck('step')->all());
        $this->assertSame([$post->id, $post->id], $clicks->pluck('post_id')->all());
        $this->assertSame([$group->id, $group->id], $clicks->pluck('group_id')->all());
        $this->assertSame([false, false], $clicks->pluck('is_bot')->all());
        $this->assertSame(1, $clicks->pluck('visitor')->unique()->count());

        /* The same page again at once: a reload, not counted. Another person: counted. */
        $this->withHeader('User-Agent', self::PHONE)->get("/t/ali_uz?k=a&p={$post->id}&g={$group->id}")->assertOk();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)')->get('/t/ali_uz?k=a&p=999999&g=abc')->assertOk();
        $this->assertSame(3, TelegramLinkClick::query()->count());
        $this->assertNull(TelegramLinkClick::query()->latest('id')->first()->post_id, 'no such post: none');

        /* Telegram's link preview: kept, never counted. */
        $this->withHeader('User-Agent', 'TelegramBot (like TwitterBot)')->get('/t/ali_uz?k=a')->assertOk();
        $this->assertTrue(TelegramLinkClick::query()->latest('id')->first()->is_bot);
    }

    public function test_the_panel_counts_by_link_post_and_group(): void
    {
        $post = $this->makePost();
        $group = TelegramSenderBotGroup::query()->create(['chat_id' => -1001, 'title' => 'Yuklar 24/7', 'is_active' => true]);

        $this->withHeader('User-Agent', self::PHONE)->get("/t/ali_uz?k=a&p={$post->id}&g={$group->id}");
        $this->withHeader('User-Agent', self::PHONE)->get("/t/ali_uz/go?k=a&p={$post->id}&g={$group->id}");
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone)')->get('/t/egs_channel?k=c');
        $this->withHeader('User-Agent', 'TelegramBot (like TwitterBot)')->get('/t/egs_channel?k=c');

        $this->signIn();

        $json = $this->getJson(route('api.telegram.sender-bot.links', ['period' => '7d']))->assertOk()->json();

        $this->assertSame(['opens' => 2, 'goes' => 1, 'people' => 2, 'posts' => 1], array_intersect_key($json['totals'], array_flip(['opens', 'goes', 'people', 'posts'])));
        $this->assertSame(['ali_uz', 1, 1], [$json['links'][0]['name'], $json['links'][0]['opens'], $json['links'][0]['goes']]);
        $this->assertSame([$post->id, 'EGS1'], [$json['posts'][0]['post']['id'], $json['posts'][0]['post']['ref']]);
        $this->assertSame('Yuklar 24/7', $json['groups'][0]['group']['title']);
        $this->assertCount(3, $json['clicks'], 'the robot is left out');
        $this->assertSame('Android · Telegram', $json['clicks'][1]['device']);
        $this->assertSame(2, $json['days'][0]['opens']);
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
        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));
    }

    private function makePost(): TelegramSenderBotPost
    {
        return TelegramSenderBotPost::query()->create([
            'sender_bot_user_id' => null,
            'source_chat_id' => -100555,
            'source_message_id' => 1,
            'kind' => 'text',
            'text' => "EGS1\nToshkent → Moskva",
            'payload' => ['kind' => 'text', 'text' => "EGS1\nToshkent → Moskva", 'entities' => []],
            'times' => 1,
            'interval_minutes' => 0,
            'sent_times' => 1,
            'status' => TelegramSenderBotPost::STATUS_DONE,
            'relay_ref' => 'EGS1',
            'author_name' => 'ALI VALIYEV',
        ]);
    }
}
