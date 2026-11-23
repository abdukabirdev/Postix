<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\OwnerMessageLog;
use App\Models\Role;
use App\Models\Telegram\OperationUser;
use App\Models\Telegram\TelegramAiCall;
use App\Models\Telegram\TelegramOwnerMessage;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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

        foreach (['telegram_owner_messages', 'telegram_ai_calls', 'operation_users', 'images', 'users', 'roles'] as $table) {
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
}
