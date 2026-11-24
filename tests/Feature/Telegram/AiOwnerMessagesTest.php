<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\OwnerMessageBackfill;
use App\Application\Telegram\Services\OwnerMessageLog;
use App\Application\Telegram\Services\OwnMessages;
use Closure;
use danog\MadelineProto\EventHandler\Media\Gif;
use danog\MadelineProto\EventHandler\Media\Video;
use danog\MadelineProto\EventHandler\Media\Voice;
use danog\MadelineProto\EventHandler\Message\PrivateMessage;
use App\Models\Role;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramOwnerMessage;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

/**
 * What Shohruh sends by hand is kept; his voices wait on the panel until
 * someone writes down what he said; one not caught can be added by hand.
 */
final class AiOwnerMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['telegram_owner_messages', 'telegram_ai_calls', 'operation_users', 'images', 'users', 'roles', 'telegram_settings'] as $table) {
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

        Schema::create('images', function (Blueprint $table): void {
            $table->id();
            $table->string('path')->nullable();
            $table->morphs('imageable');
            $table->timestamps();
        });

        Schema::create('operation_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->nullable();
            $table->string('role', 16)->default('operation');
            $table->unsignedBigInteger('telegram_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->timestamp('owner_wrote_at')->nullable();
            $table->timestamp('quiet_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('telegram_ai_calls', function (Blueprint $table): void {
            $table->id();
            $table->string('area', 32);
            $table->string('kind', 32)->nullable();
            $table->string('mode', 16);
            $table->string('status', 16);
            $table->boolean('used')->default(false);
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('request')->nullable();
            $table->json('answer')->nullable();
            $table->text('free_text')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
        });

        Schema::create('telegram_owner_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('operation_user_id')->nullable();
            $table->string('listener_key', 64)->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->bigInteger('reply_to_message_id')->nullable();
            $table->string('kind', 16);
            $table->string('direction', 3)->default('out');
            $table->string('source', 8)->default('auto');
            $table->text('text')->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->string('file')->nullable();
            $table->string('link', 500)->nullable();
            $table->text('transcript')->nullable();
            $table->timestamp('transcribed_at')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->unique(['chat_id', 'message_id']);
        });

        /* Who writes to the people (DutyOwners): nothing saved = Driver Check. */
        (require base_path('database/migrations/2026_10_05_100000_create_telegram_settings_table.php'))->up();

