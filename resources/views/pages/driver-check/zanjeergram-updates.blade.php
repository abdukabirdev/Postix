@extends('layouts.driver-check')

@section('title', __('driver_check.zanjeergram.updates.title'))

{{--
    Driver Check > ZanjeerGram > Updates (the owner, 12-22: "давай
    попробуем сделать обновления оттуда"): what the clients get now, a new
    package, every uploaded package. The packages and the feed live in
    config('zanjeergram.updates_path'); the client reads them from
    /zanjeergram/updates/v2/... (ZanjeergramFeedController). See
    App\Application\Zanjeergram\ZanjeergramUpdates.
--}}

@section('content')

@php
    $t = 'driver_check.zanjeergram.updates.';
    $name = fn (int $version) => \App\Application\Zanjeergram\ZanjeergramUpdates::versionName($version);
    $badge = 'inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[11px] font-semibold leading-5';
    $label = 'text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-500';
    $released = $current['released'] ?? null;
    $mb = fn (int $bytes) => __($t . 'mb', ['size' => number_format($bytes / 1048576, 1, ',', ' ')]);
@endphp

<x-driver-check.shell>

    <x-driver-check.page-header
        :title="__($t . 'title')"
        :description="__($t . 'description')"
    />

    <div class="grid items-start gap-5 lg:grid-cols-2">

        {{-- What the clients get now --}}
        <x-driver-check.surface class="p-5">
            <p class="{{ $label }}">{{ __($t . 'current') }}</p>

            @if ($current)
                <p class="mt-2 text-[28px] font-semibold leading-none tracking-[-0.02em] tabular-nums text-gray-950 dark:text-white">{{ $name($current['released']) }}</p>

                <p class="mt-3 text-[13px] text-gray-600 dark:text-gray-300">
                    @if ($current['required'] > 0)
                        <span class="{{ $badge }} bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">{{ __($t . 'required_on', ['version' => $name($current['required'])]) }}</span>
                    @else
                        {{ __($t . 'required_off') }}
                    @endif
                </p>

                <p class="mt-2 text-[12.5px] text-gray-500">
                    @if ($current['published_at'])
                        {{ __($t . 'published', ['date' => \Illuminate\Support\Carbon::parse($current['published_at'])->timezone(config('app.timezone'))->format('d.m.Y H:i')]) }}
                    @endif
                    @if ($current['published_by'])
                        · {{ __($t . 'published_by', ['name' => $current['published_by']]) }}
                    @endif
                </p>

                <form method="POST" action="{{ route('driver-check.zanjeergram.updates.required') }}" class="mt-4">
                    @csrf
                    @if ($current['required'] > 0)
                        <input type="hidden" name="required" value="0">
                        <x-driver-check.button type="submit" icon="x-circle">{{ __($t . 'make_optional') }}</x-driver-check.button>
                    @else
                        <input type="hidden" name="required" value="1">
                        <x-driver-check.button type="submit" icon="alert">{{ __($t . 'make_required') }}</x-driver-check.button>
                    @endif
                </form>
            @else
                <p class="mt-2 text-[13px] text-gray-500">{{ __($t . 'none') }}</p>
            @endif

            <div class="mt-5 border-t border-gray-100 pt-3 dark:border-gray-800">
                <p class="{{ $label }}">{{ __($t . 'feed') }}</p>
                <a href="{{ $feedUrl }}" target="_blank" rel="noopener" class="dc-break mt-1 inline-block text-[12.5px] text-brand-600 hover:underline dark:text-brand-400">{{ $feedUrl }}</a>
            </div>
        </x-driver-check.surface>

        {{-- A new package --}}
        <form
            method="POST"
            action="{{ route('driver-check.zanjeergram.updates.upload') }}"
            enctype="multipart/form-data"
            x-data="{ file: '', busy: false }"
            x-on:submit="busy = true"
        >
            @csrf

            <x-driver-check.surface class="p-5">
                <p class="{{ $label }}">{{ __($t . 'upload_title') }}</p>
                <p class="mt-2 text-[12.5px] leading-relaxed text-gray-500">{{ __($t . 'upload_hint', ['mb' => $maxMb]) }}</p>

                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <input type="file" name="package" id="zg-package" class="sr-only" required x-on:change="file = $event.target.files[0]?.name ?? ''">
                    <label for="zg-package" class="dc-tap inline-flex h-10 cursor-pointer items-center gap-2 rounded-lg border border-gray-300 bg-white px-3.5 text-[13px] font-medium text-gray-800 transition hover:border-gray-400 hover:bg-gray-50 sm:h-9 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-100">
                        <x-driver-check.icon name="upload" class="h-4 w-4" />
                        {{ __($t . 'choose') }}
                    </label>
                    <span class="dc-break min-w-0 text-[12.5px] text-gray-500" x-text="file || @js(__($t . 'chosen'))">{{ __($t . 'chosen') }}</span>
                </div>

                <div class="mt-4 flex flex-col gap-2.5">
                    <label class="flex items-center gap-2 text-[13px] text-gray-700 dark:text-gray-200">
                        <input type="hidden" name="publish" value="0">
                        <input type="checkbox" name="publish" value="1" checked class="h-4 w-4 rounded border-gray-300">
                        {{ __($t . 'publish_now') }}
                    </label>
                    <label class="flex items-start gap-2 text-[13px] text-gray-700 dark:text-gray-200">
                        <input type="hidden" name="required" value="0">
                        <input type="checkbox" name="required" value="1" class="mt-0.5 h-4 w-4 rounded border-gray-300">
                        <span>
                            {{ __($t . 'required_now') }}
                            <span class="block text-[12px] text-gray-400">{{ __($t . 'required_hint') }}</span>
                        </span>
                    </label>
                </div>

                <div class="mt-5">
                    <x-driver-check.button type="submit" variant="primary" icon="upload" ::disabled="busy || !file">
                        <span x-text="busy ? @js(__($t . 'uploading')) : @js(__($t . 'upload'))">{{ __($t . 'upload') }}</span>
                    </x-driver-check.button>
                </div>
            </x-driver-check.surface>
        </form>
    </div>

    {{-- Every uploaded package --}}
    <x-driver-check.block :title="__($t . 'packages')">
        <x-slot:actions>
            <span class="dc-count">{{ count($packages) }}</span>
        </x-slot:actions>

        @if ($packages === [])
            <p class="dc-none">{{ __($t . 'empty') }}</p>
        @else
            <x-driver-check.table min="720px">
                <thead>
                    <tr>
                        <th>{{ __($t . 'cols.version') }}</th>
                        <th>{{ __($t . 'cols.file') }}</th>
                        <th class="dc-num">{{ __($t . 'cols.size') }}</th>
                        <th>{{ __($t . 'cols.uploaded') }}</th>
                        <th class="dc-acts"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($packages as $package)
                        @php
                            $live = $package['version'] === $released;
                            $older = $released !== null && $package['version'] < $released;
                        @endphp
                        <tr>
                            <td class="whitespace-nowrap">
                                <span class="font-semibold tabular-nums text-gray-900 dark:text-white">{{ $name($package['version']) }}</span>
                                @if ($live)
                                    <span class="{{ $badge }} ml-1.5 bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400">{{ __($t . 'live') }}</span>
                                @endif
                            </td>
                            <td class="dc-break text-[12.5px] text-gray-500">{{ $package['name'] }}</td>
                            <td class="dc-num whitespace-nowrap">{{ $mb($package['size']) }}</td>
                            <td class="whitespace-nowrap tabular-nums text-gray-500">{{ $package['uploaded_at']->format('d.m.Y H:i') }}</td>
                            <td class="dc-acts">
                                @unless ($live)
                                    <div class="flex justify-end gap-1.5">
                                        <form
                                            method="POST"
                                            action="{{ route('driver-check.zanjeergram.updates.publish', $package['version']) }}"
                                            onsubmit="return confirm(@js(__($t . ($older ? 'rollback_confirm' : 'publish_confirm'), ['version' => $name($package['version'])])))"
                                        >
                                            @csrf
                                            <x-driver-check.button type="submit" size="sm" :icon="$older ? 'arrow-left' : 'send'">{{ __($t . ($older ? 'rollback' : 'publish')) }}</x-driver-check.button>
                                        </form>
                                        <form
                                            method="POST"
                                            action="{{ route('driver-check.zanjeergram.updates.destroy', $package['version']) }}"
                                            onsubmit="return confirm(@js(__($t . 'delete_confirm', ['version' => $name($package['version'])])))"
                                        >
                                            @csrf
                                            @method('DELETE')
                                            <x-driver-check.button type="submit" size="sm" variant="ghost" icon="trash" :title="__($t . 'delete')" :aria-label="__($t . 'delete')" />
                                        </form>
                                    </div>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-driver-check.table>
        @endif
    </x-driver-check.block>

</x-driver-check.shell>

@endsection
