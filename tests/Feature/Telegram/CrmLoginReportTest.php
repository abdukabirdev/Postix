<?php

namespace Tests\Feature\Telegram;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * GET /api/telegram/report/crm-login: a fresh CRM login with the .env
 * login and what the CRM answered, for the developer (12-14) - never the
 * password or the token.
 */
final class CrmLoginReportTest extends TestCase
{
    private const REPORT_TOKEN = 'rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr';

    private const PASSWORD = 'secret-pass-123';

    private bool $refused = false;

    private int $logins = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.report_token' => self::REPORT_TOKEN,
            'services.crm.api_url' => 'https://crm.test/api',
            'services.crm.email' => 'bot@example.test',
            'services.crm.password' => self::PASSWORD,
        ]);
        Cache::put('crm_api_token', 'the-bots-token', now()->addDay());

        Http::fake(function (Request $request) {
            $this->logins++;

            return $this->refused
                ? Http::response(['success' => false, 'message' => 'Invalid credentials', 'errors' => 401], 400)
                : Http::response(['token' => 'fresh-crm-token']);
        });
    }

    public function test_a_refused_login_shows_what_the_crm_said(): void
    {
        $this->refused = true;

        $answer = $this->check()->assertOk()->json();

        $this->assertFalse($answer['ok']);
        $this->assertSame(400, $answer['status']);
        $this->assertSame('Invalid credentials', $answer['message']);
        $this->assertFalse($answer['token_given']);
        $this->assertSame('bo***@example.test', $answer['email']);
        $this->assertSame(strlen(self::PASSWORD), $answer['password_length']);
        $this->assertFalse($answer['password_has_edge_spaces']);
        $this->assertSame('https://crm.test/api/v1/login', $answer['url']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($answer));
    }

    public function test_a_good_login_is_ok_and_the_bots_token_stays(): void
    {
        $answer = $this->check()->assertOk()->json();

        $this->assertTrue($answer['ok']);
        $this->assertSame(200, $answer['status']);
        $this->assertTrue($answer['token_given']);
        $this->assertTrue($answer['token_cached']);
        $this->assertStringNotContainsString('fresh-crm-token', json_encode($answer));
        $this->assertSame('the-bots-token', Cache::get('crm_api_token'), 'the check does not touch the bot\'s token');
    }

    public function test_a_password_padded_by_the_env_shows(): void
    {
        config(['services.crm.password' => self::PASSWORD . ' ']);

        $this->assertTrue($this->check()->json('password_has_edge_spaces'));
    }

    public function test_without_the_login_in_the_env_nothing_is_asked(): void
    {
        config(['services.crm.password' => '']);

        $answer = $this->check()->assertOk()->json();

        $this->assertFalse($answer['configured']);
        $this->assertNotNull($answer['error']);
        $this->assertSame(0, $this->logins);
    }

    public function test_without_the_report_token_there_is_no_such_address(): void
    {
        $this->getJson('/api/telegram/report/crm-login')->assertNotFound();
        $this->getJson('/api/telegram/report/crm-login', ['Authorization' => 'Bearer ' . str_repeat('x', 40)])->assertNotFound();
        $this->assertSame(0, $this->logins);
    }

    private function check(): TestResponse
    {
        return $this->getJson('/api/telegram/report/crm-login', ['Authorization' => 'Bearer ' . self::REPORT_TOKEN]);
    }
}
