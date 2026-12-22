<?php

namespace Tests\Feature;

use App\Application\Zanjeergram\ZanjeergramUpdates;
use App\Models\Role;
use App\Models\User;
use App\Models\ZanjeergramUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Driver Check > ZanjeerGram: the accounts logged in to the desktop client,
 * and its updates - a package uploaded and published on the panel, read by
 * the client from /zanjeergram/updates/v2/current6.
 */
final class ZanjeergramPanelTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        /* The project migrations are MySQL-only: only what the pages read while rendering. */
        foreach (['telegram_settings', 'images', 'users', 'roles', 'zanjeergram_users'] as $table) {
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

        Schema::create('telegram_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_12_18_100000_create_zanjeergram_users_table.php'))->up();

        $this->folder = storage_path('framework/testing/zanjeergram-' . bin2hex(random_bytes(4)));
        config()->set('zanjeergram.updates_path', $this->folder);

        Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00', config('app.timezone')));

        $role = Role::query()->create(['name' => 'driverCheck']);

        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_section_sits_in_the_zanjeer_zone_next_to_the_bots(): void
    {
        $tree = collect(\App\Helpers\DriverCheckNav::tree());
        $keys = $tree->where('zone', 'zanjeer')->pluck('key')->values()->all();

        $this->assertSame(['sender_bot', 'security_bot', 'zanjeergram'], $keys);
        $this->assertSame('/driver-check/zanjeergram/users', $tree->firstWhere('key', 'zanjeergram')['first']);
    }

    public function test_the_users_page_lists_the_accounts_the_last_started_first(): void
    {
        $this->account(111, 'Ali', 'ali_driver', '+998901112233', '7.5.1', '2026-12-20 09:00:00');
        $this->account(222, 'Bobur', 'bobur', '+998907778899', '7.5.0', '2026-12-22 09:30:00');

        $response = $this->get('/driver-check/zanjeergram/users')->assertOk();

        $response->assertSeeInOrder(['Bobur', 'Ali']);
        $response->assertSee('@ali_driver');
        $response->assertSee('+998901112233');
        $response->assertSee('22.12.2026 09:30');
    }

    public function test_the_users_page_finds_by_name_phone_id_and_version(): void
    {
        $this->account(111, 'Ali', 'ali_driver', '+998901112233', '7.5.1');
        $this->account(222, 'Bobur', 'bobur', '+998907778899', '7.5.0');

        $this->get('/driver-check/zanjeergram/users?q=@ali')->assertSee('Ali')->assertDontSee('Bobur');
        $this->get('/driver-check/zanjeergram/users?q=7778899')->assertSee('Bobur')->assertDontSee('ali_driver');
        $this->get('/driver-check/zanjeergram/users?q=111')->assertSee('ali_driver')->assertDontSee('Bobur');
        $this->get('/driver-check/zanjeergram/users?version=7.5.0')->assertSee('Bobur')->assertDontSee('ali_driver');
    }

    public function test_the_users_page_marks_the_published_version(): void
    {
        $this->account(111, 'Ali', 'ali_driver', '+998901112233', '7.5.2');
        $this->upload(7005002)->assertRedirect('/driver-check/zanjeergram/updates');

        $this->get('/driver-check/zanjeergram/users')
            ->assertSee(e(__('driver_check.zanjeergram.users.stats.latest', ['version' => '7.5.2'])), false)
            ->assertSee('7.5.2 · ' . __('driver_check.zanjeergram.users.latest_badge'));
    }

    public function test_nothing_is_published_at_first(): void
    {
        $this->get('/driver-check/zanjeergram/updates')->assertOk()->assertSee(__('driver_check.zanjeergram.updates.none'));

        $this->get('/zanjeergram/updates/v2/current6')->assertOk()->assertExactJson([]);
        $this->assertSame('{}', $this->get('/zanjeergram/updates/v2/current6')->getContent());
    }

    public function test_an_uploaded_package_is_published_and_served_to_the_client(): void
    {
        $this->upload(7005002, required: true)
            ->assertRedirect('/driver-check/zanjeergram/updates')
            ->assertSessionHas('success', __('driver_check.zanjeergram.updates.done.published', ['version' => '7.5.2']));

        $feed = $this->get('/zanjeergram/updates/v2/current6')->assertOk();
        $this->assertSame(
            '{"win64":{"stable":{"released":7005002,"link":"/v2/td-update-win-x64-{version}","required":7005002}}}',
            $feed->getContent(),
        );
        $feed->assertHeaderMissing('Set-Cookie');

        $package = $this->get('/zanjeergram/updates/v2/td-update-win-x64-7005002')->assertOk();
        $this->assertSame('TDUP', substr((string) file_get_contents($package->baseResponse->getFile()->getPathname()), 0, 4));

        /* The client resumes a broken download with Range. */
        $this->withHeaders(['Range' => 'bytes=0-3'])
            ->get('/zanjeergram/updates/v2/td-update-win-x64-7005002')
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-3/275');

        $this->get('/zanjeergram/updates/v2/td-update-win-x64-7005003')->assertNotFound();

        $this->get('/driver-check/zanjeergram/updates')
            ->assertSee('7.5.2')
            ->assertSee(__('driver_check.zanjeergram.updates.required_on', ['version' => '7.5.2']))
            ->assertSee('Checker');
    }

    public function test_only_uploading_does_not_publish(): void
    {
        $this->upload(7005002, publish: false)
            ->assertSessionHas('success', __('driver_check.zanjeergram.updates.done.uploaded', ['version' => '7.5.2']));

        $this->assertNull(app(ZanjeergramUpdates::class)->current());
        $this->assertTrue(app(ZanjeergramUpdates::class)->has(7005002));
        $this->assertSame('{}', $this->get('/zanjeergram/updates/v2/current6')->getContent());
    }

    public function test_the_version_comes_from_the_package_not_its_name(): void
    {
        $this->upload(7005003, name: 'whatever.bin', publish: false)->assertSessionHas('success');

        $this->assertTrue(app(ZanjeergramUpdates::class)->has(7005003));
    }

    public function test_a_file_that_is_not_our_package_is_refused(): void
    {
        $this->upload(7005002, magic: "MZ\x90\x00")
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.not_package'));
        $this->upload(7005002, os: 2)
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.platform'));
        $this->upload(7005002, arch: 2)
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.platform'));
        $this->upload(7005002, channel: 1)
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.channel'));
        $this->upload(12)
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.version'));
        $this->post('/driver-check/zanjeergram/updates', ['publish' => 1])
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.no_file'));

        $this->assertSame([], app(ZanjeergramUpdates::class)->packages());
    }

    public function test_required_is_switched_on_and_off(): void
    {
        $this->upload(7005002);

        $this->post('/driver-check/zanjeergram/updates/required', ['required' => 1])->assertSessionHas('success');
        $this->assertSame(7005002, app(ZanjeergramUpdates::class)->current()['required']);

        $this->post('/driver-check/zanjeergram/updates/required', ['required' => 0])->assertSessionHas('success');
        $this->assertSame(0, app(ZanjeergramUpdates::class)->current()['required']);
    }

    public function test_a_newer_optional_update_keeps_the_earlier_required_one_and_a_step_back_lowers_it(): void
    {
        $this->upload(7005002, required: true);
        $this->upload(7005003);

        $this->assertSame(['released' => 7005003, 'required' => 7005002], $this->state());

        $this->upload(7005004, required: true);
        $this->post('/driver-check/zanjeergram/updates/7005003/publish')->assertSessionHas('success');

        $this->assertSame(['released' => 7005003, 'required' => 7005003], $this->state());
    }

    public function test_the_live_package_cannot_be_deleted_and_another_one_can(): void
    {
        $this->upload(7005002, publish: false);
        $this->upload(7005003);

        $this->delete('/driver-check/zanjeergram/updates/7005003')
            ->assertSessionHas('error', __('driver_check.zanjeergram.updates.errors.delete_current'));
        $this->delete('/driver-check/zanjeergram/updates/7005002')->assertSessionHas('success');

        $this->assertSame([7005003], array_column(app(ZanjeergramUpdates::class)->packages(), 'version'));
    }

    public function test_versions_are_written_the_way_the_client_writes_them(): void
    {
        $this->assertSame('7.5.1', ZanjeergramUpdates::versionName(7005001));
        $this->assertSame('7.6', ZanjeergramUpdates::versionName(7006000));
        $this->assertSame('10.12.103', ZanjeergramUpdates::versionName(10012103));
    }

    private function account(int $id, string $first, string $username, string $phone, string $version, string $seen = '2026-12-22 08:00:00'): void
    {
        $user = new ZanjeergramUser([
            'user_id' => $id,
            'first_name' => $first,
            'username' => $username,
            'phone' => $phone,
            'app_version' => $version,
            'os' => 'Windows 10',
        ]);
        $user->first_seen_at = Carbon::parse('2026-12-18 08:00:00', config('app.timezone'));
        $user->last_seen_at = Carbon::parse($seen, config('app.timezone'));
        $user->timestamps = false;
        $user->save();
    }

    private function upload(
        int $version,
        bool $publish = true,
        bool $required = false,
        ?string $name = null,
        string $magic = 'TDUP',
        int $channel = 0,
        int $os = 0,
        int $arch = 1,
    ) {
        /* The head Packer writes: magic, format 2, channel, os, arch, version (counter, base). */
        $head = $magic . pack('V', 2) . pack('C3', $channel, $os, $arch) . pack('V', 0) . pack('V', $version);
        $path = tempnam(sys_get_temp_dir(), 'zg');
        file_put_contents($path, $head . str_repeat("\x5A", 256));

        $file = new UploadedFile($path, $name ?? ZanjeergramUpdates::PREFIX . $version, 'application/octet-stream', null, true);

        return $this->post('/driver-check/zanjeergram/updates', [
            'package' => $file,
            'publish' => $publish ? 1 : 0,
            'required' => $required ? 1 : 0,
        ]);
    }

    /** @return array{released: int, required: int} */
    private function state(): array
    {
        $current = app(ZanjeergramUpdates::class)->current();

        return ['released' => $current['released'], 'required' => $current['required']];
    }
}
