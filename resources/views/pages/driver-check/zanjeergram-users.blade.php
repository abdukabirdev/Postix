@extends('layouts.driver-check')

@section('title', __('driver_check.zanjeergram.users.title'))

{{--
    Driver Check > ZanjeerGram > Users (the owner, 12-22: "где можно
    посмотреть логин пользователи"): every account logged in to the desktop
    client, as the client sent it on its last start (zanjeergram_users,
    POST /api/zanjeergram/users). Drawn on the server: a search, a version
    filter, 50 a page, the last started first.
--}}

@section('content')

@php
    $t = 'driver_check.zanjeergram.users.';
    $badge = 'inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[11px] font-semibold leading-5';
    $date = fn ($value) => $value ? $value->timezone(config('app.timezone'))->format('d.m.Y H:i') : '—';
@endphp

<x-driver-check.shell>

    <x-driver-check.page-header
        :title="__($t . 'title')"
        :description="__($t . 'description')"
    />

    {{-- The readings --}}
    <div class="dc-stats">
        <div class="dc-stat">
            <p class="dc-stat__label">{{ __($t . 'stats.total') }}</p>
            <p class="dc-stat__value">{{ number_format($stats['total'], 0, '.', ' ') }}</p>
        </div>
        <div class="dc-stat">
            <p class="dc-stat__label">{{ __($t . 'stats.day') }}</p>
            <p class="dc-stat__value">{{ number_format($stats['day'], 0, '.', ' ') }}</p>
        </div>
        <div class="dc-stat">
            <p class="dc-stat__label">{{ __($t . 'stats.week') }}</p>
            <p class="dc-stat__value">{{ number_format($stats['week'], 0, '.', ' ') }}</p>
        </div>
        <div class="dc-stat">
            <p class="dc-stat__label">{{ $latest ? __($t . 'stats.latest', ['version' => $latest]) : __($t . 'stats.latest_none') }}</p>
            <p class="dc-stat__value">{{ $stats['latest'] === null ? '—' : number_format($stats['latest'], 0, '.', ' ') }}</p>
        </div>
    </div>

    {{-- The search and the version --}}
    <form method="GET" action="{{ route('driver-check.zanjeergram.users') }}" class="dc-toolbar">
        <div class="dc-toolbar__grow relative">
            <x-driver-check.icon name="search" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
            <input
                type="search"
                name="q"
                value="{{ $search }}"
                autocomplete="off"
                placeholder="{{ __($t . 'search') }}"
                aria-label="{{ __($t . 'search') }}"
                class="dc-search h-10 w-full rounded-lg border border-gray-300 bg-white pl-9 pr-3 text-sm text-gray-900 outline-none transition placeholder:text-gray-400 hover:border-gray-400 focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 sm:h-9 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500 dark:hover:border-gray-600"
            >
        </div>

        <x-driver-check.select name="version" class="w-full sm:w-48" onchange="this.form.submit()">
            <option value="">{{ __($t . 'all_versions') }}</option>
            @foreach ($versions as $name => $total)
                <option value="{{ $name }}" @selected($version === (string) $name)>{{ $name }} · {{ $total }}</option>
            @endforeach
        </x-driver-check.select>

        <x-driver-check.button type="submit" icon="search">{{ __($t . 'find') }}</x-driver-check.button>

        @if ($search !== '' || $version !== '')
            <x-driver-check.button variant="ghost" icon="close" :href="route('driver-check.zanjeergram.users')">{{ __($t . 'reset') }}</x-driver-check.button>
        @endif
    </form>

    <x-driver-check.block :title="__('driver_check.tree.pages.zanjeergram_users')">
        <x-slot:actions>
            <span class="dc-count">{{ number_format($users->total(), 0, '.', ' ') }}</span>
        </x-slot:actions>

        @if ($users->isEmpty())
            <p class="dc-none">{{ ($search !== '' || $version !== '') ? __($t . 'nothing') : __($t . 'empty') }}</p>
        @else
            <x-driver-check.table min="960px">
                <thead>
                    <tr>
                        <th>{{ __($t . 'cols.account') }}</th>
                        <th>{{ __($t . 'cols.phone') }}</th>
                        <th>{{ __($t . 'cols.id') }}</th>
                        <th>{{ __($t . 'cols.version') }}</th>
                        <th>{{ __($t . 'cols.os') }}</th>
                        <th>{{ __($t . 'cols.first') }}</th>
                        <th>{{ __($t . 'cols.last') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($users as $user)
                        @php
                            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
                            $initials = mb_strtoupper(mb_substr($user->first_name ?: ($user->username ?: '?'), 0, 1) . mb_substr($user->last_name ?? '', 0, 1));
                        @endphp
                        <tr>
                            <td>
                                <div class="flex min-w-0 items-center gap-2.5">
                                    <x-driver-check.avatar size="sm">{{ $initials }}</x-driver-check.avatar>
                                    <div class="min-w-0">
                                        <p class="truncate font-medium text-gray-900 dark:text-white">{{ $name !== '' ? $name : '—' }}</p>
                                        @if ($user->username)
                                            <a href="https://t.me/{{ $user->username }}" target="_blank" rel="noopener" class="text-[12.5px] text-brand-600 hover:underline dark:text-brand-400">{{ '@' . $user->username }}</a>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap tabular-nums">{{ $user->phone ?: '—' }}</td>
                            <td class="whitespace-nowrap tabular-nums text-gray-500">{{ $user->user_id }}</td>
                            <td class="whitespace-nowrap">
                                @if ($user->app_version)
                                    @if ($latest !== null && $user->app_version === $latest)
                                        <span class="{{ $badge }} bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400">{{ $user->app_version }} · {{ __($t . 'latest_badge') }}</span>
                                    @else
                                        <span class="{{ $badge }} bg-gray-100 text-gray-600 dark:bg-white/[0.07] dark:text-gray-300">{{ $user->app_version }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="dc-break text-[12.5px] text-gray-500">{{ $user->os ?: '—' }}</td>
                            <td class="whitespace-nowrap tabular-nums text-gray-500">{{ $date($user->first_seen_at) }}</td>
                            <td class="whitespace-nowrap tabular-nums">{{ $date($user->last_seen_at) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-driver-check.table>
        @endif

        @if ($users->lastPage() > 1)
            <x-slot:foot>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-gray-500">{{ __($t . 'page', ['page' => $users->currentPage(), 'last' => $users->lastPage()]) }}</span>
                    <div class="flex gap-2">
                        @if ($users->previousPageUrl())
                            <x-driver-check.button size="sm" icon="chevron-left" :href="$users->previousPageUrl()">{{ __($t . 'prev') }}</x-driver-check.button>
                        @endif
                        @if ($users->nextPageUrl())
                            <x-driver-check.button size="sm" icon-right="chevron-right" :href="$users->nextPageUrl()">{{ __($t . 'next') }}</x-driver-check.button>
                        @endif
                    </div>
                </div>
            </x-slot:foot>
        @endif
    </x-driver-check.block>

</x-driver-check.shell>

@endsection
