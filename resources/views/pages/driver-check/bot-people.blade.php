@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_people'))

{{--
    The bots' people and their subscription (the owner, 12-21: "легко
    контролировать пользователей и их подписку, давать доп. время, перевести
    старых в режим оплаты и отправить уведомление"). One view in the sender
    bot's section and in the profile bot's ($bot: sender / security). The
    data comes from /api/telegram/bot-people (BotPeopleController).
--}}

@section('content')

<div
    x-data="dcBotPeople({
        bot: @js($bot),
        endpoints: {
            index: @js(route('api.telegram.bot-people')),
            show: @js(route('api.telegram.bot-people.show', ['person' => '__ID__'])),
            status: @js(route('api.telegram.bot-people.status')),
            time: @js(route('api.telegram.bot-people.time')),
            offer: @js(route('api.telegram.bot-people.offer')),
        },
        translations: @js(__('driver_check.bot_people')),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.' . $bot . '_people')"
            :description="__('driver_check.bot_people.description.' . $bot)"
            fold
        >
            <x-slot:actions>
                <x-driver-check.button
                    size="icon"
                    x-on:click="loadStage('main')"
                    ::disabled="anyStageLoading()"
                    :title="__('telegram.ui.refresh')"
                    :aria-label="__('telegram.ui.refresh')"
                >
                    <x-driver-check.icon name="refresh" class="h-4 w-4" ::class="anyStageLoading() && 'animate-spin'" />
                </x-driver-check.button>
            </x-slot:actions>
        </x-driver-check.page-header>

        <div class="dc-stats">
            <template x-for="one in numbers()" :key="one.label">
                <div class="dc-stat">
                    <p class="dc-stat__label" x-text="one.label"></p>
                    <p class="dc-stat__value" x-text="loaded ? number(one.value) : '—'"></p>
                </div>
            </template>
        </div>

        <p x-show="loaded && !payReady" x-cloak class="rounded-xl bg-warning-50 px-4 py-3 text-[13px] text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">{{ __('driver_check.bot_people.pay_off') }}</p>

        {{-- The filters and the search --}}
        <div class="dc-toolbar">
            <div class="dc-toolbar__grow flex flex-wrap gap-1.5">
                <template x-for="option in filters()" :key="option.value">
                    <button
                        type="button"
                        class="rounded-full border px-3 py-1 text-[12.5px] font-medium transition"
                        :class="filter === option.value
                            ? 'border-brand-500 bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300'
                            : 'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'"
                        x-on:click="filter = option.value"
                    >
                        <span x-text="option.label"></span>
                        <span class="ml-1 tabular-nums text-gray-400" x-text="number(option.count)"></span>
                    </button>
                </template>
            </div>
            <div class="w-full sm:w-72">
                <x-driver-check.input type="search" x-model.debounce.250ms="search" :placeholder="__('driver_check.bot_people.search')" />
            </div>
        </div>

        {{-- The ticked ones: everything at once --}}
        <div
            x-show="pickedIds.length > 0"
            x-cloak
            class="sticky top-16 z-20 flex flex-wrap items-center gap-2 rounded-xl border border-brand-200 bg-brand-50/95 px-4 py-2.5 shadow-sm backdrop-blur dark:border-brand-500/30 dark:bg-gray-900/95"
        >
            <span class="text-[13px] font-semibold text-brand-800 dark:text-brand-200" x-text="t.selected.replace(':count', pickedIds.length)"></span>

            <x-driver-check.select class="w-48" x-on:change="setStatus(pickedIds, $event.target.value); $event.target.value = ''" ::disabled="busy">
                <option value="">{{ __('driver_check.bot_people.set_status') }}</option>
                @foreach (__('driver_check.bot_people.statuses') as $value => $label)
                    <option value="{{ $value }}" @if ($value === 'pay') :disabled="!payReady" @endif>{{ $label }}</option>
                @endforeach
            </x-driver-check.select>

            <span class="text-[12.5px] text-gray-500">{{ __('driver_check.bot_people.give_time') }}:</span>
            @foreach (__('driver_check.bot_people.quick') as $key => $label)
                <x-driver-check.button size="sm" x-on:click="quick(pickedIds, '{{ $key }}')" ::disabled="busy">{{ $label }}</x-driver-check.button>
            @endforeach
            <x-driver-check.button size="sm" x-on:click="openTime(pickedIds)" ::disabled="busy">{{ __('driver_check.bot_people.give_custom') }}</x-driver-check.button>

            <x-driver-check.button size="sm" icon="card" x-on:click="offer(pickedIds)" ::disabled="busy || !payReady" :title="__('driver_check.bot_people.offer_hint')">{{ __('driver_check.bot_people.offer') }}</x-driver-check.button>

            <button type="button" class="ml-auto text-[12.5px] font-medium text-gray-500 hover:underline" x-on:click="unpick()">{{ __('driver_check.bot_people.unselect') }}</button>
        </div>

        <x-driver-check.block :title="__('driver_check.tree.pages.' . $bot . '_people')" stage="main" count="number(matching.length)">
            <p x-show="stages.main.loaded && matching.length === 0" x-cloak class="dc-none" x-text="t.empty"></p>

            <div x-show="matching.length > 0" x-cloak>
                <x-driver-check.table min="980px">
                    <thead>
                        <tr>
                            <th class="w-8">
                                <input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="allVisiblePicked()" x-on:change="toggleVisible()" :title="t.select_all">
                            </th>
                            <th>{{ __('driver_check.bot_people.cols.person') }}</th>
                            <th>{{ __('driver_check.bot_people.cols.state') }}</th>
                            <th>{{ __('driver_check.bot_people.cols.status') }}</th>
                            @if ($bot === 'security')
                                <th>{{ __('driver_check.bot_people.cols.profiles') }}</th>
                            @endif
                            <th>{{ __('driver_check.bot_people.cols.actions') }}</th>
                            <th>{{ __('driver_check.bot_people.cols.since') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in visible" :key="row.id">
                            <tr :data-off="(row.state === 'banned' || row.state === 'denied') || null" :class="openId === row.id && 'bg-brand-50/40 dark:bg-white/[0.03]'">
                                <td>
                                    <input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="!!picked[row.id]" x-on:change="toggle(row)">
                                </td>
                                <td>
                                    <button type="button" class="dc-main block max-w-[260px] truncate text-left hover:underline" x-on:click="openPerson(row)" x-text="person(row)"></button>
                                    <span class="dc-sub2">
                                        <span x-text="handle(row)"></span>
                                        <span x-show="row.ours" class="dc-tag ml-1" data-tone="ok" x-text="t.ours"></span>
                                    </span>

                                    {{-- One person opened: the time given, the payments --}}
                                    <div x-show="openId === row.id" x-cloak class="mt-2 max-w-[420px] rounded-lg bg-gray-50 px-3 py-2 text-[12px] leading-relaxed text-gray-600 dark:bg-white/[0.04] dark:text-gray-300">
                                        <p class="font-semibold text-gray-800 dark:text-gray-100" x-text="t.details.grants"></p>
                                        <template x-for="grant in (details?.grants ?? [])" :key="grant.at + grant.minutes">
                                            <p><span class="tabular-nums" x-text="time(grant.at)"></span> · <span x-text="grantLine(grant)"></span></p>
                                        </template>
                                        <p x-show="details && details.grants.length === 0" x-text="t.details.none"></p>
                                        <p class="mt-1.5 font-semibold text-gray-800 dark:text-gray-100" x-text="t.details.orders"></p>
                                        <template x-for="order in (details?.orders ?? [])" :key="order.id">
                                            <p class="tabular-nums" x-text="`#${order.id} · ${number(order.amount)} · ${order.status} · ${order.provider ?? ''} · ${time(order.paid_at)}`"></p>
                                        </template>
                                        <p x-show="details && details.orders.length === 0" x-text="t.details.none"></p>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="stateTone(row)" x-text="t.states[row.state] ?? row.state"></span>
                                    <span class="dc-sub2 tabular-nums" x-show="stateLine(row)" x-text="stateLine(row)"></span>
                                </td>
                                <td>
                                    <x-driver-check.select class="w-44" x-on:change="setStatus([row.id], $event.target.value)" ::disabled="busy">
                                        @foreach (__('driver_check.bot_people.statuses') as $value => $label)
                                            <option value="{{ $value }}" :selected="row.status === '{{ $value }}'" @if ($value === 'pay') :disabled="!payReady && row.status !== 'pay'" @endif>{{ $label }}</option>
                                        @endforeach
                                    </x-driver-check.select>
                                </td>
                                @if ($bot === 'security')
                                    <td class="whitespace-nowrap text-[12.5px] text-gray-600 dark:text-gray-300" x-text="profilesLine(row)"></td>
                                @endif
                                <td>
                                    <div class="flex flex-wrap items-center gap-1" x-show="row.status === 'pay'">
                                        @foreach (__('driver_check.bot_people.quick') as $key => $label)
                                            <button type="button" class="rounded-md border border-gray-200 px-1.5 py-0.5 text-[11.5px] font-medium text-gray-700 hover:border-brand-400 hover:text-brand-700 disabled:opacity-50 dark:border-gray-700 dark:text-gray-300" x-on:click="quick([row.id], '{{ $key }}')" :disabled="busy">{{ $label }}</button>
                                        @endforeach
                                        <button type="button" class="rounded-md border border-gray-200 px-1.5 py-0.5 text-[11.5px] font-medium text-gray-700 hover:border-brand-400 disabled:opacity-50 dark:border-gray-700 dark:text-gray-300" x-on:click="openTime([row.id])" :disabled="busy">…</button>
                                        <button type="button" class="rounded-md border border-gray-200 px-1.5 py-0.5 text-[11.5px] font-medium text-brand-700 hover:border-brand-400 disabled:opacity-50 dark:border-gray-700 dark:text-brand-300" x-on:click="offer([row.id])" :disabled="busy || !payReady" :title="t.offer_hint" x-text="t.offer"></button>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap tabular-nums text-[12.5px] text-gray-500" x-text="time(row.since)"></td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>

                <div x-show="matching.length > shown" class="flex justify-center p-3">
                    <x-driver-check.button size="sm" x-on:click="shown += 200">{{ __('driver_check.bot_people.more') }}</x-driver-check.button>
                </div>
            </div>
        </x-driver-check.block>

        <details class="dc-more px-1">
            <summary>{{ __('driver_check.bot_people.how.title') }}</summary>
            <ol class="flex list-decimal flex-col gap-2 pl-5 text-[13px] leading-relaxed text-gray-700 dark:text-gray-300">
                @foreach (__('driver_check.bot_people.how.steps') as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </details>

        {{-- The time window: how much, for whom --}}
        <x-driver-check.modal open="timeOpen" close="timeOpen = false" :title="__('driver_check.bot_people.give_time')">
            <form class="flex flex-col gap-4 p-5" x-on:submit.prevent="giveCustom()">
                <p class="text-[13px] text-gray-600 dark:text-gray-300" x-text="t.selected.replace(':count', timeIds.length)"></p>
                <div class="grid grid-cols-2 gap-3">
                    <x-driver-check.field :label="__('driver_check.bot_people.amount')">
                        <x-driver-check.input type="number" min="1" step="1" x-model.number="timeAmount" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_people.unit')">
                        <x-driver-check.select x-model="timeUnit">
                            @foreach (__('driver_check.bot_people.units') as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-driver-check.select>
                    </x-driver-check.field>
                </div>
                <x-driver-check.field :label="__('driver_check.bot_people.note')">
                    <x-driver-check.input x-model="timeNote" maxlength="255" />
                </x-driver-check.field>
                <div class="flex justify-end gap-2">
                    <x-driver-check.button x-on:click="timeOpen = false">{{ __('driver_check.bot_people.cancel') }}</x-driver-check.button>
                    <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.bot_people.give') }}</x-driver-check.button>
                </div>
            </form>
        </x-driver-check.modal>

    </x-driver-check.shell>
</div>

@endsection
