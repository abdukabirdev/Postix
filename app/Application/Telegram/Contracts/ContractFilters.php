<?php

declare(strict_types=1);

namespace App\Application\Telegram\Contracts;

use App\Models\Telegram\TelegramContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What the contracts page shows - and what its Excel takes: the same
 * filters, so the file is the list on the screen, all of its pages.
 */
final class ContractFilters
{
    public const ANSWERS = ['answered', 'none', 'review'];

    public function __construct(
        public readonly string $search = '',
        public readonly string $party = '',
        public readonly string $company = '',
        public readonly string $answer = '',
        public readonly ?Carbon $from = null,
        public readonly ?Carbon $to = null,
        public readonly string $crm = '',
    ) {}

    public static function from(Request $request): self
    {
        $text = static fn (string $key): string => is_string($request->query($key)) ? trim($request->query($key)) : '';

        $from = self::day($text('from'));
        $to = self::day($text('to'));

        if ($from !== null && $to !== null && $from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return new self(
            $text('q'),
            $text('party'),
            $text('company'),
            in_array($text('answer'), self::ANSWERS, true) ? $text('answer') : '',
            $from,
            $to,
            in_array($text('crm'), ContractCrm::STATUSES, true) ? $text('crm') : '',
        );
    }

    /**
     * @return array<string, string> what is set, for the links
     */
    public function toQuery(): array
    {
        return array_filter([
            'q' => $this->search,
            'party' => $this->party,
            'company' => $this->company,
            'answer' => $this->answer,
            'crm' => $this->crm,
            'from' => (string) $this->from?->format('Y-m-d'),
            'to' => (string) $this->to?->format('Y-m-d'),
        ], static fn (string $value): bool => $value !== '');
    }

    public function query(): Builder
    {
        return TelegramContract::query()
            ->when($this->search !== '', function (Builder $query): void {
                $like = '%' . addcslashes($this->search, '%_\\') . '%';

                $query->where(function (Builder $query) use ($like): void {
                    foreach (['counterparty', 'contract_number', 'inn', 'manager'] as $column) {
                        $query->orWhere($column, 'like', $like);
                    }
                });
            })
            ->when($this->party !== '', fn (Builder $query) => $query->where('party', $this->party))
            ->when($this->company !== '', fn (Builder $query) => $query->where('company', $this->company))
            ->when($this->answer === 'answered', fn (Builder $query) => $query->whereNotNull('answered_at'))
            /* The lawyer answers clients only: a carrier without an answer is not waiting for one. */
            ->when($this->answer === 'none', fn (Builder $query) => $query->whereNull('answered_at')->where('party', TelegramContract::PARTY_CLIENT))
            ->when($this->answer === 'review', fn (Builder $query) => $query->where('needs_review', true))
            ->when($this->crm === ContractCrm::WAITING, fn (Builder $query) => $query->whereNotNull('answered_at')->whereNull('crm_status'))
            ->when($this->crm !== '' && $this->crm !== ContractCrm::WAITING, fn (Builder $query) => $query->where('crm_status', $this->crm))
            ->when($this->from, fn (Builder $query) => $query->where('posted_at', '>=', $this->from->copy()->startOfDay()))
            ->when($this->to, fn (Builder $query) => $query->where('posted_at', '<=', $this->to->copy()->endOfDay()));
    }

    private static function day(string $value): ?Carbon
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::createFromFormat('Y-m-d', $value)->startOfDay() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
