@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_coupons'))

{{--
    The bots' coupons (the owner, 12-21: "предоставить доступ без своего
    участия - купоны: сколько действует и на сколько человек"). One view in
    each bot's section ($bot: sender / security). The data comes from
    /api/telegram/bot-coupons (BotCouponController).

    12-21 later ("сломанная, сделай красивее"): the form with quick picks on
    the left and the coupon as a ticket on the right, live; the coupons as
    tickets too - how many took it, till when, the link, an oval switch.
--}}

@section('content')

@php
    $toggleTrack = 'absolute inset-0 rounded-full bg-gray-300 shadow-inner transition-colors duration-200 peer-checked:bg-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/50 dark:bg-gray-700';
    $toggleKnob = 'absolute left-1 h-4 w-4 rounded-full bg-white shadow-md transition-transform duration-200 peer-checked:translate-x-4';
    $chip = 'rounded-full border px-2.5 py-0.5 text-[12px] font-medium transition';
    $chipOn = "'border-brand-500 bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300'";
    $chipOff = "'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'";
@endphp

<div
    x-data="dcBotCoupons({
        bot: @js($bot),
        endpoints: {
            index: @js(route('api.telegram.bot-coupons')),
            store: @js(route('api.telegram.bot-coupons.store')),
            show: @js(route('api.telegram.bot-coupons.show', ['coupon' => '__ID__'])),
            update: @js(route('api.telegram.bot-coupons.update', ['coupon' => '__ID__'])),
        },
        translations: @js(__('driver_check.bot_coupons')),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.' . $bot . '_coupons')"
            :description="__('driver_check.bot_coupons.description.' . $bot)"
            fold
        />

        {{-- A new coupon: the form, and the ticket as it will be --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300"><x-driver-check.icon name="key" class="h-[18px] w-[18px]" /></span>
                <div>
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_coupons.new') }}</h2>
                    <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.bot_coupons.new_hint') }}</p>
                </div>
            </div>

            <div class="grid gap-6 p-5 lg:grid-cols-[minmax(0,1fr)_340px]">
                <form class="flex flex-col gap-4" x-on:submit.prevent="create()" autocomplete="off">
                    {{-- The code --}}
                    <x-driver-check.field :label="__('driver_check.bot_coupons.code')" :hint="__('driver_check.bot_coupons.code_hint')">
                        <div class="flex gap-2">
                            <div class="min-w-0 flex-1">
                                <x-driver-check.input x-model="form.code" maxlength="32" placeholder="AUTO" class="font-mono uppercase tracking-wider" />
                            </div>
                            <x-driver-check.button x-on:click="generate()">🎲 {{ __('driver_check.bot_coupons.generate') }}</x-driver-check.button>
                        </div>
                    </x-driver-check.field>

                    {{-- What it gives --}}
                    <x-driver-check.field :label="__('driver_check.bot_coupons.gives')">
                        <div class="flex flex-wrap items-center gap-2">
                            {{-- The input is w-full by itself: its width comes from the box around it --}}
                            <div class="w-24 shrink-0">
                                <x-driver-check.input type="number" min="1" step="1" x-model.number="form.amount" />
                            </div>
                            <x-driver-check.select class="w-32 shrink-0" x-model="form.unit">
                                @foreach (__('driver_check.bot_coupons.units') as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-driver-check.select>
                            <div class="flex flex-wrap gap-1.5">
                                <template x-for="pick in quickGives" :key="pick.label">
                                    <button type="button" class="{{ $chip }}" :class="givesIs(pick) ? {!! $chipOn !!} : {!! $chipOff !!}" x-on:click="form.amount = pick.amount; form.unit = pick.unit" x-text="pick.label"></button>
                                </template>
                            </div>
                        </div>
                    </x-driver-check.field>

                    <div class="grid gap-4 sm:grid-cols-2">
                        {{-- How many people --}}
                        <x-driver-check.field :label="__('driver_check.bot_coupons.max_uses')" :hint="__('driver_check.bot_coupons.max_uses_hint')">
                            <div class="flex flex-col gap-1.5">
                                <x-driver-check.input type="number" min="1" step="1" x-model="form.max_uses" :placeholder="__('driver_check.bot_coupons.unlimited')" />
                                <div class="flex flex-wrap gap-1.5">
                                    <template x-for="pick in ['1', '10', '50', '100', '']" :key="pick">
                                        <button type="button" class="{{ $chip }}" :class="String(form.max_uses) === pick ? {!! $chipOn !!} : {!! $chipOff !!}" x-on:click="form.max_uses = pick" x-text="pick === '' ? '∞' : pick"></button>
                                    </template>
                                </div>
                            </div>
                        </x-driver-check.field>

                        {{-- Till when it may be typed --}}
                        <x-driver-check.field :label="__('driver_check.bot_coupons.valid_until')" :hint="__('driver_check.bot_coupons.valid_until_hint')">
                            <div class="flex flex-col gap-1.5">
                                <x-driver-check.input type="datetime-local" x-model="form.valid_until" />
                                <div class="flex flex-wrap gap-1.5">
                                    <template x-for="pick in quickUntil" :key="pick.days">
                                        <button type="button" class="{{ $chip }}" :class="untilIs(pick.days) ? {!! $chipOn !!} : {!! $chipOff !!}" x-on:click="setUntil(pick.days)" x-text="pick.label"></button>
                                    </template>
                                </div>
                            </div>
                        </x-driver-check.field>
                    </div>

                    <x-driver-check.field :label="__('driver_check.bot_coupons.note')" :hint="__('driver_check.bot_coupons.note_hint')">
                        <x-driver-check.input x-model="form.note" maxlength="255" />
                    </x-driver-check.field>

                    <div>
                        <x-driver-check.button type="submit" variant="primary" icon="plus" ::disabled="busy || minutes() < 1">{{ __('driver_check.bot_coupons.create') }}</x-driver-check.button>
                    </div>
                </form>

                {{-- The ticket, live --}}
                <div class="flex flex-col gap-2">
                    <p class="text-[12px] font-semibold text-gray-500">{{ __('driver_check.bot_coupons.preview') }}</p>
                    <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-brand-500 via-brand-600 to-brand-800 p-5 text-white shadow-lg shadow-brand-900/10">
                        <div class="pointer-events-none absolute -right-10 -top-10 h-36 w-36 rounded-full bg-white/10"></div>
                        <div class="pointer-events-none absolute -bottom-12 -left-8 h-32 w-32 rounded-full bg-white/5"></div>

                        <div class="relative flex items-center justify-between text-[11px] font-semibold uppercase tracking-[0.14em] text-white/70">
                            <span>🎟 {{ __('driver_check.bot_coupons.ticket') }}</span>
                            <span x-show="username" x-cloak class="normal-case tracking-normal" x-text="'@' + username"></span>
                        </div>
                        <p class="relative mt-3 break-all font-mono text-[26px] font-bold leading-none tracking-[0.12em]" x-text="(form.code.trim() || 'AUTO').toUpperCase()"></p>

                        <div class="relative my-4 border-t-2 border-dashed border-white/25"></div>

                        <div class="relative grid grid-cols-3 gap-3 text-[11px] text-white/70">
                            <div>
                                <p>{{ __('driver_check.bot_coupons.cols.gives') }}</p>
                                <p class="mt-0.5 text-[14px] font-semibold text-white" x-text="'+' + duration(minutes())"></p>
                            </div>
                            <div>
                                <p>{{ __('driver_check.bot_coupons.people') }}</p>
                                <p class="mt-0.5 text-[14px] font-semibold text-white" x-text="form.max_uses === '' || form.max_uses === null ? '∞' : form.max_uses"></p>
                            </div>
                            <div>
                                <p>{{ __('driver_check.bot_coupons.cols.valid_until') }}</p>
                                <p class="mt-0.5 text-[14px] font-semibold text-white" x-text="form.valid_until ? day(form.valid_until) : t.forever"></p>
                            </div>
                        </div>

                        <p x-show="username" x-cloak class="relative mt-4 truncate rounded-lg bg-black/15 px-2.5 py-1.5 font-mono text-[11px] text-white/85" x-text="'t.me/' + username + '?start=cp_' + (form.code.trim() || 'CODE').toUpperCase()"></p>
                    </div>
                    <p class="text-[12px] leading-relaxed text-gray-500">{{ __('driver_check.bot_coupons.preview_hint') }}</p>
                </div>
            </div>
        </x-driver-check.surface>

        {{-- The coupons, as tickets --}}
        <x-driver-check.block :title="__('driver_check.tree.pages.' . $bot . '_coupons')" stage="main" count="coupons.length">
            <p x-show="stages.main.loaded && coupons.length === 0" x-cloak class="dc-none" x-text="t.empty"></p>

            <div x-show="coupons.length > 0" x-cloak class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3">
                <template x-for="coupon in coupons" :key="coupon.id">
                    <div class="flex flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white transition dark:border-gray-800 dark:bg-white/[0.02]" :class="state(coupon) !== 'ok' && 'opacity-70'">
                        <div class="flex items-start justify-between gap-3 border-b border-dashed border-gray-200 px-4 pb-3 pt-4 dark:border-gray-700">
                            <div class="min-w-0">
                                <button type="button" class="block max-w-full truncate font-mono text-[18px] font-bold tracking-[0.08em] text-gray-950 hover:text-brand-600 dark:text-white" x-on:click="copy(coupon.code)" :title="t.copy" x-text="coupon.code"></button>
                                <p class="mt-0.5 min-h-[18px] truncate text-[12px] text-gray-500" x-text="coupon.note || ''"></p>
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1.5">
                                <label class="relative inline-flex h-6 w-10 cursor-pointer items-center" :title="coupon.is_active ? t.turn_off : t.turn_on">
                                    <input type="checkbox" class="peer sr-only" :checked="coupon.is_active" :disabled="busy" x-on:change="toggle(coupon, $event)">
                                    <span class="{{ $toggleTrack }}"></span>
                                    <span class="{{ $toggleKnob }}"></span>
                                </label>
                                <span class="dc-tag" :data-tone="stateTone(coupon)" x-text="t.states[state(coupon)]"></span>
                            </div>
                        </div>

                        <div class="flex flex-1 flex-col gap-3 px-4 py-3">
                            <div class="grid grid-cols-2 gap-3 text-[12px] text-gray-500">
                                <div>
                                    <p>{{ __('driver_check.bot_coupons.cols.gives') }}</p>
                                    <p class="mt-0.5 text-[15px] font-semibold text-gray-950 dark:text-white" x-text="'+' + duration(coupon.minutes)"></p>
                                </div>
                                <div>
                                    <p>{{ __('driver_check.bot_coupons.cols.valid_until') }}</p>
                                    <p class="mt-0.5 text-[13px] font-medium tabular-nums text-gray-800 dark:text-gray-200" x-text="coupon.valid_until ? time(coupon.valid_until) : t.forever"></p>
                                </div>
                            </div>

                            {{-- How many took it --}}
                            <div>
                                <div class="flex items-center justify-between text-[12px]">
                                    <button type="button" class="font-medium text-gray-600 hover:text-brand-600 hover:underline dark:text-gray-300" x-on:click="openUses(coupon)" x-text="t.cols.used"></button>
                                    <span class="tabular-nums text-gray-700 dark:text-gray-200" x-text="usedLine(coupon)"></span>
                                </div>
                                <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.06]">
                                    <div class="h-full rounded-full transition-all" :class="state(coupon) === 'used_up' ? 'bg-warning-500' : 'bg-brand-500'" :style="`width: ${usedPercent(coupon)}%`"></div>
                                </div>
                            </div>

                            {{-- Who took it --}}
                            <div x-show="openId === coupon.id" x-cloak class="rounded-lg bg-gray-50 px-3 py-2 text-[12px] leading-relaxed text-gray-600 dark:bg-white/[0.04] dark:text-gray-300">
                                <template x-for="use in uses" :key="use.user_id">
                                    <p class="flex justify-between gap-2"><span class="truncate" x-text="person(use)"></span><span class="shrink-0 tabular-nums text-gray-400" x-text="time(use.at)"></span></p>
                                </template>
                                <p x-show="uses.length === 0" x-text="t.uses_none"></p>
                            </div>

                            {{-- The link --}}
                            <div class="mt-auto">
                                <template x-if="coupon.link">
                                    <button type="button" class="flex w-full items-center gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 text-left text-[11.5px] text-brand-700 transition hover:bg-brand-50 dark:bg-white/[0.04] dark:text-brand-300" x-on:click="copy(coupon.link)" :title="t.copy">
                                        <span class="min-w-0 flex-1 truncate font-mono" x-text="coupon.link.replace(/^https?:\/\//, '')"></span>
                                        <x-driver-check.icon name="copy" class="h-3.5 w-3.5 shrink-0" />
                                    </button>
                                </template>
                                <p x-show="!coupon.link" class="text-[12px] text-gray-400" x-text="t.no_link"></p>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </x-driver-check.block>

    </x-driver-check.shell>
</div>

@endsection