        $role = Role::query()->create(['name' => 'driverCheck']);

        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));
    }

    private function person(): OperationUser
    {
        return OperationUser::query()->create(['name' => 'Afzal', 'name_normalized' => 'afzal', 'telegram_id' => 555]);
    }

    public function test_his_messages_are_kept_once_and_voices_wait_to_be_written_down(): void
    {
        $person = $this->person();
        $log = app(OwnerMessageLog::class);

        $log->record($person, null, 555, 10, null, TelegramOwnerMessage::KIND_VOICE, '', 6, now()->getTimestamp());
        $log->record($person, null, 555, 10, null, TelegramOwnerMessage::KIND_VOICE, '', 6, now()->getTimestamp());
        $log->record($person, null, 555, 11, 9, TelegramOwnerMessage::KIND_TEXT, 'Нарх кани?', null, now()->getTimestamp());

        $this->assertSame(2, TelegramOwnerMessage::query()->count());

        /* Not written yet: only the voice. */
        $response = $this->getJson(route('api.telegram.ai.owner-messages'))->assertOk();
        $this->assertSame(['todo' => 1, 'voices' => 1, 'all' => 2], $response->json('counts'));
        $this->assertSame('voice', $response->json('data.0.kind'));
        $this->assertSame(6, $response->json('data.0.seconds'));
        $this->assertNull($response->json('data.0.file_url'));
        $this->assertSame('Afzal', $response->json('people.0.name'));

        /* Everything he wrote by hand. */
        $this->assertSame('Нарх кани?', $this->getJson(route('api.telegram.ai.owner-messages', ['show' => 'all']))->json('data.0.text'));

        /* Written down: it leaves "not written yet". */
        $voice = TelegramOwnerMessage::query()->where('message_id', 10)->firstOrFail();

        $this->patchJson(route('api.telegram.ai.owner-messages.update', $voice), ['transcript' => ' Тезроқ нарх бер ', 'link' => ''])
            ->assertOk()
            ->assertJsonPath('data.transcript', 'Тезроқ нарх бер');

        $this->assertNotNull($voice->refresh()->transcribed_at);
        $this->assertNull($voice->link);
        $this->assertSame(0, $this->getJson(route('api.telegram.ai.owner-messages'))->json('counts.todo'));

        /* Emptied again: back to the list. */
        $this->patchJson(route('api.telegram.ai.owner-messages.update', $voice), ['transcript' => ''])->assertOk();
        $this->assertNull($voice->refresh()->transcribed_at);
    }

    public function test_the_ai_words_just_before_his_voice_are_shown(): void
    {
        $person = $this->person();

        TelegramAiCall::query()->create([
            'area' => 'penalties', 'kind' => 'comment', 'mode' => 'live', 'status' => 'ok', 'used' => true,
            'operation_user_id' => $person->id, 'answer' => ['text' => 'Нарх ёзиб қўй'],
        ]);

        app(OwnerMessageLog::class)->record($person, null, 555, 10, null, TelegramOwnerMessage::KIND_VOICE, null, 4, now()->addMinute()->getTimestamp());

        $this->getJson(route('api.telegram.ai.owner-messages'))
            ->assertOk()
            ->assertJsonPath('data.0.before.text', 'Нарх ёзиб қўй');
    }

    public function test_a_voice_not_caught_is_added_by_hand_and_can_be_deleted(): void
    {
        $person = $this->person();

        $this->postJson(route('api.telegram.ai.owner-messages.store'), [
            'operation_user_id' => $person->id,
            'link' => 'https://t.me/c/1/2',
            'transcript' => 'Жигар, тезроқ',
            'sent_at' => '2026-11-20T17:42',
        ])->assertCreated()
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.person.name', 'Afzal');

        $row = TelegramOwnerMessage::query()->firstOrFail();
        $this->assertSame('https://t.me/c/1/2', $row->link);
        $this->assertSame('2026-11-20 17:42', $row->sent_at->format('Y-m-d H:i'));

        $this->postJson(route('api.telegram.ai.owner-messages.store'), ['transcript' => ''])->assertUnprocessable();

        $this->deleteJson(route('api.telegram.ai.owner-messages.destroy', $row))->assertOk();
        $this->assertSame(0, TelegramOwnerMessage::query()->count());
    }

    public function test_the_voice_file_is_played_from_storage(): void
    {
        $person = $this->person();
        $row = app(OwnerMessageLog::class)->record($person, null, 555, 10, null, TelegramOwnerMessage::KIND_VOICE, null, 4);

        $this->get(route('api.telegram.ai.owner-messages.file', $row))->assertNotFound();

        $file = OwnerMessageLog::DIRECTORY . '/test-' . $row->id . '.ogg';
        $path = OwnerMessageLog::path($file);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, 'OggS');

        try {
            $row->forceFill(['file' => $file])->save();

            $this->assertNotNull($this->getJson(route('api.telegram.ai.owner-messages'))->json('data.0.file_url'));
            $this->get(route('api.telegram.ai.owner-messages.file', $row))->assertOk()->assertHeader('Content-Type', 'audio/ogg');
        } finally {
            @unlink($path);
        }
    }

    public function test_the_page_opens(): void
    {
        $this->get(route('driver-check.ai.voices'))->assertOk()->assertSee('Добавить голосовое вручную');
    }

    /*
    |--------------------------------------------------------------------------
    | Voices and videos caught from Telegram, both ways
    |--------------------------------------------------------------------------
    */

    /**
     * A message as MadelineProto hands it, built without the API: the
     * download fails and the row stays without a file, as on a bad day.
     */
    private function telegramMessage(object $media, int $id, int $chatId = 555): PrivateMessage
    {
        $message = (new ReflectionClass(PrivateMessage::class))->newInstanceWithoutConstructor();

        $this->fill($message, [
            'id' => $id,
            'chatId' => $chatId,
            'senderId' => $chatId,
            'date' => now()->getTimestamp(),
            'message' => '',
            'media' => $media,
            'replyToMsgId' => null,
        ]);

        return $message;
    }

    private function media(string $class, int $seconds): object
    {
        $media = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        $this->fill($media, ['duration' => $class === Voice::class ? $seconds : (float) $seconds, 'size' => 1000]);

        return $media;
    }

    /** Readonly properties are set from the class that declares them. */
    private function fill(object $object, array $values): void
    {
        foreach ($values as $name => $value) {
            $declaring = (new ReflectionProperty($object, $name))->getDeclaringClass()->getName();

            Closure::bind(function () use ($name, $value): void {
                $this->{$name} = $value;
            }, $object, $declaring)();
        }
    }

    public function test_his_voice_right_after_our_text_is_his_and_ours_is_passed_by(): void
    {
        $person = $this->person();
        $log = app(OwnerMessageLog::class);

        /* Our penalty text a moment ago: the old way read his voice as ours. */
        OwnMessages::mark(555);

        $this->assertTrue($log->outgoingMedia($this->telegramMessage($this->media(Voice::class, 5), 20), null));

        $row = TelegramOwnerMessage::query()->sole();
        $this->assertSame([TelegramOwnerMessage::DIRECTION_OUT, 'voice', 5], [$row->direction, $row->kind, $row->seconds]);
        $this->assertNotNull($person->refresh()->owner_wrote_at);

        /* A voice of the auto replies: marked, passed by, the mark used up. */
        OwnMessages::markMedia(555);
        $this->assertTrue($log->outgoingMedia($this->telegramMessage($this->media(Voice::class, 3), 21), null));
        $this->assertSame(1, TelegramOwnerMessage::query()->count());

        $this->assertTrue($log->outgoingMedia($this->telegramMessage($this->media(Voice::class, 4), 22), null));
        $this->assertSame(2, TelegramOwnerMessage::query()->count());

        /* A GIF of ours takes its mark too; a GIF of his goes the text way. */
        OwnMessages::markMedia(555);
        $this->assertTrue($log->outgoingMedia($this->telegramMessage($this->media(Gif::class, 2), 23), null));
        $this->assertFalse($log->outgoingMedia($this->telegramMessage($this->media(Gif::class, 2), 24), null));
    }

    public function test_a_persons_voice_and_video_to_him_are_kept(): void
    {
        $this->person();
        $log = app(OwnerMessageLog::class);

        $log->incomingMedia($this->telegramMessage($this->media(Voice::class, 7), 30), null);
        $log->incomingMedia($this->telegramMessage($this->media(Video::class, 12), 31), null);

        /* A stranger's voice: not ours to keep. */
        $log->incomingMedia($this->telegramMessage($this->media(Voice::class, 7), 32, 999), null);

        $this->assertSame(
            [['voice', 'in', 7], ['video', 'in', 12]],
            TelegramOwnerMessage::query()->orderBy('id')->get()->map(fn ($row) => [$row->kind, $row->direction, $row->seconds])->all(),
        );

        /* On the panel, waiting for the words; by direction too. */
        $response = $this->getJson(route('api.telegram.ai.owner-messages', ['side' => 'in']))->assertOk();
        $this->assertSame(2, $response->json('counts.todo'));
        $this->assertSame('in', $response->json('data.0.direction'));
        $this->assertSame(0, $this->getJson(route('api.telegram.ai.owner-messages', ['side' => 'out']))->json('counts.todo'));
    }

    public function test_the_developer_reads_the_voices_with_their_words(): void
    {
        $person = $this->person();
        $person->forceFill(['telegram_username' => 'afzal'])->save();

        $log = app(OwnerMessageLog::class);
        $voice = $log->record($person, null, 555, 40, null, TelegramOwnerMessage::KIND_VOICE, null, 5);
        $log->record($person, null, 555, 41, null, TelegramOwnerMessage::KIND_VOICE, null, 3, direction: TelegramOwnerMessage::DIRECTION_IN);
        $voice->forceFill(['transcript' => 'Тезроқ нарх бер'])->save();

        /* No token: the address does not exist. */
        config()->set('services.telegram.report_token', str_repeat('t', 40));
        $this->getJson('/api/telegram/report/voices')->assertNotFound();

        $response = $this->getJson('/api/telegram/report/voices', ['Authorization' => 'Bearer ' . str_repeat('t', 40)])->assertOk();

        $this->assertSame(2, $response->json('summary.spoken'));
        $this->assertSame(1, $response->json('summary.spoken_in'));
        $this->assertSame(1, $response->json('summary.written'));

        $written = $this->getJson('/api/telegram/report/voices?written=1', ['Authorization' => 'Bearer ' . str_repeat('t', 40)])->json('messages');
        $this->assertSame(['Тезроқ нарх бер'], array_column($written, 'transcript'));

        /* The panel links the person's chat. */
        $this->assertSame('https://t.me/afzal', $this->getJson(route('api.telegram.ai.owner-messages', ['show' => 'all']))->json('data.0.chat_url'));

        /* ...and the message itself, written by the system. */
        $this->assertMatchesRegularExpression(
            '~^tg://openmessage\?user_id=555&message_id=4[01]$~',
            $this->getJson(route('api.telegram.ai.owner-messages', ['show' => 'all']))->json('data.0.message_url'),
        );
    }

    public function test_a_person_known_only_by_the_username_is_read_too(): void
    {
        OperationUser::query()->create(['name' => 'Umida', 'name_normalized' => 'umida', 'telegram_username' => '@UmidaEgs']);

        $telegram = new class
        {
            public object $messages;

            public array $peers = [];

            public function __construct()
            {
                $outer = $this;
                $this->messages = new class ($outer)
                {
                    public function __construct(private object $outer)
                    {
                    }

                    public function getHistory(array $params): array
                    {
                        $this->outer->peers[] = $params['peer'];

                        return ['messages' => $params['offset_id'] === 0 ? [[
                            '_' => 'message', 'id' => 7, 'out' => true, 'date' => now()->subDay()->getTimestamp(), 'message' => '',
                            'media' => ['_' => 'messageMediaDocument', 'document' => ['size' => 10, 'attributes' => [['_' => 'documentAttributeAudio', 'voice' => true, 'duration' => 6]]]],
                        ]] : []];
                    }
                };
            }

            public function getId(string $peer): int
            {
                return $peer === '@UmidaEgs' ? 777 : 0;
            }

            public function downloadToFile(array $media, string $path): string
            {
                return $path;
            }
        };

        $backfill = app(OwnerMessageBackfill::class);
        $backfill->request(7);
        $backfill->tick($telegram, null);

        $this->assertSame([777], $telegram->peers);
        $row = TelegramOwnerMessage::query()->sole();
        $this->assertSame([777, 7], [(int) $row->chat_id, (int) $row->message_id]);
        $this->assertSame('tg://openmessage?user_id=777&message_id=7', $this->getJson(route('api.telegram.ai.owner-messages', ['show' => 'all']))->json('data.0.message_url'));
    }

    /** A raw MTProto message with a document of these attributes. */
    private static function raw(int $id, int $daysAgo, bool $out, array $attributes, int $bytes = 2000): array
    {
        return [
            '_' => 'message',
            'id' => $id,
            'out' => $out,
            'date' => now()->subDays($daysAgo)->getTimestamp(),
            'message' => '',
            'media' => ['_' => 'messageMediaDocument', 'document' => ['size' => $bytes, 'attributes' => $attributes]],
        ];
    }

    public function test_the_chats_are_read_back_and_every_voice_and_video_is_kept(): void
    {
        $person = $this->person();

        $voice = static fn (int $seconds) => [['_' => 'documentAttributeAudio', 'voice' => true, 'duration' => $seconds]];

        $history = [
            self::raw(60, 1, true, $voice(6)),                                                            /* his voice */
            self::raw(59, 1, true, $voice(0)),                                                            /* an auto reply's voice: ours */
            self::raw(58, 2, false, $voice(9)),                                                           /* theirs */
            self::raw(57, 2, false, [['_' => 'documentAttributeVideo', 'round_message' => true, 'duration' => 8]]),
            self::raw(56, 3, false, [['_' => 'documentAttributeVideo', 'duration' => 30], ['_' => 'documentAttributeAnimated']]), /* a GIF */
            self::raw(55, 3, true, [['_' => 'documentAttributeVideo', 'duration' => 20]], 90 * 1024 * 1024), /* a video too big for a file */
            ['_' => 'message', 'id' => 54, 'out' => false, 'date' => now()->subDays(4)->getTimestamp(), 'message' => 'ок'],
            self::raw(53, 9, true, $voice(5)),                                                            /* older than 7 days */
        ];

        $telegram = new class ($history)
        {
            public object $messages;

            public array $downloaded = [];

            public function __construct(array $history)
            {
                $this->messages = new class ($history)
                {
                    public array $asked = [];

                    public function __construct(private array $history)
                    {
                    }

                    public function getHistory(array $params): array
                    {
                        $this->asked[] = $params;

                        $older = array_values(array_filter(
                            $this->history,
                            static fn (array $m): bool => $params['offset_id'] === 0 || $m['id'] < $params['offset_id'],
                        ));

                        return ['messages' => array_slice($older, 0, $params['limit'])];
                    }
                };
            }

            public function downloadToFile(array $media, string $path): string
            {
                $this->downloaded[] = $path;
                file_put_contents($path, 'OggS');

                return $path;
            }
        };

        $backfill = app(OwnerMessageBackfill::class);

        /* Nothing asked: nothing read. */
        $backfill->tick($telegram, null);
        $this->assertSame([], $telegram->messages->asked);

        $this->postJson(route('api.telegram.ai.owner-messages.backfill'), ['days' => 7])->assertOk();

        try {
            $backfill->tick($telegram, null);

            $this->assertSame(
                [[60, 'out', 'voice', 6], [58, 'in', 'voice', 9], [57, 'in', 'video_note', 8], [55, 'out', 'video', 20]],
                TelegramOwnerMessage::query()->orderByDesc('message_id')->get()
                    ->map(fn ($row) => [$row->message_id, $row->direction, $row->kind, $row->seconds])->all(),
            );

            /* Files for all but the big video. */
            $this->assertCount(3, $telegram->downloaded);
            $this->assertNull(TelegramOwnerMessage::query()->where('message_id', 55)->value('file'));

            $status = $this->getJson(route('api.telegram.ai.owner-messages'))->assertOk()->json('backfill');
            $this->assertTrue($status['done']);
            $this->assertSame([1, 1, 5, 4], [$status['people_total'], $status['people_done'], $status['found'], $status['kept']]);

            /* Done: the next tick reads nothing; asked again, nothing is taken twice. */
            $asked = count($telegram->messages->asked);
            $backfill->tick($telegram, null);
            $this->assertCount($asked, $telegram->messages->asked);

            $backfill->request(7);
            $backfill->tick($telegram, null);
            $this->assertSame(4, TelegramOwnerMessage::query()->count());
            $this->assertSame(4, $this->getJson(route('api.telegram.ai.owner-messages'))->json('backfill.already'));
        } finally {
            foreach (TelegramOwnerMessage::query()->whereNotNull('file')->pluck('file') as $file) {
                @unlink(OwnerMessageLog::path($file));
            }
        }
    }
}
