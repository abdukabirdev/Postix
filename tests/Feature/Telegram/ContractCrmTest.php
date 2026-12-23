<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Contracts\ContractCrm;
use App\Application\Telegram\Contracts\ContractReader;
use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The lawyer's terms into the CRM: one review per INN, the latest; each
 * goes once, and again only when it changed.
 */
class ContractCrmTest extends TestCase
{
    /** @var list<list<array<string, mixed>>> the reviews of every request */
    private array $sent = [];

    /** @var array<string, array<string, mixed>> tin => what the CRM says of it */
    private array $says = [];

    /** @var array{0: array<string, mixed>, 1: int, 2: array<string, string>}|null */
    private ?array $fails = null;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['telegram_contract_messages', 'telegram_contracts', 'telegram_settings'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('telegram_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_12_22_120000_create_telegram_contracts_tables.php'))->up();
        (require base_path('database/migrations/2026_12_23_120000_add_crm_to_telegram_contracts_table.php'))->up();
        (require base_path('database/migrations/2026_12_23_140000_add_crm_flags_to_telegram_contracts_table.php'))->up();

        config(['services.crm.api_url' => 'https://crm.test/api', 'services.crm.contragents_token' => 'zjc_test']);
        $this->travelTo('2026-12-23 12:00:00');
        $this->read(true);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->assertSame('https://crm.test/api/v1/external/contragents/legal-reviews/bulk', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer zjc_test'));
            $this->sent[] = $request['reviews'];

            if ($this->fails !== null) {
                return Http::response(...$this->fails);
            }

            $results = [];

            foreach ($request['reviews'] as $i => $review) {
                $results[] = ($this->says[$review['tin']] ?? ['result' => 'created', 'crm_id' => 5000 + $i]) + ['index' => $i, 'tin' => $review['tin'], 'crm_id' => null];
            }

            return Http::response(['success' => true, 'message' => null, 'data' => ['summary' => [], 'results' => $results]]);
        });
    }

    private function read(bool $done): void
    {
        TelegramSetting::set(ContractReader::STATE, [
            'chat_id' => (int) config('contracts.chat_id'), 'last_id' => 10, 'top_id' => 10, 'started_at' => null,
            'caught_up_at' => $done ? now()->toIso8601String() : null, 'checked_at' => now()->toIso8601String(), 'edits_at' => 0, 'error' => null,
        ]);
    }

    private function contract(int $id, ?string $inn, array $more = []): TelegramContract
    {
        return TelegramContract::query()->create($more + [
            'chat_id' => -100, 'message_id' => $id, 'posted_at' => '2026-12-20 10:00:00', 'party' => 'Клиент',
            'counterparty' => "Client {$id}", 'contract_number' => "N-{$id}", 'inn' => $inn, 'raw_text' => 'x',
            'answered_at' => '2026-12-22 14:40:09', 'answered_by' => 'Алишер Юлдашев', 'answer_text' => 'Работать с предоплатой не мене 80%',
            'decision' => 'work', 'prepayment_percent' => 80, 'prepayment_minimum' => true, 'vehicle_after_payment' => true,
            'rest_percent' => 20, 'rest_due' => 'after_unloading', 'rest_days' => 2,
        ]);
    }

    private function sync(): int
    {
        return app(ContractCrm::class)->sync();
    }

    private function place(TelegramContract $contract): ?string
    {
        return $contract->refresh()->crm_status;
    }

    public function test_an_answer_goes_once_and_again_only_when_it_changed(): void
    {
        $contract = $this->contract(1, '312014196');
        $touched = $contract->refresh()->updated_at;
        $this->travel(1)->minutes();

        $this->assertSame(1, $this->sync());
        $this->assertSame([[[
            'tin' => '312014196', 'decision' => 'work', 'prepayment_percent' => 80, 'prepayment_minimum' => true, 'vehicle_after_payment' => true,
            'rest_percent' => 20, 'rest_due' => 'after_unloading', 'rest_days' => 2, 'under_control' => false, 'extra_terms' => null,
            'answer_text' => 'Работать с предоплатой не мене 80%', 'answered_by' => 'Алишер Юлдашев', 'answered_at' => $contract->answered_at->toIso8601String(),
        ]]], $this->sent);

        $contract->refresh();
        $this->assertSame(['sent', 5000], [$contract->crm_status, $contract->crm_id]);
        $this->assertTrue($contract->updated_at->equalTo($touched));

        $this->assertSame(0, $this->sync());
        $this->assertCount(1, $this->sent);

        $contract->update(['prepayment_percent' => 50, 'rest_percent' => 50]);
        $this->assertSame(1, $this->sync());
        $this->assertSame(50, $this->sent[1][0]['prepayment_percent']);
    }

    public function test_of_several_contracts_of_one_inn_the_latest_answer_goes(): void
    {
        $old = $this->contract(1, '300 000 001', ['answered_at' => '2026-01-10 10:00:00', 'prepayment_percent' => 100]);
        $new = $this->contract(2, '300000001', ['answered_at' => '2026-12-10 10:00:00', 'prepayment_percent' => 30]);
        /* The latest of all says nothing about how to work. */
        $talk = $this->contract(3, '300000001', ['answered_at' => '2026-12-20 10:00:00', 'decision' => null]);

        $this->sync();

        $this->assertSame([30], array_column($this->sent[0], 'prepayment_percent'));
        $this->assertSame(['replaced', 'sent', 'no_decision'], [$this->place($old), $this->place($new), $this->place($talk)]);

        $next = $this->contract(4, '300000001', ['answered_at' => '2026-12-23 11:00:00', 'prepayment_percent' => 40]);
        $this->sync();

        $this->assertSame([40], array_column($this->sent[1], 'prepayment_percent'));
        $this->assertSame(['replaced', 'sent'], [$this->place($new), $this->place($next)]);
    }

    public function test_a_yes_or_no_the_lawyer_did_not_write_is_left_out(): void
    {
        $all = $this->contract(1, '300000001', ['answer_text' => 'Работать с предоплатой 100%', 'prepayment_percent' => 100, 'prepayment_minimum' => false, 'vehicle_after_payment' => null, 'rest_percent' => null, 'rest_due' => null, 'rest_days' => null]);
        $this->contract(2, '300000002', ['answer_text' => 'Работать с разрешения руководства', 'decision' => 'approval', 'prepayment_percent' => null, 'prepayment_minimum' => null, 'vehicle_after_payment' => null]);

        $this->sync();

        $sent = array_column($this->sent[0], null, 'tin');
        $this->assertFalse($sent['300000001']['prepayment_minimum']);
        $this->assertArrayNotHasKey('vehicle_after_payment', $sent['300000001']);
        $this->assertArrayNotHasKey('prepayment_minimum', $sent['300000002']);
        $this->assertNull($sent['300000002']['prepayment_percent'], 'the CRM takes a null elsewhere');

        /* Changed, still not a word about the vehicle: still left out. */
        $all->update(['under_control' => true]);
        $this->sync();
        $this->assertArrayNotHasKey('vehicle_after_payment', $this->sent[1][0]);
        $this->assertSame(0, $this->sync());
    }

    public function test_a_yes_that_stands_in_the_crm_is_taken_away_by_a_no(): void
    {
        $contract = $this->contract(1, '300000001');
        $this->sync();
        $this->assertTrue($this->sent[0][0]['vehicle_after_payment']);

        /* The lawyer wrote again to the same contract. */
        $contract->update(['prepayment_percent' => 100, 'prepayment_minimum' => false, 'vehicle_after_payment' => null]);
        $this->sync();
        $this->assertFalse($this->sent[1][0]['vehicle_after_payment']);
        $this->assertSame(0, $this->sync());

        /* And to another contract of the same INN. */
        $this->contract(2, '300 000 001', ['answered_at' => '2026-12-23 11:00:00', 'prepayment_percent' => 90, 'vehicle_after_payment' => null]);
        $this->sync();
        $this->assertFalse($this->sent[2][0]['vehicle_after_payment']);
        $this->assertSame(0, $this->sync());
    }

    public function test_what_was_sent_before_the_flags_were_kept(): void
    {
        $old = $this->contract(1, '300000001');
        $this->contract(2, '300000002', ['vehicle_after_payment' => null]);
        TelegramContract::query()->where('id', $old->id)->update(['crm_status' => 'sent', 'crm_id' => 5766]);

        $flags = require base_path('database/migrations/2026_12_23_140000_add_crm_flags_to_telegram_contracts_table.php');
        $flags->down();
        $flags->up();

        $this->assertSame([['prepayment_minimum' => true, 'vehicle_after_payment' => true], null], TelegramContract::query()->orderBy('id')->get()->pluck('crm_flags')->all());
    }

    public function test_what_the_crm_did_not_take_is_kept_and_asked_again_a_day_later(): void
    {
        $this->says = [
            '300000001' => ['result' => 'not_found'],
            '300000002' => ['result' => 'invalid', 'errors' => ['rest_days' => ['Не больше 365.']]],
            '300000003' => ['result' => 'outdated', 'crm_id' => 7],
        ];
        $lost = $this->contract(1, '300000001');
        $bad = $this->contract(2, '300000002');
        $later = $this->contract(3, '300000003');

        $this->sync();

        $this->assertSame(['not_found', 'invalid', 'outdated'], [$this->place($lost), $this->place($bad), $this->place($later)]);
        $this->assertSame('rest_days: Не больше 365.', $bad->crm_error);

        $this->travel(23)->hours();
        $this->sync();
        $this->assertCount(1, $this->sent);

        $this->says = [];
        $this->travel(2)->hours();
        $this->sync();
        $this->assertEqualsCanonicalizing(['300000001', '300000002'], array_column($this->sent[1], 'tin'));
        $this->assertSame(['sent', 'sent'], [$this->place($lost), $this->place($bad)]);
        $this->assertNull($bad->crm_error);
    }

    public function test_a_failure_is_said_and_the_same_goes_again_later(): void
    {
        $contract = $this->contract(1, '300000001');
        $this->fails = [['success' => false, 'message' => 'Invalid token'], 401, []];

        $this->assertSame(0, $this->sync());
        $this->assertSame('CRM 401: Invalid token', app(ContractCrm::class)->state()['error']);
        $this->assertSame('error', app(ContractCrm::class)->progress()['status']);
        $this->assertNull($this->place($contract));

        $this->travel(4)->minutes();
        $this->sync();
        $this->assertCount(1, $this->sent, 'not before the five minutes are over');

        $this->fails = [['message' => 'Too many'], 429, ['Retry-After' => '90']];
        $this->travel(2)->minutes();
        $this->sync();
        $this->fails = null;
        $this->travel(91)->seconds();
        $this->sync();

        $this->assertSame('sent', $this->place($contract));
        $this->assertNull(app(ContractCrm::class)->state()['error']);
        $this->assertSame('done', app(ContractCrm::class)->progress()['status']);
    }

    public function test_the_history_goes_in_hundreds_newest_first(): void
    {
        for ($i = 1; $i <= 620; $i++) {
            $this->contract($i, (string) (300000000 + $i), ['answered_at' => now()->subDays(700)->addDays($i)]);
        }

        $this->assertSame(500, $this->sync());
        $this->assertSame([100, 100, 100, 100, 100], array_map('count', $this->sent));
        $this->assertSame('300000620', $this->sent[0][0]['tin']);
        $this->assertSame('sending', app(ContractCrm::class)->progress()['status']);
        $this->assertSame(['sent' => 500, 'waiting' => 120], array_filter(app(ContractCrm::class)->counts()));

        $this->assertSame(120, $this->sync());
        $this->assertSame(0, $this->sync());
    }

    public function test_nothing_goes_without_the_token_or_before_the_group_is_read(): void
    {
        $this->contract(1, '300000001');
        $this->contract(2, '300000002', ['answered_at' => null, 'decision' => null]);

        $this->read(false);
        $this->assertSame(0, $this->sync());
        $this->assertSame('reading', app(ContractCrm::class)->progress()['status']);

        $this->read(true);
        config(['services.crm.contragents_token' => null]);
        $this->artisan('telegram:contracts-crm')->assertSuccessful();
        $this->assertSame('off', app(ContractCrm::class)->progress()['status']);
        $this->assertSame([], $this->sent);

        config(['services.crm.contragents_token' => 'zjc_test']);
        $this->artisan('telegram:contracts-crm')->expectsOutput('sent: 1')->assertSuccessful();
        $this->assertSame(['300000001'], array_column($this->sent[0], 'tin'), 'a client without an answer is not sent');
    }

    #[DataProvider('inns')]
    public function test_the_inn(?string $written, ?string $inn): void
    {
        $this->assertSame($inn, ContractCrm::inn($written));
    }

    public static function inns(): array
    {
        return [
            ['312014196', '312014196'],
            ['302215290.', '302215290'],
            ['302 215-290', '302215290'],
            ['202099756 ОКЭД: 47110', '202099756'],
            ['20208840805673823001', null],
            ['123456', null],
            ['1234567AB', null],
            ['1234567 8AB', null],
            ['', null],
            [null, null],
        ];
    }
}
