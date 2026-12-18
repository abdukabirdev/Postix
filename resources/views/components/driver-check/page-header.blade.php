@props([
    'icon' => null,
    'title',
    'description' => null,
    'eyebrow' => null,
    'tone' => null,
    'fold' => false,
])

{{--
    The title bar of a page: the name, one quiet line under it, the actions
    on the right. The section the page belongs to is already in the top bar,
    so there is no eyebrow and no icon tile here (`icon`, `eyebrow` and `tone`
    are accepted for the pages that still pass them and ignored).

    Actions keep one order everywhere: the secondary ones first, the primary
    one last, at the right edge.

    Above the title, the trail: the section and the subsection the page sits
    in (DriverCheckNav), the section leading to its place on the home map.
--}}

@php
    $dcTrail = \App\Helpers\DriverCheckNav::locate();
@endphp

<header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
    <div class="min-w-0">
        @if ($dcTrail)
            <nav class="dc-trail" aria-label="{{ __('driver_check.nav.where') }}">
                <a href="{{ url(\App\Helpers\DriverCheckNav::HOME) }}#{{ $dcTrail['section']['key'] }}">{{ $dcTrail['section']['title'] }}</a>
                <span class="dc-trail__sep">/</span>
                <span>{{ $dcTrail['group']['title'] }}</span>
            </nav>
        @endif

        <h1 class="truncate text-[22px] font-semibold leading-7 tracking-[-0.015em] text-gray-950 sm:text-2xl sm:leading-8 dark:text-white">
            {{ $title }}
        </h1>

        @if ($description && $fold)
            {{-- Folded: the page explains itself only when asked (the bots, 12-18: "too much text") --}}
            <div x-data="{ about: false }" class="mt-1">
                <button type="button" class="inline-flex items-center gap-1 text-[12.5px] font-medium text-gray-400 transition hover:text-gray-700 dark:hover:text-gray-200" x-on:click="about = !about" :aria-expanded="about">
                    <x-driver-check.icon name="book" class="h-3.5 w-3.5" />
                    {{ __('driver_check.nav.about_page') }}
                </button>
                <p x-show="about" x-cloak x-transition.opacity class="mt-1 max-w-3xl text-[13px] leading-relaxed text-gray-500 dark:text-gray-400">
                    {{ $description }}
                </p>
            </div>
        @elseif ($description)
            <p class="mt-1 max-w-3xl text-[13px] leading-relaxed text-gray-500 dark:text-gray-400">
                {{ $description }}
            </p>
        @endif
    </div>

    @isset($actions)
        <div class="flex flex-wrap items-center gap-2 sm:shrink-0 sm:justify-end">
            {{ $actions }}
        </div>
    @endisset
</header>
