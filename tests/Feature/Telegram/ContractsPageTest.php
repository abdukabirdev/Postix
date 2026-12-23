<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Contracts\ContractCrm;
use App\Application\Telegram\Contracts\ContractReader;
use App\Models\Role;
use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramSetting;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Tests\TestCase;

/**
 * Driver Check > Contracts: the reading's progress, the list with its
 * filters, and Excel of the same list.
 */
class ContractsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['telegram_contract_messages', 'telegram_contracts', 'telegram_settings', 'images', 'users', 'roles'] as $table) {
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
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_12_22_120000_create_telegram_contracts_tables.php'))->up();
        (require base_path('database/migrations/2026_12_23_120000_add_crm_to_telegram_contracts_table.php'))->up();
        (require base_path('database/migrations/2026_12_23_140000_add_crm_flags_to_telegram_contracts_table.php'))->up();

        app()->setLocale('ru');

        $this->contract(1, 'Альфа', ['decision' => 'work', 'prepayment_percent' => 80, 'prepayment_minimum' => true, 'vehicle_after_payment' => true, 'rest_percent' => 20, 'rest_due' => 'after_unloading', 'rest_days' => 5, 'answered_at' => '2026-12-20 18:53:00', 'answer_text' => 'Работать с предоплатой не мене 80%']);
        $this->contract(2, 'Бета', ['posted_at' => '2026-12-21 10:00:00', 'company' => 'TLS']);
        $this->contract(3, 'Гамма', ['posted_at' => '2026-12-22 10:00:00', 'party' => 'Перевозчик']);
    }

    private function contract(int $id, string $name, array $more = []): void
    {
        TelegramContract::query()->create($more + [
            'chat_id' => -100, 'message_id' => $id, 'posted_at' => '2026-12-20 17:26:00', 'company' => 'EGS', 'party' => 'Клиент',
            'counterparty' => $name, 'contract_number' => "N-{$id}", 'inn' => '300000001', 'account' => '20208000000000000001', 'raw_text' => $name,
        ]);
    }

    private function signIn(string $role = 'driverCheck'): void
    {
        $role = Role::query()->create(['name' => $role]);
        $this->actingAs(User::query()->create(['name' => 'Checker', 'role_id' => $role->id]));
    }

    private function reader(array $state): void
    {
        TelegramSetting::set(ContractReader::STATE, $state + [
            'chat_id' => (int) config('contracts.chat_id'), 'last_id' => 0, 'top_id' => 0, 'started_at' => null,
            'caught_up_at' => null, 'checked_at' => now()->toIso8601String(), 'edits_at' => 0, 'error' => null,
        ]);
    }

    public function test_the_page_shows_the_contracts_and_the_terms(): void
    {
        $this->signIn();

        $this->get('/driver-check/contracts')->assertOk()
            ->assertSee('Чтение ещё не началось')
            ->assertSeeInOrder(['Гамма', 'Бета', 'Альфа'])
            ->assertSee('от 80%')
            ->assertSee('в течение 5 дн. после выгрузки');
    }

    public function test_the_progress_of_the_reading(): void
    {
        $this->signIn();

        $this->reader(['last_id' => 2000, 'top_id' => 8000]);
        $this->get('/driver-check/contracts')->assertSee('Читаю историю группы: 25%');

        $this->reader(['last_id' => 8000, 'top_id' => 8000, 'caught_up_at' => now()->toIso8601String()]);
        $this->get('/driver-check/contracts')->assertSee('Вся группа прочитана');

        $this->reader(['error' => 'CHANNEL_PRIVATE']);
        $this->get('/driver-check/contracts')->assertSee('Группа не читается')->assertSee('CHANNEL_PRIVATE');

        $this->reader(['last_id' => 8000, 'checked_at' => now()->subMinutes(10)->toIso8601String()]);
        $this->get('/driver-check/contracts')->assertSee('Чтение остановилось');
    }

    public function test_where_the_terms_stand_in_the_crm(): void
    {
        $this->signIn();
        $this->reader(['last_id' => 8, 'top_id' => 8, 'caught_up_at' => now()->toIso8601String()]);
        $this->get('/driver-check/contracts')->assertOk()->assertSee('Отправка в CRM выключена');

        config(['services.crm.contragents_token' => 'zjc_test']);
        $this->get('/driver-check/contracts')->assertSee('Отправка в CRM не работает');

        TelegramSetting::set(ContractCrm::STATE, ['checked_at' => now()->toIso8601String()]);
        $this->get('/driver-check/contracts')->assertSee('Отправляю условия в CRM: осталось 1')->assertSee('Ждёт отправки: 1');

        TelegramContract::query()->where('message_id', 1)->update(['crm_status' => 'invalid', 'crm_id' => 5766, 'crm_error' => 'rest_days: Не больше 365.']);
        $this->get('/driver-check/contracts?crm=invalid')->assertSee('Условия юриста в CRM')
            ->assertSee('CRM не приняла: 1')->assertSee('ID 5766')->assertSee('rest_days: Не больше 365.')
            ->assertSee('Альфа')->assertDontSee('Бета');
    }

    public function test_the_filters(): void
    {
        $this->signIn();

        $seen = fn (string $query): array => $this->get('/driver-check/contracts?' . $query)->assertOk()->viewData('contracts')->pluck('counterparty')->all();

        $this->assertSame(['Бета'], $seen('answer=none'));
        $this->assertSame(['Альфа'], $seen('answer=answered'));
        $this->assertSame(['Гамма'], $seen('party=' . urlencode('Перевозчик')));
        $this->assertSame(['Бета'], $seen('company=TLS'));
        $this->assertSame(['Бета'], $seen('q=N-2'));
        $this->assertSame(['Бета'], $seen('from=2026-12-21&to=2026-12-21'));
        $this->assertSame(['Альфа'], $seen('crm=waiting'));
        $this->assertSame([], $seen('crm=sent'));
        $this->assertSame([], $seen('q=%25'));
        $this->assertCount(3, $seen('from=bad&answer=bad'));
    }

    public function test_excel_is_the_filtered_list_with_dates_numbers_and_whole_accounts(): void
    {
        $this->signIn();

        $file = $this->get('/driver-check/contracts/export?answer=answered')->assertOk()->baseResponse->getFile();
        $sheet = IOFactory::load($file->getPathname())->getActiveSheet();
        $rows = $sheet->toArray(null, false, false);
        $row = array_combine($rows[0], $rows[1]);

        $this->assertCount(2, $rows);
        $this->assertSame('2026-12-20 17:26', ExcelDate::excelToDateTimeObject($row['Дата договора'])->format('Y-m-d H:i'));
        $this->assertSame(80, (int) $row['Предоплата, %']);
        $this->assertSame('да', $row['Не менее']);
        $this->assertSame('Работать', $row['Решение']);
        $this->assertSame(5, (int) $row['Дней']);
        $this->assertSame('20208000000000000001', $row['Расчётный счёт']);
        $this->assertSame('Ждёт отправки', $row['CRM']);
    }

    public function test_others_do_not_see_it(): void
    {
        $this->get('/driver-check/contracts')->assertRedirect();
        $this->signIn('operator');
        $this->assertNotSame(200, $this->get('/driver-check/contracts/export')->getStatusCode());
    }
}
