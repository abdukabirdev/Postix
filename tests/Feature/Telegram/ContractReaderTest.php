<?php

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Contracts\ContractCard;
use App\Application\Telegram\Contracts\ContractReader;
use App\Application\Telegram\Contracts\LawyerTerms;
use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramContractMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * messages.getHistory as Telegram answers it: newest first, offset_id is
 * exclusive, a negative add_offset goes up from it.
 */
final class FakeContractsHistory
{
    /** @var array<int, array<string, mixed>> */
    public array $all = [];

    public ?string $fail = null;

    public int $calls = 0;

    public function getHistory(array $q): array
    {
        $this->calls++;

        if ($this->fail !== null) {
            throw new RuntimeException($this->fail);
        }

        krsort($this->all);
        $list = array_values($this->all);
        $start = $q['offset_id'] === 0 ? 0 : count(array_filter($list, static fn (array $m): bool => $m['id'] >= $q['offset_id']));
        $from = $start + $q['add_offset'];
        $to = $from + $q['limit'];

        return [
            'messages' => array_slice($list, max(0, $from), max(0, $to - max(0, $from))),
            'users' => [['_' => 'user', 'id' => 8444270844, 'first_name' => 'Алишер', 'last_name' => 'Юлдашев']],
        ];
    }
}

class ContractReaderTest extends TestCase
{
    private const LAWYER = 8444270844;

    private const BOT = 7465833893;

    private const TERMS_80 = 'Работать с предоплатой не мене 80% и после зачисления денег поставить машину, остальное 20% оплата  в течение 5 дней после выгрузки';

    private FakeContractsHistory $history;

