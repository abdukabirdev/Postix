<?php

declare(strict_types=1);

namespace App\Exports;

use App\Application\Telegram\Contracts\ContractCrm;
use App\Application\Telegram\Contracts\ContractFilters;
use App\Models\Telegram\TelegramContract;
use Carbon\CarbonInterface;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The contracts as an Excel sheet (Driver Check > Contracts): one contract
 * a row, the terms in columns of their own to filter and count by. Dates
 * are dates, percents and days are numbers, an INN or an account is text
 * and keeps every digit. The newest first, by the page's filters.
 */
final class ContractsExport extends DefaultValueBinder implements FromGenerator, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithStyles, WithTitle
{
    private const T = 'driver_check.contracts.';

    /** Column => its width. The order is the sheet's. */
    private const COLUMNS = [
        'posted_at' => 17, 'company' => 8, 'party' => 13, 'counterparty' => 42, 'inn' => 16, 'country' => 14,
        'contract_number' => 18, 'currency' => 8, 'payment_type' => 14, 'manager' => 36,
        'answered_at' => 17, 'decision' => 26, 'prepayment_percent' => 14, 'prepayment_minimum' => 12, 'vehicle_after_payment' => 18,
        'rest_percent' => 11, 'rest_due' => 24, 'rest_days' => 10, 'under_control' => 14, 'extra_terms' => 36, 'answer_text' => 60,
        'needs_review' => 14, 'answered_by' => 20,
        'crm_status' => 24, 'crm_id' => 10, 'crm_sent_at' => 17, 'crm_error' => 36,
        'bank_code' => 13, 'bank' => 40, 'account' => 26, 'vat_code' => 16, 'address' => 40,
    ];

    public function __construct(private readonly ContractFilters $filters) {}

    public function title(): string
    {
        return mb_substr((string) __(self::T . 'title'), 0, 31);
    }

    public function headings(): array
    {
        return array_map(static fn (string $column): string => (string) __(self::T . 'columns.' . $column), array_keys(self::COLUMNS));
    }

    public function generator(): Generator
    {
        foreach ($this->filters->query()->select(['id', 'message_id', ...array_keys(self::COLUMNS)])->orderByDesc('message_id')->lazy(500) as $contract) {
            yield array_map(fn (string $column): mixed => $this->cell($contract, $column), array_keys(self::COLUMNS));
        }
    }

    private function cell(TelegramContract $contract, string $column): mixed
    {
        $value = $contract->{$column};

        return match (true) {
            $column === 'crm_status' => $contract->answered_at === null ? null : (string) __(self::T . 'crm.' . ($value ?? ContractCrm::WAITING)),
            $value === null => null,
            $value instanceof CarbonInterface => ExcelDate::dateTimeToExcel($value),
            $column === 'decision', $column === 'rest_due' => (string) __(self::T . $column . '.' . $value),
            /* "No" is left empty: the sheet reads by what is there. */
            is_bool($value) => $value ? (string) __(self::T . 'yes') : null,
            default => $value,
        };
    }

    public function columnFormats(): array
    {
        return array_fill_keys(array_map($this->letter(...), ['posted_at', 'answered_at', 'crm_sent_at']), 'dd.mm.yyyy hh:mm');
    }

    public function columnWidths(): array
    {
        $widths = [];

        foreach (self::COLUMNS as $column => $width) {
            $widths[$this->letter($column)] = $width;
        }

        return $widths;
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    /** The filter arrows on the heads. */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => static function (AfterSheet $event): void {
                $event->sheet->getDelegate()->setAutoFilter($event->sheet->getDelegate()->calculateWorksheetDimension());
            },
        ];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    private function letter(string $column): string
    {
        return Coordinate::stringFromColumnIndex((int) array_search($column, array_keys(self::COLUMNS), true) + 1);
    }
}
