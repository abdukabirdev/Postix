<?php

namespace Tests\Feature;

use App\Models\ZanjeergramUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The ZanjeerGram desktop client's accounts: POST /api/zanjeergram/users on
 * each start, GET /api/zanjeergram/users/{user_id} for a profile's label.
 */
final class ZanjeergramUsersTest extends TestCase
{
    private const USER_ID = 123456789;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('zanjeergram_users');
        (require base_path('database/migrations/2026_12_18_100000_create_zanjeergram_users_table.php'))->up();

        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_new_account_is_stored(): void
    {
        $this->register($this->body())->assertOk()->assertExactJson(['ok' => true]);

        $user = ZanjeergramUser::query()->sole();
        $this->assertSame(self::USER_ID, $user->user_id);
        $this->assertSame('+998901234567', $user->phone);
        $this->assertSame('example', $user->username);
        $this->assertSame('Имя', $user->first_name);
        $this->assertSame('Фамилия', $user->last_name);
        $this->assertSame('7.5.1', $user->app_version);
        $this->assertSame('Windows 10', $user->os);
        $this->assertSame('2026-12-18 10:00:00', $user->first_seen_at->toDateTimeString());
        $this->assertSame('2026-12-18 10:00:00', $user->last_seen_at->toDateTimeString());
    }

    public function test_a_known_account_is_refreshed_and_keeps_its_first_start(): void
    {
        $this->register($this->body())->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-20 08:30:00', config('app.timezone')));
        $this->register($this->body([
            'phone' => '',
            'username' => 'renamed',
            'first_name' => 'Новое',
            'last_name' => '',
            'app_version' => '7.6.0',
            'os' => 'Windows 11',
        ]))->assertOk()->assertExactJson(['ok' => true]);

        $user = ZanjeergramUser::query()->sole();
        $this->assertSame(self::USER_ID, $user->user_id);
        $this->assertNull($user->phone);
        $this->assertSame('renamed', $user->username);
        $this->assertSame('Новое', $user->first_name);
        $this->assertNull($user->last_name);
        $this->assertSame('7.6.0', $user->app_version);
        $this->assertSame('Windows 11', $user->os);
        $this->assertSame('2026-12-18 10:00:00', $user->first_seen_at->toDateTimeString());
        $this->assertSame('2026-12-20 08:30:00', $user->last_seen_at->toDateTimeString());
    }

    public function test_a_bad_request_is_a_422_and_stores_nothing(): void
    {
        $body = $this->body();
        unset($body['user_id']);

        $this->register($body)->assertStatus(422)->assertJsonPath('ok', false)->assertJsonValidationErrors('user_id');
        $this->register($this->body(['user_id' => 0]))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->register($this->body(['user_id' => 'abc']))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->register($this->body(['username' => str_repeat('a', 65)]))->assertStatus(422)->assertJsonValidationErrors('username');
        $this->register($this->body(['first_name' => ['not', 'a', 'string']]))->assertStatus(422)->assertJsonValidationErrors('first_name');

        $this->assertSame(0, ZanjeergramUser::query()->count());
    }

    public function test_the_lookup_says_only_whether_the_account_uses_zanjeergram(): void
    {
        $this->getJson('/api/zanjeergram/users/' . self::USER_ID)->assertOk()->assertExactJson(['registered' => false]);

        $this->register($this->body())->assertOk();

        $this->getJson('/api/zanjeergram/users/' . self::USER_ID)->assertOk()->assertExactJson(['registered' => true]);
        $this->getJson('/api/zanjeergram/users/987654321')->assertOk()->assertExactJson(['registered' => false]);
        $this->getJson('/api/zanjeergram/users/abc')->assertNotFound();
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function body(array $changes = []): array
    {
        return $changes + [
            'user_id' => self::USER_ID,
            'phone' => '+998901234567',
            'username' => 'example',
            'first_name' => 'Имя',
            'last_name' => 'Фамилия',
            'app_version' => '7.5.1',
            'os' => 'Windows 10',
        ];
    }

    /**
     * As the client sends it: a JSON body without "Accept: application/json".
     *
     * @param array<string, mixed> $body
     */
    private function register(array $body): TestResponse
    {
        return $this->call(
            'POST',
            '/api/zanjeergram/users',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_UNESCAPED_UNICODE),
        );
    }
}
