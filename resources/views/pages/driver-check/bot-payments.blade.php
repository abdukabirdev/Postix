@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_payments'))

{{--
    The bots' payment (the owner, 12-15): a subscription paid by a Click or
    a Payme link. One view in the sender bot's section and in the profile
    bot's ($bot: sender / security). The price and the switch are the
    bot's own; so is the Click cashier (CLICK_SENDER_* ...; a bot without
    its own pays into the shared CLICK_*); Payme is one for both bots. Set
    in .env only - shown here, never changed. The data comes from
    /api/telegram/bot-payments (BotPaymentController).
--}}

@section('content')

@php
    $toggleTrack = 'absolute inset-0 rounded-full bg-gray-300 transition peer-checked:bg-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/50 dark:bg-gray-700';
    $toggleKnob = 'absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-4';
    $head = 'flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800';
    $headIcon = 'flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300';
@endphp

<div
    x-data="dcBotPayments({
        bot: @js($bot),
        endpoints: {
            show: @js(route('api.telegram.bot-payments')),
            update: @js(route('api.telegram.bot-payments.update')),
            orders: @js(route('api.telegram.bot-payments.orders')),
            export: @js(route('api.telegram.bot-payments.export')),
        },
        translations: @js(__('driver_check.bot_payments')),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.' . $bot . '_payments')"
            :description="__('driver_check.bot_payments.description.' . $bot)"
            fold
        >
            <x-slot:actions>
                <x-driver-check.button
                    size="icon"
                    x-on:click="loadStages(['main', 'orders'])"
                    ::disabled="anyStageLoading()"
                    :title="__('telegram.ui.refresh')"
                    :aria-label="__('telegram.ui.refresh')"
                >
                    <x-driver-check.icon name="refresh" class="h-4 w-4" ::class="anyStageLoading() && 'animate-spin'" />
                </x-driver-check.button>
            </x-slot:actions>
        </x-driver-check.page-header>

        {{-- Does this bot ask for money now --}}
        <div class="dc-state" :data-tone="state().card">
            <div class="dc-state__text">
                <p class="dc-state__title flex items-center gap-2">
                    <span class="dc-dot shrink-0" :class="state().tone"></span>
                    <span x-text="state().title"></span>
                </p>
                <p class="dc-state__line" x-show="loaded" x-text="state().text"></p>
            </div>

            <div class="dc-state__acts" x-show="loaded" x-cloak>
                <label class="flex cursor-pointer items-center gap-2 text-[13px] font-medium text-gray-700 dark:text-gray-200">
                    <span x-text="price.enabled ? t.state.switch_on : t.state.switch_off"></span>
                    <span class="relative inline-flex h-6 w-10 items-center">
                        <input type="checkbox" class="peer sr-only" :checked="price.enabled" :disabled="busy" x-on:change="toggle()">
                        <span class="{{ $toggleTrack }}"></span>
                        <span class="{{ $toggleKnob }}"></span>
                    </span>
                </label>
            </div>
        </div>

        {{-- The money --}}
        <div class="dc-stats">
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.bot_payments.numbers.paid_today') }}</p>
                <p class="dc-stat__value" x-text="loaded ? sum(numbers.paid_today) : '—'"></p>
            </div>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.bot_payments.numbers.paid_30') }}</p>
                <p class="dc-stat__value" x-text="loaded ? sum(numbers.paid_30) : '—'"></p>
            </div>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.bot_payments.numbers.orders_30') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(numbers.orders_30) : '—'"></p>
            </div>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.bot_payments.numbers.active') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(numbers.active) : '—'"></p>
            </div>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.bot_payments.numbers.ended') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(numbers.ended) : '—'"></p>
            </div>
        </div>

        <div class="flex flex-col gap-3">
            {{-- The price of this bot --}}
            <x-driver-check.surface class="flex flex-col overflow-hidden">
                <div class="{{ $head }}">
                    <span class="{{ $headIcon }}"><x-driver-check.icon name="card" class="h-[18px] w-[18px]" /></span>
                    <div>
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_payments.price.title') }}</h2>
                        <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.bot_payments.price.hint') }}</p>
                    </div>
                </div>

                <form class="flex flex-1 flex-col gap-4 p-5" x-on:submit.prevent="savePrice()">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-driver-check.field :label="__('driver_check.bot_payments.price.price')">
                            <x-driver-check.input type="number" min="0" step="1" x-model.number="price.price" />
                        </x-driver-check.field>
                        {{-- The term: months to the same day (12-21, by default) or days --}}
                        <x-driver-check.field :label="__('driver_check.bot_payments.price.days')">
                            <div class="flex gap-2">
                                {{-- The input is w-full by itself: its width comes from the box around it --}}
                                <div class="w-20 shrink-0">
                                    <x-driver-check.input type="number" min="1" ::max="price.unit === 'month' ? 12 : 366" step="1" x-model.number="price.length" />
                                </div>
                                <x-driver-check.select class="flex-1" x-model="price.unit" x-on:change="price.length = $event.target.value === 'month' ? 1 : 30">
                                    @foreach (__('driver_check.bot_payments.price.units') as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </x-driver-check.select>
                            </div>
                        </x-driver-check.field>
                        <x-driver-check.field :label="__('driver_check.bot_payments.price.remind_days')" :hint="__('driver_check.bot_payments.price.remind_hint')">
                            <x-driver-check.input type="number" min="0" max="10" x-model.number="price.remind_days" />
                        </x-driver-check.field>
                    </div>

                    <div class="rounded-xl bg-gray-50 px-3.5 py-3 text-[12.5px] leading-relaxed text-gray-600 dark:bg-white/[0.03] dark:text-gray-300">
                        <p x-text="preview()"></p>
                        <p x-show="price.unit === 'month'" class="mt-1 text-gray-500">{{ __('driver_check.bot_payments.price.preview_month') }}</p>
                    </div>

                    <div class="mt-auto pt-1">
                        <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.bot_payments.save') }}</x-driver-check.button>
                    </div>
                </form>

                {{-- The ways to pay the bot shows (the owner, 12-21): saved at once, only while the payment is on; off with the password --}}
                <div class="border-t border-gray-100 px-5 pb-5 pt-4 dark:border-gray-800" x-show="loaded" x-cloak>
                    <div class="mb-3 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <p class="text-[13px] font-semibold text-gray-900 dark:text-white">{{ __('driver_check.bot_payments.methods.title') }}</p>
                        <p class="text-[12px] text-gray-500" x-text="mine.enabled ? t.methods.hint : t.methods.locked"></p>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <template x-for="method in methods()" :key="method.key">
                            <label
                                class="flex items-center justify-between gap-3 rounded-2xl border px-4 py-3 transition"
                                :class="[
                                    method.can ? 'cursor-pointer hover:border-gray-300 dark:hover:border-gray-600' : 'cursor-not-allowed opacity-50',
                                    method.on ? 'border-gray-200 bg-white dark:border-gray-700 dark:bg-white/[0.03]' : 'border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-white/[0.01]',
                                ]"
                            >
                                <span class="flex min-w-0 items-center gap-3">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-[14px] font-bold text-white shadow-sm" :style="`background: ${method.color}`" x-text="method.letter"></span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-gray-950 dark:text-white" x-text="method.name"></span>
                                        <span class="block truncate text-[12px]" :class="method.on ? 'text-gray-600 dark:text-gray-300' : 'text-gray-400'" x-text="method.line"></span>
                                    </span>
                                </span>

                                <span class="relative inline-flex h-7 w-12 shrink-0 items-center">
                                    <input
                                        type="checkbox"
                                        class="peer sr-only"
                                        :checked="method.on"
                                        :disabled="busy || !method.can"
                                        :aria-label="method.name"
                                        x-on:change="toggleMethod(method.key, $event)"
                                    >
                                    <span
                                        class="absolute inset-0 rounded-full bg-gray-300 shadow-inner transition-colors duration-200 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/50 dark:bg-gray-700"
                                        :style="method.on ? `background: ${method.color}` : ''"
                                    ></span>
                                    <span class="absolute left-1 h-5 w-5 rounded-full bg-white shadow-md transition-transform duration-200 peer-checked:translate-x-5"></span>
                                </span>
                            </label>
                        </template>
                    </div>
                </div>
            </x-driver-check.surface>

            {{-- How it goes, who pays: folded, read once (12-18: "too much text") --}}
            <details class="dc-more px-1">
                <summary>{{ __('driver_check.bot_payments.how.title') }}</summary>
                <ol class="flex list-decimal flex-col gap-2 pl-5 text-[13px] leading-relaxed text-gray-700 dark:text-gray-300">
                    @foreach (__('driver_check.bot_payments.how.steps.' . $bot) as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ol>
            </details>
        </div>

        {{-- Who has paid until when --}}
        <x-driver-check.block :title="__('driver_check.bot_payments.subscriptions.title')" stage="main" count="number(subscriptions.length)">
            <p x-show="stages.main.loaded && subscriptions.length === 0" x-cloak class="dc-none" x-text="t.subscriptions.empty"></p>

            <div x-show="subscriptions.length > 0" x-cloak>
                <x-driver-check.table min="640px">
                    <thead>
                        <tr>
                            <th>{{ __('driver_check.bot_payments.cols.person') }}</th>
                            <th>{{ __('driver_check.bot_payments.cols.until') }}</th>
                            <th class="dc-num">{{ __('driver_check.bot_payments.cols.payments') }}</th>
                            <th class="dc-num">{{ __('driver_check.bot_payments.cols.total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in subscriptions" :key="row.user_id">
                            <tr :data-off="!row.active || null">
                                <td>
                                    <span class="dc-main block max-w-[280px] truncate" x-text="person(row)"></span>
                                    <span class="dc-sub2" x-text="handle(row)"></span>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="row.active ? 'ok' : 'warn'" x-text="row.active ? t.subscriptions.active : t.subscriptions.ended"></span>
                                    <span class="dc-sub2 tabular-nums" x-text="time(row.paid_until)"></span>
                                </td>
                                <td class="dc-num" x-text="number(row.orders)"></td>
                                <td class="dc-num whitespace-nowrap" x-text="sum(row.amount)"></td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </div>
        </x-driver-check.block>

        {{-- The Excel workbook: the payments, every bill, the tries and the subscriptions of a period --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex flex-wrap items-end gap-4 p-5">
                <div class="flex min-w-[240px] flex-1 items-start gap-3">
                    <span class="{{ $headIcon }}"><x-driver-check.icon name="download" class="h-[18px] w-[18px]" /></span>
                    <div>
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_payments.export.title') }}</h2>
                        <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.bot_payments.export.hint') }}</p>
                    </div>
                </div>
                <x-driver-check.field :label="__('driver_check.bot_payments.export.from')">
                    <x-driver-check.input type="date" x-model="exportFrom" />
                </x-driver-check.field>
                <x-driver-check.field :label="__('driver_check.bot_payments.export.to')">
                    <x-driver-check.input type="date" x-model="exportTo" />
                </x-driver-check.field>
                <x-driver-check.button variant="primary" icon="download" href="#" ::href="exportUrl()">
                    {{ __('driver_check.bot_payments.export.button') }}
                </x-driver-check.button>
            </div>
        </x-driver-check.surface>

        {{-- The payments and the tries --}}
        <div class="dc-toolbar">
            <div class="dc-toolbar__grow flex flex-wrap gap-1.5">
                <template x-for="option in [
                    { value: '', label: t.orders.filters.tried },
                    { value: 'paid', label: t.orders.filters.paid },
                    { value: 'open', label: t.orders.filters.open },
                    { value: 'refunded', label: t.orders.filters.refunded },
                    { value: 'cancelled', label: t.orders.filters.cancelled },
                ]" :key="option.value">
                    <button
                        type="button"
                        class="rounded-full border px-3 py-1 text-[12.5px] font-medium transition"
                        :class="status === option.value
                            ? 'border-brand-500 bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300'
                            : 'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'"
                        x-on:click="status = option.value"
                        x-text="option.label"
                    ></button>
                </template>
            </div>
        </div>

        <x-driver-check.block :title="__('driver_check.bot_payments.orders.title')" stage="orders" count="number(orders.length)">
            <p x-show="stages.orders.loaded && orders.length === 0" x-cloak class="dc-none" x-text="t.orders.empty"></p>

            <div x-show="orders.length > 0" x-cloak>
                <x-driver-check.table min="820px">
                    <thead>
                        <tr>
                            <th class="dc-num">#</th>
                            <th>{{ __('driver_check.bot_payments.cols.person') }}</th>
                            <th class="dc-num">{{ __('driver_check.bot_payments.cols.amount') }}</th>
                            <th>{{ __('driver_check.bot_payments.cols.status') }}</th>
                            <th>{{ __('driver_check.bot_payments.cols.tries') }}</th>
                            <th>{{ __('driver_check.bot_payments.cols.time') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="order in orders" :key="order.id">
                            <tr :data-off="order.status === 'cancelled' || null">
                                <td class="dc-num tabular-nums text-gray-500" x-text="order.id"></td>
                                <td>
                                    <span class="dc-main block max-w-[260px] truncate" x-text="person(order)"></span>
                                    <span class="dc-sub2" x-text="handle(order)"></span>
                                </td>
                                <td class="dc-num whitespace-nowrap">
                                    <span x-text="sum(order.amount)"></span>
                                    <span class="dc-sub2" x-text="order.period || t.orders.days.replace(':days', order.days)"></span>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="orderTone(order)" x-text="t.orders.statuses[order.status] ?? order.status"></span>
                                    <span x-show="order.provider" class="dc-sub2" x-text="({click: 'Click', payme: 'Payme', paymesub: 'Payme (карта)'}[order.provider] || order.provider) + (order.provider_transaction_id ? ' · ' + order.provider_transaction_id : '')"></span>
                                    <span x-show="order.paid_until" class="dc-sub2 tabular-nums" x-text="period(order)"></span>
                                </td>
                                <td class="max-w-[280px] text-[12.5px] text-gray-600 dark:text-gray-300" x-text="triesLine(order) || '—'"></td>
                                <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="time(order.paid_at || order.created_at)"></td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </div>
        </x-driver-check.block>

        {{-- The cashiers and the receipt: set once, folded at the bottom (12-18); a cashier not ready shows on the line --}}
        <details class="dc-more">
            <summary>
                {{ __('driver_check.bot_payments.cash.folded') }}
                <span x-show="cashiers().some((cashier) => !cashier.ready)" x-cloak class="dc-tag" data-tone="warn" x-text="t.cash.not_ready"></span>
            </summary>
        <div class="flex flex-col gap-5">
        {{-- The cashiers: this bot's own Click (or the shared one) and the one Payme; set in .env only --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="{{ $head }}">
                <span class="{{ $headIcon }}"><x-driver-check.icon name="key" class="h-[18px] w-[18px]" /></span>
                <div>
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_payments.cash.title') }}</h2>
                    <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.bot_payments.cash.hint') }}</p>
                </div>
            </div>

            <div class="flex flex-col gap-6 p-5">
                <div class="grid gap-6 lg:grid-cols-2">
                    <template x-for="cashier in cashiers()" :key="cashier.name">
                        <div class="flex flex-col gap-2">
                            <p class="flex items-center gap-2 text-[13px] font-semibold text-gray-900 dark:text-white">
                                <span x-text="cashier.name"></span>
                                <span class="dc-tag" :data-tone="cashier.ready ? 'ok' : 'warn'" x-text="cashier.ready ? t.cash.ready : t.cash.not_ready"></span>
                                <span x-show="cashier.own !== null" class="dc-tag" :data-tone="cashier.own ? 'ok' : ''" x-text="cashier.own ? t.cash.own : t.cash.shared"></span>
                                <span x-show="cashier.test" x-cloak class="dc-tag" data-tone="run" x-text="t.cash.test_short"></span>
                            </p>
                            <dl class="divide-y divide-gray-100 rounded-xl border border-gray-100 text-[12.5px] dark:divide-gray-800 dark:border-gray-800">
                                <template x-for="row in cashier.rows" :key="row.env">
                                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 px-3.5 py-2">
                                        <dt class="font-mono text-[12px] text-gray-500" x-text="row.env"></dt>
                                        <dd class="tabular-nums" :class="row.value ? 'text-gray-900 dark:text-gray-100' : 'text-gray-400'" x-text="row.value || (row.optional ? t.cash.optional : t.cash.key_none)"></dd>
                                    </div>
                                </template>
                            </dl>
                        </div>
                    </template>
                </div>

                <p class="rounded-xl bg-gray-50 px-4 py-3 text-[12.5px] leading-relaxed text-gray-600 dark:bg-white/[0.03] dark:text-gray-300">{{ __('driver_check.bot_payments.cash.env_hint') }} <span class="font-mono text-[12px]" x-text="ownPrefix()"></span></p>

                {{-- What Click and Payme are to be given --}}
                <div class="rounded-xl bg-gray-50 px-4 py-3 text-[12.5px] leading-relaxed text-gray-700 dark:bg-white/[0.03] dark:text-gray-300">
                    <p class="mb-2 font-semibold text-gray-900 dark:text-white">{{ __('driver_check.bot_payments.cash.give') }}</p>
                    <template x-for="line in [
                        { label: t.cash.give_click, value: settings?.addresses?.click },
                        { label: t.cash.give_payme, value: settings?.addresses?.payme },
                        { label: t.cash.give_field, value: settings?.addresses?.payme_field },
                    ]" :key="line.label">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 py-0.5">
                            <span class="text-gray-500" x-text="line.label"></span>
                            <code class="rounded bg-white px-1.5 py-0.5 text-[12px] text-gray-900 dark:bg-gray-900 dark:text-gray-100" x-text="line.value || '—'"></code>
                            <button type="button" class="text-[12px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click="copy(line.value)" x-text="t.copy"></button>
                        </div>
                    </template>
                </div>
            </div>
        </x-driver-check.surface>

        {{-- The receipt (optional), kept in the base --}}
        <x-driver-check.surface class="overflow-hidden">
            <form class="flex flex-col gap-3 p-5" x-on:submit.prevent="saveFiscal()" autocomplete="off">
                <p class="text-[13px] font-semibold text-gray-900 dark:text-white">{{ __('driver_check.bot_payments.cash.fiscal') }}</p>
                <div class="grid gap-3 sm:grid-cols-3">
                    <x-driver-check.field :label="__('driver_check.bot_payments.cash.fiscal_code')" :hint="__('driver_check.bot_payments.cash.fiscal_hint')">
                        <x-driver-check.input x-model="fiscal.code" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_payments.cash.fiscal_package')">
                        <x-driver-check.input x-model="fiscal.package_code" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_payments.cash.fiscal_vat')">
                        <x-driver-check.input type="number" min="0" max="100" x-model.number="fiscal.vat" />
                    </x-driver-check.field>
                </div>
                <div>
                    <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.bot_payments.save') }}</x-driver-check.button>
                </div>
            </form>
        </x-driver-check.surface>
        </div>
        </details>

    </x-driver-check.shell>
</div>

@endsection
