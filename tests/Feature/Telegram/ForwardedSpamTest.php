<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\JoinBotSettings;
use App\Application\Telegram\Services\JoinRequestService;
use App\Http\Controllers\Api\Telegram\GroupInviteSpamController;
use App\Models\Telegram\TelegramSetting;
use App\Models\Telegram\TelegramSpamAdmin;
use App\Models\Telegram\TelegramSpamSender;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The owner forwards a spammer's message from a group to the join request
 * bot: its author goes onto the spam list and their next messages are
 * deleted; the forwarded one is left alone. The bot answers under the
 * forward. Telegram is faked at the HTTP level.
 */
final class ForwardedSpamTest extends TestCase
{
    private const TOKEN = '123456789:AAbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const CHAT = -1001234;

    /** The reports' chat: the one who may forward until the panel names others. */
    private const OWNER = 8028326577;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('telegram_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->nullable();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->string('username')->nullable();
            $table->boolean('is_authorized')->default(true);
            $table->timestamps();
        });

        (include database_path('migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();
        (include database_path('migrations/2026_10_14_100000_create_telegram_contact_sync_tables.php'))->up();
        (include database_path('migrations/2026_10_29_120000_create_telegram_group_invite_tables.php'))->up();
        (include database_path('migrations/2026_10_29_140000_add_invite_flags_to_telegram_tables.php'))->up();
        (include database_path('migrations/2026_10_29_160000_check_telegram_group_invites.php'))->up();
        (include database_path('migrations/2026_10_30_100000_keep_telegram_group_invite_history.php'))->up();
        (include database_path('migrations/2026_11_02_110000_create_telegram_join_requests_table.php'))->up();
        (include database_path('migrations/2026_11_03_100000_create_telegram_spam_tables.php'))->up();
        (include database_path('migrations/2026_11_06_100000_add_reason_to_telegram_spam_messages.php'))->up();
        (include database_path('migrations/2026_11_06_110000_create_telegram_spam_admins_table.php'))->up();

        DB::table('telegram_accounts')->insert(['id' => 1, 'phone' => '+998900000001', 'telegram_user_id' => 9001, 'username' => 'OurDriver']);
        TelegramSetting::set(JoinBotSettings::KEY, ['token' => self::TOKEN, 'enabled' => true, 'bot' => ['id' => 555, 'username' => 'our_join_bot', 'name' => 'Join']]);
    }

    public function test_the_author_goes_onto_the_list_their_next_message_goes_the_forwarded_one_stays(): void
    {
        $this->fakeTelegram([
            $this->forward(10, 100, ['type' => 'user', 'sender_user' => ['id' => 701, 'is_bot' => false, 'first_name' => 'Ali', 'username' => 'Ali'], 'date' => now()->timestamp - 60]),
            /* What they write next goes as the list's messages go. */
            $this->inGroup(11, 3, ['id' => 701, 'first_name' => 'Ali', 'username' => 'Ali']),
        ]);

        $this->poll();

        $sender = TelegramSpamSender::query()->sole();
        $this->assertSame([701, 'ali', 'Ali', 'Переслано боту'], [$sender->telegram_user_id, $sender->username, $sender->name, $sender->note]);

        /* Only the next message was deleted. */
        $deletes = collect($this->sent)->whereIn('method', ['deleteMessage', 'deleteMessages'])->values();
        $this->assertSame([[self::CHAT, 3]], $deletes->map(fn ($call) => [$call['params']['chat_id'], $call['params']['message_id']])->all());

        $answers = $this->answers();
        $this->assertCount(1, $answers);
        $this->assertSame([self::OWNER, 100], [(int) $answers[0]['chat_id'], $answers[0]['reply_parameters']['message_id']]);
        $this->assertSame('🚫 Ali (@Ali, ID 701) — добавил в «Антиспам». Его новые сообщения в группах буду удалять.', $answers[0]['text']);
    }

    public function test_written_as_a_channel_the_channel_is_listed(): void
    {
        $this->fakeTelegram([
            $this->forward(20, 101, ['type' => 'chat', 'sender_chat' => ['id' => -100555, 'title' => 'Taxi Ads', 'type' => 'channel'], 'date' => now()->timestamp - 60]),
        ]);

        $this->poll();

        $this->assertSame([-100555], TelegramSpamSender::query()->pluck('telegram_user_id')->all());
        $this->assertStringContainsString('Taxi Ads (ID -100555) — добавил', $this->answers()[0]['text']);
    }

    public function test_on_the_list_already_the_line_is_brought_up_to_date(): void
    {
        TelegramSpamSender::query()->create(['username' => 'ali', 'note' => 'typed']);

        $this->fakeTelegram([
            $this->forward(30, 102, ['type' => 'user', 'sender_user' => ['id' => 701, 'is_bot' => false, 'first_name' => 'Ali', 'username' => 'ali'], 'date' => now()->timestamp - 60]),
        ]);

        $this->poll();

        $sender = TelegramSpamSender::query()->sole();
        $this->assertSame([701, 'typed'], [$sender->telegram_user_id, $sender->note]);
        $this->assertStringContainsString('уже в «Антиспаме»', $this->answers()[0]['text']);
    }

    public function test_whom_telegram_does_not_name_is_not_listed(): void
    {
        $at = now()->timestamp - 60;
        $group = ['id' => self::CHAT, 'title' => 'Drivers UZ', 'type' => 'supergroup'];

        $this->fakeTelegram([
            $this->forward(40, 103, ['type' => 'hidden_user', 'sender_user_name' => 'Ghost', 'date' => $at]),
            $this->forward(41, 104, ['type' => 'channel', 'chat' => ['id' => -100777, 'title' => 'Ads Channel', 'type' => 'channel'], 'message_id' => 55, 'date' => $at]),
            /* The group's anonymous admin, our own account. */
            $this->forward(42, 105, ['type' => 'chat', 'sender_chat' => $group, 'date' => $at]),
            $this->forward(43, 106, ['type' => 'user', 'sender_user' => ['id' => 9001, 'is_bot' => false, 'first_name' => 'Ours'], 'date' => $at]),
        ]);

        $this->poll();

        $this->assertSame(0, TelegramSpamSender::query()->count());

        $answers = array_column($this->answers(), 'text');
        $this->assertStringStartsWith('⚠️ Ghost скрыл свой профиль', $answers[0]);
        $this->assertStringContainsString('пост канала Ads Channel', $answers[1]);
        $this->assertStringContainsString('анонимного администратора', $answers[2]);
        $this->assertStringContainsString('Ours (ID 9001) — наш аккаунт', $answers[3]);
    }

    public function test_an_album_gets_one_answer(): void
    {
        $origin = ['type' => 'user', 'sender_user' => ['id' => 701, 'is_bot' => false, 'first_name' => 'Ali'], 'date' => now()->timestamp - 60];

        $this->fakeTelegram([
            $this->forward(50, 107, $origin, ['photo' => [['file_id' => 'a']], 'caption' => 'Sale', 'media_group_id' => 'p1']),
            $this->forward(51, 108, $origin, ['photo' => [['file_id' => 'b']], 'media_group_id' => 'p1']),
        ]);

        $this->poll();

        $this->assertCount(1, $this->answers());
        $this->assertSame(1, TelegramSpamSender::query()->count());
    }

    public function test_the_owner_gets_a_hint_and_strangers_nothing(): void
    {
        $this->fakeTelegram([
            $this->forward(60, 110, ['type' => 'user', 'sender_user' => ['id' => 701, 'is_bot' => false, 'first_name' => 'Ali'], 'date' => now()->timestamp - 60], from: 4242),
            $this->forward(61, 111, null, ['text' => '/start']),
        ]);

        $this->poll();

        $this->assertSame(0, TelegramSpamSender::query()->count());

        $answers = $this->answers();
        $this->assertCount(1, $answers);
        $this->assertSame([self::OWNER, 111], [(int) $answers[0]['chat_id'], $answers[0]['reply_parameters']['message_id']]);
        $this->assertStringStartsWith('👋 Перешлите мне сообщение спамера', $answers[0]['text']);
    }

    public function test_the_owner_answering_a_report_of_the_bot_gets_no_hint(): void
    {
        /* The owner, 12-07: "тебя не убрали, группу удалили" under a report is a word to us, not a spammer. */
        $this->fakeTelegram([
            $this->forward(60, 110, null, ['text' => 'тебя не убрали группу удалили', 'reply_to_message' => ['message_id' => 50, 'from' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Cargo bot']]]),
            $this->forward(61, 111, null, ['text' => 'ID 701', 'reply_to_message' => ['message_id' => 51, 'from' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Cargo bot']]]),
        ]);

        $this->poll();

        $answers = $this->answers();
        $this->assertCount(1, $answers, 'only the reply that names somebody is answered');
        $this->assertSame(111, $answers[0]['reply_parameters']['message_id']);
        $this->assertSame(1, TelegramSpamSender::query()->count());
    }

    public function test_an_id_a_username_a_link_a_contact_or_a_mention_sent_to_the_bot_go_onto_the_list(): void
    {
        TelegramSpamSender::query()->create(['username' => 'known', 'note' => 'typed']);
        TelegramSpamAdmin::query()->create(['username' => 'dispatcher']);

        $this->fakeTelegram([
            /* Several in one message, the words around passed over. */
            $this->forward(70, 120, null, ['text' => "спамеры: 7010001 @Spam_One\nhttps://t.me/spam_two @known"]),
            $this->forward(71, 121, null, ['contact' => ['phone_number' => '+998901112233', 'first_name' => 'Vali', 'last_name' => 'Ads', 'user_id' => 7020002]]),
            $this->forward(72, 122, null, [
                'text' => 'Bobur',
                'entities' => [['type' => 'text_mention', 'offset' => 0, 'length' => 5, 'user' => ['id' => 7030003, 'is_bot' => false, 'first_name' => 'Bobur']]],
            ]),
            /* Ours: an account by id and by @username, an admin, the bot. */
            $this->forward(73, 123, null, ['text' => '9001 @ourdriver @dispatcher @our_join_bot 555']),
            /* A contact without Telegram, a word that names nobody. */
            $this->forward(74, 124, null, ['contact' => ['phone_number' => '+998900000000', 'first_name' => 'Nobody']]),
            $this->forward(75, 125, null, ['text' => 'привет']),
        ]);

        $this->poll();

        $this->assertEqualsCanonicalizing(
            [[7010001, null, null, 'Прислано боту'], [null, 'spam_one', null, 'Прислано боту'], [null, 'spam_two', null, 'Прислано боту'], [null, 'known', null, 'typed'],
                [7020002, null, 'Vali Ads', 'Прислано боту'], [7030003, null, 'Bobur', 'Прислано боту']],
            TelegramSpamSender::query()->get()->map(fn ($s) => [$s->telegram_user_id, $s->username, $s->name, $s->note])->all(),
        );

        $answers = collect($this->answers())->mapWithKeys(fn ($a) => [$a['reply_parameters']['message_id'] => $a['text']])->all();

        $this->assertSame(implode("\n\n", [
            '🚫 ID 7010001 — добавил в «Антиспам». Его новые сообщения в группах буду удалять.',
            '🚫 @spam_one — добавил в «Антиспам». Его новые сообщения в группах буду удалять.',
            '🚫 @spam_two — добавил в «Антиспам». Его новые сообщения в группах буду удалять.',
            '🚫 @known уже в «Антиспаме» — его новые сообщения удаляю.',
        ]), $answers[120]);
        $this->assertStringStartsWith('🚫 Vali Ads (ID 7020002) — добавил', $answers[121]);
        $this->assertStringStartsWith('🚫 Bobur (ID 7030003) — добавил', $answers[122]);
        $this->assertSame(5, substr_count($answers[123], 'в «Антиспам» не добавляю'));
        $this->assertStringStartsWith('⚠️ У этого контакта нет Telegram', $answers[124]);
        $this->assertStringStartsWith('👋 Перешлите мне сообщение спамера', $answers[125]);
    }

    public function test_a_stranger_naming_somebody_gets_no_answer_and_lists_nobody(): void
    {
        $this->fakeTelegram([
            $this->forward(80, 130, null, ['text' => '7010001 @spam_one'], from: 999000999),
        ]);

        $this->poll();

        $this->assertSame(0, TelegramSpamSender::query()->count());
        $this->assertSame([], $this->answers());
    }

    public function test_the_owner_and_the_admins_of_the_anti_spam_may_forward(): void
    {
        TelegramSpamAdmin::query()->create(['telegram_user_id' => 111222333]);
        TelegramSpamAdmin::query()->create(['username' => 'dispatcher']);
        /* An invite link nobody opened: nobody yet. */
        TelegramSpamAdmin::query()->create(['invite_token' => 'adm_abcdefghijkl', 'invite_expires_at' => now()->addDay()]);

        $origin = ['type' => 'user', 'sender_user' => ['id' => 701, 'is_bot' => false, 'first_name' => 'Ali'], 'date' => now()->timestamp - 60];

        $this->fakeTelegram([
            $this->forward(30, 300, $origin, from: 111222333),
            /* Put on by @username: may forward, and is known by the id from now on. */
            [
                'update_id' => 31,
                'message' => [
                    'message_id' => 301,
                    'from' => ['id' => 444555666, 'is_bot' => false, 'first_name' => 'Disp', 'username' => 'Dispatcher'],
                    'chat' => ['id' => 444555666, 'type' => 'private', 'first_name' => 'Disp'],
                    'date' => now()->timestamp,
                    'forward_origin' => $origin,
                    'text' => 'Buy now',
                ],
            ],
            /* Somebody else: no answer. */
            $this->forward(32, 302, $origin, from: 999000999),
        ]);

        $this->poll();

        $this->assertSame([300, 301], collect($this->answers())->pluck('reply_parameters.message_id')->all());
        $this->assertSame([444555666, 'Disp'], array_values(TelegramSpamAdmin::query()->where('username', 'dispatcher')->first(['telegram_user_id', 'name'])->toArray()));

        $forward = $this->app->make(GroupInviteSpamController::class)->show(new \Illuminate\Http\Request)->getData(true)['forward'];
        $this->assertSame(['owner' => self::OWNER, 'admins' => 2], $forward);

        /* The settings of the page keep what they are not sent. */
        $settings = $this->app->make(JoinBotSettings::class);
        $this->app->make(GroupInviteSpamController::class)->settings(new \Illuminate\Http\Request(['delay' => 5, 'notify' => false]));
        $this->assertSame(['delay' => 5, 'notify' => false, 'links' => true], $settings->spam());
    }

    private function poll(): void
    {
        $this->app->make(JoinRequestService::class)->poll(2, fn () => null);
    }

    /**
     * What the bot answered under the forwards.
     *
     * @return list<array<string, mixed>>
     */
    private function answers(): array
    {
        return collect($this->sent)
            ->where('method', 'sendMessage')
            ->filter(fn ($call) => isset($call['params']['reply_parameters']))
            ->pluck('params')
            ->values()
            ->all();
    }

    /**
     * @param array<string, mixed> $from
     *
     * @return array<string, mixed>
     */
    private function inGroup(int $updateId, int $messageId, array $from): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $messageId,
                'from' => ['is_bot' => false, ...$from],
                'chat' => ['id' => self::CHAT, 'title' => 'Drivers UZ', 'type' => 'supergroup'],
                'date' => now()->timestamp - 20,
                'text' => 'Buy now',
            ],
        ];
    }

    /**
     * A message to the bot in its own chat; with an origin - a forward.
     *
     * @param array<string, mixed>|null $origin
     * @param array<string, mixed>      $content
     *
     * @return array<string, mixed>
     */
    private function forward(int $updateId, int $messageId, ?array $origin, array $content = ['text' => 'Buy now'], int $from = self::OWNER): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $messageId,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Owner'],
                'chat' => ['id' => $from, 'type' => 'private', 'first_name' => 'Owner'],
                'date' => now()->timestamp,
                ...($origin !== null ? ['forward_origin' => $origin] : []),
                ...$content,
            ],
        ];
    }

    /**
     * The Bot API: getUpdates (the updates once, nothing after the offset
     * passed them), deleteMessage(s), sendMessage.
     *
     * @param list<array<string, mixed>> $updates
     */
    private function fakeTelegram(array $updates): void
    {
        $this->sent = [];

        Http::fake(function (Request $request) use ($updates) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $params = $request->data();
            $this->sent[] = ['method' => $method, 'params' => $params];

            return Http::response(match ($method) {
                'getUpdates' => ['ok' => true, 'result' => array_values(array_filter(
                    $updates,
                    fn (array $update) => $update['update_id'] >= (int) ($params['offset'] ?? 0),
                ))],
                'deleteMessage', 'deleteMessages' => ['ok' => true, 'result' => true],
                'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
                default => ['ok' => false, 'error_code' => 404, 'description' => 'Not Found'],
            });
        });
    }
}
