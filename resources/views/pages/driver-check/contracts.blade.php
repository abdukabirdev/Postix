@extends('layouts.driver-check')

@section('title', __('driver_check.contracts.title'))

{{--
    Driver Check > Contracts (the owner, 12-22: "смотреть прогресс,
    проверить данные и скачать эксель"): how far the group is read, the
    contracts with the lawyer's terms cut into columns, and Excel of the
    same list. Drawn on the server, 50 a page, the newest first; while the
    history is being read the page renews itself. The terms go into the
    CRM's contragent cards by themselves (12-23): the state of that, and
    where each contract stands.
--}}

@section('content')

@php
    $t = 'driver_check.contracts.';
    $number = fn ($value) => number_format((int) $value, 0, '.', ' ');
    $date = fn ($value) => $value ? $value->format('d.m.Y H:i') : '—';
    $filtered = $filters->toQuery() !== [];
    $tones = ['reading' => 'off', 'waiting' => 'off', 'done' => 'ok', 'error' => 'warn', 'stale' => 'warn'];
    $dots = ['reading' => 'bg-brand-500', 'waiting' => 'bg-gray-400', 'done' => 'bg-success-500', 'error' => 'bg-warning-500', 'stale' => 'bg-warning-500'];
    $status = $reader['status'];
    $crmTones = ['done' => 'ok', 'sending' => 'run', 'error' => 'warn', 'stale' => 'warn'];
    $crmDots = ['done' => 'bg-success-500', 'sending' => 'bg-brand-500', 'error' => 'bg-warning-500', 'stale' => 'bg-warning-500'];
    $crmTags = ['sent' => 'ok', 'waiting' => 'run', 'not_found' => 'warn', 'invalid' => 'bad', 'no_inn' => 'warn', 'no_decision' => 'warn'];
@endphp

@if (($status === 'reading' || $crm['status'] === 'sending') && ! $filtered && $contracts->currentPage() === 1)
    <div x-data x-init="setTimeout(() => window.location.reload(), 15000)"></div>
@endif

<x-driver-check.shell>

    <x-driver-check.page-header :title="__($t . 'title')" :description="__($t . 'description')">
        <x-slot:actions>
            <x-driver-check.button icon="refresh" :href="request()->fullUrl()">{{ __('telegram.ui.refresh') }}</x-driver-check.button>
            <x-driver-check.button variant="primary" icon="download" :href="route('driver-check.contracts.export', $filters->toQuery())">
                {{ __($t . ($filtered ? 'export_filtered' : 'export')) }}
            </x-driver-check.button>
        </x-slot:actions>
    </x-driver-check.page-header>

    {{-- How far the reading is --}}
    <div class="dc-state" data-tone="{{ $tones[$status] }}">
        <div class="dc-state__text w-full">
            <p class="dc-state__title flex items-center gap-2">
                <span class="dc-dot shrink-0 {{ $dots[$status] }}"></span>
                <span>{{ __($t . 'reader.' . $status, ['percent' => $reader['percent']]) }}</span>
            </p>
            <p class="dc-state__line">
                {{ __($t . 'reader.account', ['name' => $owner]) }}
                @if ($reader['checked_at'])
                    · {{ __($t . 'reader.checked', ['time' => $date($reader['checked_at'])]) }}
                @endif
            </p>
            @if ($reader['error'])
                <p class="dc-state__line dc-break">{{ $reader['error'] }}</p>
            @endif
            @if ($status === 'reading')
                <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $reader['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full rounded-full bg-brand-500" style="width: {{ $reader['percent'] }}%"></div>
                </div>
            @endif
        </div>
    </div>

    {{-- The terms in the CRM: a number is a filter of the list below --}}
    <div class="dc-state" data-tone="{{ $crmTones[$crm['status']] ?? 'off' }}">
        <div class="dc-state__text w-full">
            <p class="dc-state__title flex items-center gap-2">
                <span class="dc-dot shrink-0 {{ $crmDots[$crm['status']] ?? 'bg-gray-400' }}"></span>
                <span>{{ __($t . 'crm_state.' . $crm['status'], ['count' => $number($crm['counts']['waiting'])]) }}</span>
            </p>
            @if ($crm['sent_at'])
                <p class="dc-state__line">{{ __($t . 'crm_state.last', ['time' => $date($crm['sent_at'])]) }}</p>
            @endif
            @if ($crm['error'])
                <p class="dc-state__line dc-break">{{ $crm['error'] }}</p>
            @endif
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach (array_filter($crm['counts']) as $place => $count)
                    <a class="dc-tag" data-tone="{{ $crmTags[$place] ?? '' }}" href="{{ route('driver-check.contracts', ['crm' => $place]) }}">{{ __($t . 'crm.' . $place) }}: {{ $number($count) }}</a>
                @endforeach
            </div>
        </div>
    </div>

    <div class="dc-stats">
        @foreach (['total', 'clients', 'answered', 'none', 'review'] as $stat)
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __($t . 'stats.' . $stat) }}</p>
                <p class="dc-stat__value">{{ $number($stats[$stat]) }}</p>
            </div>
        @endforeach
    </div>

    <form method="GET" action="{{ route('driver-check.contracts') }}" class="dc-toolbar">
        <div class="dc-toolbar__grow">
            <x-driver-check.input type="search" name="q" value="{{ $filters->search }}" autocomplete="off" placeholder="{{ __($t . 'search') }}" aria-label="{{ __($t . 'search') }}" />
        </div>

        <x-driver-check.select name="answer" class="w-full sm:w-48" onchange="this.form.submit()" aria-label="{{ __($t . 'columns.answer_text') }}">
            <option value="">{{ __($t . 'answers.all') }}</option>
            @foreach (\App\Application\Telegram\Contracts\ContractFilters::ANSWERS as $answer)
                <option value="{{ $answer }}" @selected($filters->answer === $answer)>{{ __($t . 'answers.' . $answer) }}</option>
            @endforeach
        </x-driver-check.select>

        <x-driver-check.select name="crm" class="w-full sm:w-48" onchange="this.form.submit()" aria-label="{{ __($t . 'columns.crm_status') }}">
            <option value="">{{ __($t . 'crm.all') }}</option>
            @foreach (\App\Application\Telegram\Contracts\ContractCrm::STATUSES as $place)
                <option value="{{ $place }}" @selected($filters->crm === $place)>{{ __($t . 'crm.' . $place) }}</option>
            @endforeach
        </x-driver-check.select>

        <x-driver-check.select name="party" class="w-full sm:w-40" onchange="this.form.submit()" aria-label="{{ __($t . 'columns.party') }}">
            <option value="">{{ __($t . 'all_parties') }}</option>
            @foreach ($parties as $party)
                <option value="{{ $party }}" @selected($filters->party === $party)>{{ $party }}</option>
            @endforeach
        </x-driver-check.select>

        <x-driver-check.select name="company" class="w-full sm:w-40" onchange="this.form.submit()" aria-label="{{ __($t . 'columns.company') }}">
            <option value="">{{ __($t . 'all_companies') }}</option>
            @foreach ($companies as $company)
                <option value="{{ $company }}" @selected($filters->company === $company)>{{ $company }}</option>
            @endforeach
        </x-driver-check.select>

        <div class="w-full sm:w-40"><x-driver-check.input type="date" name="from" value="{{ $filters->from?->format('Y-m-d') }}" title="{{ __($t . 'from') }}" aria-label="{{ __($t . 'from') }}" /></div>
        <div class="w-full sm:w-40"><x-driver-check.input type="date" name="to" value="{{ $filters->to?->format('Y-m-d') }}" title="{{ __($t . 'to') }}" aria-label="{{ __($t . 'to') }}" /></div>

        <x-driver-check.button type="submit" icon="search">{{ __($t . 'find') }}</x-driver-check.button>

        @if ($filtered)
            <x-driver-check.button variant="ghost" icon="close" :href="route('driver-check.contracts')">{{ __($t . 'reset') }}</x-driver-check.button>
        @endif
    </form>

    <x-driver-check.block :title="__($t . 'list')">
        <x-slot:actions>
            <span class="dc-count">{{ $number($contracts->total()) }}</span>
        </x-slot:actions>

        @if ($contracts->isEmpty())
            <p class="dc-none">{{ __($t . ($filtered ? 'nothing' : 'empty')) }}</p>
        @else
            <x-driver-check.table min="1240px">
                <thead>
                    <tr>
                        <th>{{ __($t . 'columns.posted_at') }}</th>
                        <th>{{ __($t . 'columns.contract_number') }}</th>
                        <th>{{ __($t . 'columns.counterparty') }}</th>
                        <th>{{ __($t . 'columns.manager') }}</th>
                        <th>{{ __($t . 'columns.decision') }}</th>
                        <th class="dc-num">{{ __($t . 'columns.prepayment_percent') }}</th>
                        <th>{{ __($t . 'rest') }}</th>
                        <th>{{ __($t . 'columns.answer_text') }}</th>
                        <th>{{ __($t . 'columns.crm_status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($contracts as $contract)
                        <tr>
                            <td class="whitespace-nowrap tabular-nums">{{ $date($contract->posted_at) }}</td>
                            <td>
                                <span class="dc-main dc-break">{{ $contract->contract_number ?? '—' }}</span>
                                <span class="dc-sub2">{{ implode(' · ', array_filter([$contract->company, $contract->party, $contract->currency])) }}</span>
                            </td>
                            <td>
                                <span class="dc-main block max-w-[260px]">{{ $contract->counterparty ?? '—' }}</span>
                                <span class="dc-sub2 tabular-nums">{{ implode(' · ', array_filter([$contract->inn, $contract->country])) }}</span>
                                <details class="mt-1 text-[12px] text-gray-500">
                                    <summary class="cursor-pointer text-brand-600 dark:text-brand-400">{{ __($t . 'card') }}</summary>
                                    <p class="dc-break mt-1 max-w-[320px] whitespace-pre-line">{{ $contract->raw_text }}</p>
                                </details>
                            </td>
                            <td class="max-w-[200px] text-[12.5px]">{{ $contract->manager ?? '—' }}</td>
                            <td>
                                @if ($contract->decision)
                                    <span class="dc-tag" data-tone="{{ ['work' => 'ok', 'approval' => 'run', 'refuse' => 'warn'][$contract->decision] ?? '' }}">{{ __($t . 'decision.' . $contract->decision) }}</span>
                                @elseif ($contract->answered_at === null)
                                    <span class="text-gray-400">{{ $contract->party === \App\Models\Telegram\TelegramContract::PARTY_CLIENT ? __($t . 'no_answer') : '—' }}</span>
                                @endif
                                @if ($contract->needs_review)
                                    <span class="dc-tag" data-tone="warn">{{ __($t . 'review') }}</span>
                                @endif
                                @if ($contract->under_control)
                                    <span class="dc-sub2">{{ __($t . 'columns.under_control') }}</span>
                                @endif
                            </td>
                            <td class="dc-num whitespace-nowrap">
                                @if ($contract->prepayment_percent !== null)
                                    <span class="font-semibold">{{ $contract->prepayment_minimum ? __($t . 'at_least') . ' ' : '' }}{{ $contract->prepayment_percent }}%</span>
                                    @if ($contract->vehicle_after_payment)
                                        <span class="dc-sub2">{{ __($t . 'vehicle_after') }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="whitespace-nowrap">
                                @if ($contract->rest_percent !== null)
                                    <span class="font-semibold">{{ $contract->rest_percent }}%</span>
                                    @if ($contract->rest_due)
                                        <span class="dc-sub2">{{ $contract->rest_days ? __($t . 'within', ['days' => $contract->rest_days]) : __($t . 'rest_due.' . $contract->rest_due) }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="max-w-[320px] text-[12.5px] text-gray-600 dark:text-gray-300">
                                @if ($contract->answer_text)
                                    <span class="whitespace-pre-line">{{ $contract->answer_text }}</span>
                                    <span class="dc-sub2 tabular-nums">{{ $date($contract->answered_at) }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="max-w-[200px]">
                                @if ($contract->answered_at)
                                    @php($place = $contract->crm_status ?? 'waiting')
                                    <span class="dc-tag" data-tone="{{ $crmTags[$place] ?? '' }}">{{ __($t . 'crm.' . $place) }}</span>
                                    @if ($contract->crm_id)
                                        <span class="dc-sub2 tabular-nums">ID {{ $contract->crm_id }}</span>
                                    @endif
                                    @if ($contract->crm_error)
                                        <p class="dc-break mt-1 text-[12px] text-gray-500">{{ $contract->crm_error }}</p>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-driver-check.table>
        @endif

        @if ($contracts->lastPage() > 1)
            <x-slot:foot>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-gray-500">{{ __($t . 'page', ['page' => $contracts->currentPage(), 'last' => $contracts->lastPage()]) }}</span>
                    <div class="flex gap-2">
                        @if ($contracts->previousPageUrl())
                            <x-driver-check.button size="sm" icon="chevron-left" :href="$contracts->previousPageUrl()">{{ __($t . 'prev') }}</x-driver-check.button>
                        @endif
                        @if ($contracts->nextPageUrl())
                            <x-driver-check.button size="sm" icon-right="chevron-right" :href="$contracts->nextPageUrl()">{{ __($t . 'next') }}</x-driver-check.button>
                        @endif
                    </div>
                </div>
            </x-slot:foot>
        @endif
    </x-driver-check.block>

</x-driver-check.shell>

@endsection
