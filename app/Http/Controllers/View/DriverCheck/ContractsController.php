<?php

declare(strict_types=1);

namespace App\Http\Controllers\View\DriverCheck;

use App\Application\Telegram\Contracts\ContractCrm;
use App\Application\Telegram\Contracts\ContractFilters;
use App\Application\Telegram\Contracts\ContractReader;
use App\Application\Telegram\Services\DutyOwners;
use App\Exports\ContractsExport;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramContract;
use App\Models\Telegram\TelegramListener;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Driver Check > Contracts (the owner, 12-22): how far the group is read,
 * the contracts with the lawyer's terms, whether the terms are in the CRM,
 * and the same list as Excel.
 */
final class ContractsController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, ContractReader $reader, ContractCrm $crm, DutyOwners $owners)
    {
        $filters = ContractFilters::from($request);
        $clients = TelegramContract::query()->where('party', TelegramContract::PARTY_CLIENT);
        $key = $owners->owner(TelegramListener::DUTY_CONTRACTS);

        return view('pages.driver-check.contracts', [
            'filters' => $filters,
            'contracts' => $filters->query()->orderByDesc('message_id')->paginate(self::PER_PAGE)->withQueryString(),
            'reader' => $reader->progress(),
            'crm' => $crm->progress(),
            'owner' => $key === null ? 'Driver Check' : (string) TelegramListener::query()->where('key', $key)->value('name'),
            'parties' => TelegramContract::query()->whereNotNull('party')->distinct()->orderBy('party')->pluck('party'),
            'companies' => TelegramContract::query()->whereNotNull('company')->distinct()->orderBy('company')->pluck('company'),
            'stats' => [
                'total' => TelegramContract::query()->count(),
                'clients' => (clone $clients)->count(),
                'answered' => (clone $clients)->whereNotNull('answered_at')->count(),
                'none' => (clone $clients)->whereNull('answered_at')->count(),
                'review' => TelegramContract::query()->where('needs_review', true)->count(),
            ],
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        /* Six thousand contracts of 28 columns are built in memory. */
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        return Excel::download(new ContractsExport(ContractFilters::from($request)), 'contracts-' . now()->format('Y-m-d') . '.xlsx');
    }
}