    private object $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['telegram_contract_messages', 'telegram_contracts', 'telegram_settings', 'telegram_listeners'] as $table) {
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

        $this->history = new FakeContractsHistory();
        $this->telegram = (object) ['messages' => $this->history];
    }

    private function card(string $number = 'EGS-2026-0001', string $party = 'Клиент'): string
    {
        return "#EGS\nГруппа договоров: {$party}\nКонтрагент: ООО «TEST CLIENT»\nИНН: 300000001\nСтрана: Узбекистан\n"
            . "Номер контракта: {$number}\nВалюта: UZS\nТип оплаты: Перечисление\nКод банка: 01158\n"
            . "Банк: КАПИТАЛБАНК\" АТ Банкининг  \"КАПИТАЛ 24\" Чакана бизнес ф-ли;\nРассчетный счет: 2020 8000 0000 0000 0001\nКод НДС: 0\n\n"
            . 'Менеджер: TESTOVA TEST TEST QIZI';
    }

    private function message(int $id, string $text, int $from = self::BOT, ?int $replyTo = null, array $more = []): void
    {
        $this->history->all[$id] = $more + [
            '_' => 'message',
            'id' => $id,
            'date' => 1798000000 + $id,
            'from_id' => $from,
            'message' => $text,
        ] + ($replyTo === null ? [] : ['reply_to' => ['reply_to_msg_id' => $replyTo]]);
    }

    private function tick(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            app(ContractReader::class)->tick($this->telegram);
        }
    }

    public function test_a_card_and_the_answer_become_one_row_of_columns(): void
    {
        $this->message(5, $this->card());
        $this->message(7, self::TERMS_80, self::LAWYER, 5);
        $this->tick();

        $row = TelegramContract::query()->sole();

        $this->assertSame(
            ['EGS', 'Клиент', 'ООО «TEST CLIENT»', '300000001', 'Узбекистан', 'EGS-2026-0001', 'UZS', 'Перечисление', '01158', '20208000000000000001', null, 'TESTOVA TEST TEST QIZI'],
            [$row->company, $row->party, $row->counterparty, $row->inn, $row->country, $row->contract_number, $row->currency, $row->payment_type, $row->bank_code, $row->account, $row->vat_code, $row->manager],
        );
        $this->assertSame(['work', 80, true, true, 20, 'after_unloading', 5], [
            $row->decision, $row->prepayment_percent, $row->prepayment_minimum, $row->vehicle_after_payment, $row->rest_percent, $row->rest_due, $row->rest_days,
        ]);
        $this->assertSame('Алишер Юлдашев', $row->answered_by);
        $this->assertSame(self::TERMS_80, $row->answer_text);
        $this->assertSame(1798000005, $row->posted_at->getTimestamp());
        $this->assertSame(1798000007, $row->answered_at->getTimestamp());
        $this->assertFalse($row->needs_review);
    }

    public function test_the_whole_history_is_read_in_order_then_only_the_new(): void
    {
        /* 750 messages with holes in the ids: more than one tick takes. */
        for ($i = 1; $i <= 750; $i++) {
            $this->message($i * 2, $this->card("N-{$i}"));
        }

        $this->tick();
        $this->assertSame(500, TelegramContract::query()->count());
        $this->assertNull(app(ContractReader::class)->state()['caught_up_at']);

        $this->tick();
        $this->assertSame(750, TelegramContract::query()->count());
        $this->assertSame(array_map(static fn (int $i): string => "N-{$i}", range(1, 750)), TelegramContract::query()->orderBy('id')->pluck('contract_number')->all());
        $this->assertNotNull(app(ContractReader::class)->state()['caught_up_at']);

        $this->message(1600, $this->card('NEW'));
        $calls = $this->history->calls;
        $this->tick();
        $this->assertSame(751, TelegramContract::query()->count());
        $this->assertSame(2, $this->history->calls - $calls);
    }

    public function test_an_edit_is_taken_and_nothing_goes_twice(): void
    {
        $this->message(5, $this->card());
        $this->message(7, 'Работать с предоплатой 100%', self::LAWYER, 5);
        $this->tick();

        $this->history->all[5]['message'] = $this->card('EGS-2026-FIXED');
        $this->history->all[7]['message'] = self::TERMS_80;
        $this->tick();
        $this->assertSame(100, TelegramContract::query()->sole()->prepayment_percent, 'edits are looked for every ten minutes');

        $this->travel(11)->minutes();
        $this->tick();

        $row = TelegramContract::query()->sole();
        $this->assertSame('EGS-2026-FIXED', $row->contract_number);
        $this->assertSame(80, $row->prepayment_percent);
        $this->assertSame(1, TelegramContractMessage::query()->count());
    }

    public function test_the_later_terms_count_and_a_talk_is_only_kept(): void
    {
        $this->message(5, $this->card());
        $this->message(6, 'Работать с предоплатой 100%', self::LAWYER, 5);
        $this->message(7, 'aka klient 80 ga rozi', 887162370, 6);
        $this->message(8, self::TERMS_80, self::LAWYER, 7);
        $this->message(9, 'Ок', self::LAWYER, 5);
        $this->message(10, 'Assalomu alaykum', 887162370);
        $this->tick();

        $row = TelegramContract::query()->sole();
        $this->assertSame(80, $row->prepayment_percent);
        $this->assertSame(1798000008, $row->answered_at->getTimestamp());
        $this->assertSame("Работать с предоплатой 100%\n" . self::TERMS_80 . "\nОк", $row->answer_text);
        $this->assertSame(4, $row->messages()->count());
        $this->assertNull(TelegramContractMessage::query()->where('message_id', 10)->sole()->telegram_contract_id);
    }

    public function test_an_answer_without_terms_is_marked_for_a_client_only(): void
    {
        $this->message(5, $this->card());
        $this->message(6, 'Уточните ИНН!', self::LAWYER, 5);
        $this->message(7, $this->card('C-1', 'Перевозчик'));
        $this->message(8, 'Тушунарли', self::LAWYER, 7);
        $this->tick();

        $this->assertSame([true, false], TelegramContract::query()->orderBy('id')->get()->pluck('needs_review')->all());
        $this->assertNull(TelegramContract::query()->first()->decision);
    }

    public function test_a_refusal_of_telegram_is_told_and_tried_again(): void
    {
        $this->history->fail = 'CHANNEL_PRIVATE';
        $this->tick();
        $this->assertSame('CHANNEL_PRIVATE', app(ContractReader::class)->state()['error']);

        $this->history->fail = null;
        $this->message(5, $this->card());
        $this->tick();
        $this->assertNull(app(ContractReader::class)->state()['error']);
        $this->assertSame(1, TelegramContract::query()->count());
    }

    public function test_the_card_of_the_old_kind(): void
    {
        $card = ContractCard::parse("Договор клиента OLD-2023\nOLD CLIENT\n00083\nГоловной офис АКБ \"Hamkorbank\"\n20208000000000000002\n300000002\nгород Ташкент\nКвартал 17, дом 12\n\\-\\\n\nTESTOVA O'G'IL TEST");

        $this->assertSame('OLD-2023', $card['contract_number']);
        $this->assertSame('OLD CLIENT', $card['counterparty']);
        $this->assertSame('Клиент', $card['party']);
        $this->assertSame('300000002', $card['inn']);
        $this->assertSame('20208000000000000002', $card['account']);
        $this->assertSame('город Ташкент Квартал 17, дом 12', $card['address']);
        $this->assertNull($card['vat_code']);
        $this->assertSame("TESTOVA O'G'IL TEST", $card['manager']);
        $this->assertNull(ContractCard::parse(self::TERMS_80));
    }

    #[DataProvider('answers')]
    public function test_the_lawyers_words(string $text, array $expected): void
    {
        $terms = LawyerTerms::parse($text);

        $this->assertSame($expected, [
            $terms['decision'], $terms['prepayment_percent'], $terms['prepayment_minimum'], $terms['vehicle_after_payment'],
            $terms['rest_percent'], $terms['rest_due'], $terms['rest_days'], $terms['under_control'], $terms['extra_terms'], $terms['needs_review'],
        ]);
    }

    public static function answers(): array
    {
        return [
            'all before' => ['Работать с условием предоплатой 100%!', ['work', 100, false, null, null, null, null, false, null, false]],
            'days in words' => ['Работать с предоплатой не мене 70% и после зачисления денег поставить машину, остальное 30% оплата  в течение двух дней после выгрузки!!', ['work', 70, true, true, 30, 'after_unloading', 2, false, null, false]],
            'documents' => ['Работать с предоплатой не менее 50% и после зачисления денег поставить машину, остальное 50% оплата после выгрузки в течении 5 дней. Обязательно Ф-1, Ф-2 предоставить в бухгалтерию !', ['work', 50, true, true, 50, 'after_unloading', 5, false, 'обязательно ф-1, ф-2 предоставить в бухгалтерию', false]],
            'typo' => ['Работать с предоплатой не мене 80% и после зачисления денег поставить машину, остальное 20% оплата в тиснение 5 дне после выгрузки', ['work', 80, true, true, 20, 'after_unloading', 5, false, null, false]],
            'no prepayment' => ['Работать с условием оплатой 100% до выгрузки!', ['work', 0, false, null, 100, 'before_unloading', null, false, null, false]],
            'rest unnamed' => ['Работать с 50% предоплатой 50% до выгрузки', ['work', 50, false, null, 50, 'before_unloading', null, false, null, false]],
            'control' => ['Работать с предоплатой 100% и после зачисления денег поставить машину..Под контролем!', ['work', 100, false, true, null, null, null, true, null, false]],
            'management' => ['Работать только с разрешения руководства!', ['approval', null, null, null, null, null, null, false, null, false]],
            'refusal' => ['Не перевозим табачные изделия!!', ['refuse', null, null, null, null, null, null, false, 'табачные изделия', false]],
            'a slip' => ['Работать с предоплатой 500%', ['work', null, false, null, null, null, null, false, null, true]],
            'does not add up' => ['Работать с предоплатой не мене 40% и после зачисления денег поставить машину, остальное 50% оплата в течение 7 дней после выгрузки', ['work', 40, true, true, 50, 'after_unloading', 7, false, null, true]],
        ];
    }

    public function test_the_report_needs_the_token(): void
    {
        config()->set('services.telegram.report_token', str_repeat('t', 40));
        $this->message(5, $this->card());
        $this->message(7, self::TERMS_80, self::LAWYER, 5);
        $this->tick();

        $this->getJson('/api/telegram/report/contracts')->assertNotFound();
        $this->withToken(str_repeat('t', 40))->getJson('/api/telegram/report/contracts')
            ->assertOk()
            ->assertJsonPath('owner', 'driver_check')
            ->assertJsonPath('contracts', 1)
            ->assertJsonPath('reader.last_id', 7)
            ->assertJsonPath('by_party.0.answered', 1)
            ->assertJsonPath('crm.counts.waiting', 1)
            ->assertJsonPath('crm.configured', false)
            ->assertJsonMissingPath('latest.0.account');
    }
}
