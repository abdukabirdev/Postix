@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_coupons'))

{{--
    The bots' coupons (the owner, 12-21: "предоставить доступ без своего
    участия - купоны: сколько действует и на сколько человек"). One view in
    each bot's section ($bot: sender / security). The data comes from
    /api/telegram/bot-coupons (BotCouponController).
--}}

@section('content')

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

        {{-- A new coupon --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300"><x-driver-check.icon name="key" class="h-[18px] w-[18px]" /></span>
                <div>
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_coupons.new') }}</h2>
                    <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.bot_coupons.new_hint') }}</p>
                </div>
            </div>

            <form class="flex flex-col gap-4 p-5" x-on:submit.prevent="create()" autocomplete="off">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <x-driver-check.field :label="__('driver_check.bot_coupons.code')" :hint="__('driver_check.bot_coupons.code_hint')">
                        <x-driver-check.input x-model="form.code" maxlength="32" placeholder="AUTO" class="font-mono uppercase" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_coupons.gives')">
                        <div class="flex gap-2">
                            <x-driver-check.input type="number" min="1" step="1" x-model.number="form.amount" class="w-24" />
                            <x-driver-check.select class="flex-1" x-model="form.unit">
                                @foreach (__('driver_check.bot_coupons.units') as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-driver-check.select>
                        </div>
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_coupons.max_uses')" :hint="__('driver_check.bot_coupons.max_uses_hint')">
                        <x-driver-check.input type="number" min="1" step="1" x-model="form.max_uses" :placeholder="__('driver_check.bot_coupons.unlimited')" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_coupons.valid_until')" :hint="__('driver_check.bot_coupons.valid_until_hint')">
                        <x-driver-check.input type="datetime-local" x-model="form.valid_until" />
                    </x-driver-check.field>
                </div>
                <x-driver-check.field :label="__('driver_check.bot_coupons.note')" :hint="__('driver_check.bot_coupons.note_hint')">
                    <x-driver-check.input x-model="form.note" maxlength="255" />
                </x-driver-check.field>
                <div>
                    <x-driver-check.button type="submit" variant="primary" icon="plus" ::disabled="busy">{{ __('driver_check.bot_coupons.create') }}</x-driver-check.button>
                </div>
            </form>
        </x-driver-check.surface>

        <x-driver-check.block :title="__('driver_check.tree.pages.' . $bot . '_coupons')" stage="main" count="coupons.length">
            <p x-show="stages.main.loaded && coupons.length === 0" x-cloak class="dc-none" x-text="t.empty"></p>

            <div x-show="coupons.length > 0" x-cloak>
                <x-driver-check.table min="900px">
                    <thead>
                        <tr>
                            <th>{{ __('driver_check.bot_coupons.cols.code') }}</th>
                            <th>{{ __('driver_check.bot_coupons.cols.gives') }}</th>
                            <th>{{ __('driver_check.bot_coupons.cols.used') }}</th>
                            <th>{{ __('driver_check.bot_coupons.cols.valid_until') }}</th>
                            <th>{{ __('driver_check.bot_coupons.cols.state') }}</th>
                            <th>{{ __('driver_check.bot_coupons.cols.link') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="coupon in coupons" :key="coupon.id">
                            <tr :data-off="state(coupon) !== 'ok' || null">
                                <td>
                                    <button type="button" class="font-mono text-[13px] font-semibold text-gray-900 hover:underline dark:text-white" x-on:click="copy(coupon.code)" x-text="coupon.code"></button>
                                    <span class="dc-sub2 max-w-[220px] truncate" x-show="coupon.note" x-text="coupon.note"></span>

                                    {{-- Who took it --}}
                                    <div x-show="openId === coupon.id" x-cloak class="mt-2 max-w-[380px] rounded-lg bg-gray-50 px-3 py-2 text-[12px] leading-relaxed text-gray-600 dark:bg-white/[0.04] dark:text-gray-300">
                                        <p class="font-semibold text-gray-800 dark:text-gray-100" x-text="t.uses"></p>
                                        <template x-for="use in uses" :key="use.user_id">
                                            <p><span x-text="person(use)"></span> · <span class="tabular-nums" x-text="time(use.at)"></span></p>
                                        </template>
                                        <p x-show="uses.length === 0" x-text="t.uses_none"></p>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap" x-text="duration(coupon.minutes)"></td>
                                <td class="whitespace-nowrap tabular-nums">
                                    <button type="button" class="hover:underline" x-on:click="openUses(coupon)" x-text="usedLine(coupon)"></button>
                                </td>
                                <td class="whitespace-nowrap tabular-nums text-[12.5px]" x-text="coupon.valid_until ? time(coupon.valid_until) : t.forever"></td>
                                <td><span class="dc-tag" :data-tone="stateTone(coupon)" x-text="t.states[state(coupon)]"></span></td>
                                <td class="max-w-[240px]">
                                    <template x-if="coupon.link">
                                        <button type="button" class="block max-w-full truncate text-left font-mono text-[11.5px] text-brand-600 hover:underline dark:text-brand-400" x-on:click="copy(coupon.link)" :title="t.copy" x-text="coupon.link"></button>
                                    </template>
                                    <span x-show="!coupon.link" class="text-[12px] text-gray-400" x-text="t.no_link"></span>
                                </td>
                                <td class="text-right">
                                    <x-driver-check.button size="sm" x-on:click="toggle(coupon)" ::disabled="busy">
                                        <span x-text="coupon.is_active ? t.turn_off : t.turn_on"></span>
                                    </x-driver-check.button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </div>
        </x-driver-check.block>

    </x-driver-check.shell>
</div>

@endsection
