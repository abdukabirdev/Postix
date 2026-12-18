@props(['label' => null, 'hint' => null, 'for' => null])

{{--
    A form field: its name, the input, a line of help under it.

    On a calm page (.dc-calm, the two bots, 12-18) the help line folds away
    behind a "?" next to the name and opens on a press - the page reads as
    names and inputs only. Elsewhere it stays as it was, always shown.
--}}

<div {{ $attributes->merge(['class' => 'min-w-0']) }} @if ($hint && $label) x-data="{ tip: false }" @endif>
    @if ($label)
        <div class="mb-1.5 flex items-center gap-1.5">
            <label
                @if ($for) for="{{ $for }}" @endif
                class="block text-[12px] font-semibold text-gray-600 dark:text-gray-400"
            >
                {{ $label }}
            </label>

            @if ($hint)
                <button type="button" class="dc-tip-btn" x-on:click="tip = !tip" :aria-expanded="tip" aria-label="{{ __('driver_check.nav.hint') }}">?</button>
            @endif
        </div>
    @endif

    {{ $slot }}

    @if ($hint)
        <p @class(['mt-1.5 text-[11.5px] leading-snug text-gray-400 dark:text-gray-500', 'dc-field__hint' => (bool) $label]) @if ($label) :data-open="tip" @endif>
            {{ $hint }}
        </p>
    @endif

    @isset($error)
        {{ $error }}
    @endisset
</div>
