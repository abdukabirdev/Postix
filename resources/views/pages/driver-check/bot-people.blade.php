@extends('layouts.driver-check')

@php
    /* The sender bot's one page of people is «Пользователи» (12-21 later), the profile bot's «Подписчики». */
    $titleKey = $bot === 'sender' ? 'driver_check.tree.pages.sender_requests' : 'driver_check.tree.pages.security_people';
    $sender = $bot === 'sender';
@endphp

@section('title', __($titleKey))

{{--
    The bots' people and their subscription (the owner, 12-21: "легко
    контролировать пользователей и их подписку, давать доп. время, перевести
    старых в режим оплаты и отправить уведомление"). One view in the sender
    bot's section and in the profile bot's ($bot: sender / security). The
    data comes from /api/telegram/bot-people (BotPeopleController).

    12-21 later (the owner: "Пользователи и Подписчики объединить в 1
    страницу, аккуратный UI"): in the sender bot this is the one page of its
    people - the old «Пользователи» (requests, posts, copies, leads, note,
    own limits, a message) and the subscription together. The tiles above are
    the filters; a row opens into three parts: access, note and limits,
    a message.
--}}

@section('content')

@php
    $chip = 'rounded-md border border-gray-200 px-2 py-1 text-[12px] font-medium text-gray-700 transition hover:border-brand-400 hover:text-brand-700 disabled:opacity-50 dark:border-gray-700 dark:text-gray-300 dark:hover:text-brand-300';
    $label = 'text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-500';
    $textarea = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-[13px] text-gray-900 outline-none focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white';
    $link = 'inline-flex items-center gap-1 text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400';
@endphp

<div
    x-data="dcBotPeople({
        bot: @js($bot),
        endpoints: {
            index: @js(route('api.telegram.bot-people')),
            show: @js(route('api.telegram.bot-people.show', ['person' => '__ID__'])),
            status: @js(route('api.telegram.bot-people.status')),
            time: @js(route('api.telegram.bot-people.time')),
            offer: @js(route('api.telegram.bot-people.offer')),
            @if ($sender)
                usersUpdate: @js(route('api.telegram.sender-bot.users.update', '__ID__')),
                usersStop: @js(route('api.telegram.sender-bot.users.stop', '__ID__')),
                usersMessage: @js(route('api.telegram.sender-bot.users.message', '__ID__')),
                renotify: @js(route('api.telegram.sender-bot.users.renotify', '__ID__')),
                posts: @js(route('driver-check.sender-bot.posts')),
                history: @js(route('driver-check.sender-bot.history')),
                chats: @js(route('driver-check.sender-bot.chats')),
            @endif
        },
        translations: @js(__('driver_check.bot_people')),
        work: @js($sender ? ['users' => __('driver_check.sender_bot.users'), 'confirm' => __('driver_check.sender_bot.confirm')] : null),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__($titleKey)"
            :description="__('driver_check.bot_people.description.' . $bot)"
            fold
        >
            <x-slot:actions>
                @if ($sender)
                    <a x-show="sender?.username" x-cloak :href="'https://t.me/' + (sender?.username ?? '')" target="_blank" rel="noopener" class="{{ $link }}" x-text="'@' + (sender?.username ?? '') + ' ↗'"></a>
                @endif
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

        {{-- The readings: each is the filter of the list below --}}
        <div class="dc-stats" style="grid-template-columns: repeat(auto-fit, minmax(112px, 1fr))">
            <template x-for="tile in tiles()" :key="tile.value">
                <button type="button" class="dc-stat text-left" :aria-pressed="filter === tile.value" x-on:click="filter = tile.value">
                    <p class="dc-stat__label !whitespace-normal leading-snug" x-text="tile.label"></p>
                    <p class="dc-stat__value" :class="tile.warn && 'text-warning-600 dark:text-warning-400'" x-text="loaded ? number(tile.count) : '—'"></p>
                </button>
            </template>
        </div>

        <p x-show="loaded && !payReady" x-cloak class="rounded-xl bg-warning-50 px-4 py-3 text-[13px] text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">{{ __('driver_check.bot_people.pay_off') }}</p>

        {{-- The search --}}
        <div class="dc-toolbar">
            <div class="dc-toolbar__grow">
                <x-driver-check.search model="search" :placeholder="__('driver_check.bot_people.search')" />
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
                @foreach (__('driver_check.bot_people.statuses') as $value => $statusLabel)
                    <option value="{{ $value }}" @if ($value === 'pay') :disabled="!payReady" @endif>{{ $statusLabel }}</option>
                @endforeach
            </x-driver-check.select>

            <span class="text-[12.5px] text-gray-500">{{ __('driver_check.bot_people.give_time') }}:</span>
            @foreach (__('driver_check.bot_people.quick') as $key => $quickLabel)
                <x-driver-check.button size="sm" x-on:click="quick(pickedIds, '{{ $key }}')" ::disabled="busy">{{ $quickLabel }}</x-driver-check.button>
            @endforeach
            <x-driver-check.button size="sm" x-on:click="openTime(pickedIds)" ::disabled="busy">{{ __('driver_check.bot_people.give_custom') }}</x-driver-check.button>

            <x-driver-check.button size="sm" icon="card" x-on:click="offer(pickedIds)" ::disabled="busy || !payReady" :title="__('driver_check.bot_people.offer_hint')">{{ __('driver_check.bot_people.offer') }}</x-driver-check.button>

            <button type="button" class="ml-auto text-[12.5px] font-medium text-gray-500 hover:underline" x-on:click="unpick()">{{ __('driver_check.bot_people.unselect') }}</button>
        </div>

        <x-driver-check.block :title="__($titleKey)" stage="main" count="number(matching.length)">
            <p x-show="stages.main.loaded && matching.length === 0" x-cloak class="dc-none" x-text="t.empty"></p>

            <div x-show="matching.length > 0" x-cloak>
                <x-driver-check.table min="820px">
                    <thead>
                        <tr>
                            <th class="w-8">
                                <input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="allVisiblePicked()" x-on:change="toggleVisible()" :title="t.select_all">
                            </th>
                            <th>{{ __('driver_check.bot_people.cols.person') }}</th>
                            <th>{{ __('driver_check.bot_people.cols.access') }}</th>
                            @if ($sender)
                                <th>{{ __('driver_check.bot_people.cols.work') }}</th>
                            @else
                                <th>{{ __('driver_check.bot_people.cols.profiles') }}</th>
                            @endif
                            <th>{{ __('driver_check.bot_people.cols.seen') }}</th>
                            <th class="dc-acts"></th>
                        </tr>
                    </thead>
                    <template x-for="row in visible" :key="row.id">
                        <tbody>
                            <tr :data-off="(row.state === 'banned' || row.state === 'denied') || null" :class="openId === row.id && 'bg-brand-50/40 dark:bg-white/[0.03]'">
                                <td>
                                    <input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="!!picked[row.id]" x-on:change="toggle(row)">
                                </td>

                                {{-- Who --}}
                                <td>
                                    <span class="dc-main flex max-w-[240px] items-center gap-1.5">
                                        <button type="button" class="truncate text-left hover:underline" x-on:click="openPerson(row)" x-text="person(row)"></button>
                                        <span x-show="row.work?.is_admin" class="dc-tag shrink-0" data-tone="run" x-text="work?.users.admin"></span>
                                        <span x-show="row.ours" class="dc-tag shrink-0" data-tone="ok" :title="row.work?.operator || ''" x-text="t.ours"></span>
                                    </span>
                                    <span class="dc-sub2 truncate" x-text="handle(row)"></span>
                                    <span x-show="row.work?.note" class="dc-sub2 max-w-[240px] truncate text-gray-700 dark:text-gray-200" :title="row.work?.note || ''" x-text="'📝 ' + (row.work?.note || '')"></span>
                                </td>

                                {{-- Access: the request, the subscription --}}
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="accessTone(row)" x-text="accessLabel(row)"></span>
                                    <span class="dc-sub2 tabular-nums" x-show="stateLine(row)" x-text="stateLine(row)"></span>
                                    <template x-if="row.bot_status === 'pending' && noticeLine(row)">
                                        <span class="mt-1 flex items-center gap-1.5">
                                            <span class="dc-tag" :data-tone="noticeLine(row).tone" :title="noticeLine(row).title || ''" x-text="noticeLine(row).text"></span>
                                            <button x-show="row.work?.notify_error" type="button" class="text-[12px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click="renotify(row)" :disabled="busy" x-text="work?.users.renotify"></button>
                                        </span>
                                    </template>
                                    @if ($sender)
                                        {{-- A request waiting: let in or not, right here --}}
                                        <template x-if="row.bot_status === 'pending' || row.bot_status === 'new'">
                                            <span class="mt-1.5 flex items-center gap-1.5">
                                                <x-driver-check.button size="sm" variant="primary" icon="check" x-on:click="setStatus([row.id], 'allowed')" ::disabled="busy">{{ __('driver_check.sender_bot.users.approve') }}</x-driver-check.button>
                                                <x-driver-check.button size="sm" x-on:click="reject(row)" ::disabled="busy" :title="__('driver_check.sender_bot.users.reject')" :aria-label="__('driver_check.sender_bot.users.reject')"><x-driver-check.icon name="x-circle" class="h-4 w-4" /></x-driver-check.button>
                                            </span>
                                        </template>
                                    @endif
                                </td>

                                @if ($sender)
                                    {{-- The work: posts (today), copies, drivers; what runs; own limits --}}
                                    <td class="!whitespace-normal">
                                        <template x-if="row.work">
                                            <div class="max-w-[280px]">
                                                <p class="flex flex-wrap items-baseline gap-x-2.5 gap-y-0.5 text-[12.5px] tabular-nums text-gray-600 dark:text-gray-300">
                                                    <a :href="personUrl(endpoints.posts, row)" class="hover:underline" :title="work.users.show_posts">
                                                        <b class="font-semibold text-brand-600 dark:text-brand-400" x-text="number(row.work.posts)"></b> <span x-text="t.work.posts"></span><span x-show="row.work.today_posts > 0" class="text-success-600 dark:text-success-400" x-text="' +' + row.work.today_posts"></span>
                                                    </a>
                                                    <span><b class="font-semibold text-gray-900 dark:text-white" x-text="number(row.work.copies)"></b> <span x-text="t.work.copies"></span><span x-show="row.work.copies_today > 0" class="text-success-600 dark:text-success-400" x-text="' +' + number(row.work.copies_today)"></span></span>
                                                    <span x-show="row.work.leads > 0"><b class="font-semibold text-gray-900 dark:text-white" x-text="number(row.work.leads)"></b> <span x-text="t.work.leads"></span></span>
                                                </p>
                                                <span x-show="row.work.active_posts + row.work.paused_posts > 0" class="dc-sub2 tabular-nums" x-text="work.users.running.replace(':active', row.work.active_posts).replace(':paused', row.work.paused_posts)"></span>
                                                <span x-show="row.work.limit_active || row.work.limit_per_day" class="dc-sub2 tabular-nums font-medium text-gray-700 dark:text-gray-200" x-text="'⚙️ ' + limitsLine(row)"></span>
                                            </div>
                                        </template>
                                    </td>
                                @else
                                    <td class="whitespace-nowrap text-[12.5px] text-gray-600 dark:text-gray-300" x-text="profilesLine(row)"></td>
                                @endif

                                <td class="whitespace-nowrap tabular-nums text-[12.5px] text-gray-600 dark:text-gray-300" :title="t.since_short.replace(':time', time(row.since))" x-text="row.seen ? time(row.seen) : t.never"></td>

                                <td class="dc-acts">
                                    <div class="flex justify-end">
                                        <x-driver-check.button size="icon" variant="ghost" x-on:click="openPerson(row)" ::title="t.manage" ::aria-label="t.manage">
                                            <x-driver-check.icon name="chevron-down" class="h-4 w-4 transition" ::class="openId === row.id && 'rotate-180'" />
                                        </x-driver-check.button>
                                    </div>
                                </td>
                            </tr>

                            {{-- One person opened --}}
                            <tr x-show="openId === row.id" x-cloak>
                                <td colspan="6" class="!whitespace-normal bg-gray-50/70 dark:bg-white/[0.02]">
                                    <div class="grid gap-6 py-3 pr-3 {{ $sender ? 'lg:grid-cols-3' : 'lg:grid-cols-2' }}">

                                        {{-- Access and subscription --}}
                                        <div class="flex flex-col gap-3">
                                            <p class="{{ $label }}">{{ __('driver_check.bot_people.parts.access') }}</p>
                                            <div class="grid grid-cols-2 gap-1.5">
                                                @foreach (__('driver_check.bot_people.statuses') as $value => $statusLabel)
                                                    <button
                                                        type="button"
                                                        class="rounded-lg border px-2.5 py-1.5 text-left text-[12.5px] font-medium transition disabled:opacity-50"
                                                        :class="row.status === '{{ $value }}'
                                                            ? 'border-brand-500 bg-brand-50 text-brand-800 dark:bg-brand-500/10 dark:text-brand-200'
                                                            : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-300'"
                                                        x-on:click="row.status !== '{{ $value }}' && setStatus([row.id], '{{ $value }}')"
                                                        @if ($value === 'pay') :disabled="busy || (!payReady && row.status !== 'pay')" @else :disabled="busy" @endif
                                                    >{{ $statusLabel }}</button>
                                                @endforeach
                                            </div>
                                            <p class="text-[12px] leading-snug text-gray-500" x-text="t.status_hints[row.status] ?? ''"></p>

                                            <div x-show="row.status === 'pay'" class="flex flex-col gap-2">
                                                <p class="text-[12.5px] font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.bot_people.give_time') }}</p>
                                                <div class="flex flex-wrap gap-1.5">
                                                    @foreach (__('driver_check.bot_people.quick') as $key => $quickLabel)
                                                        <button type="button" class="{{ $chip }}" x-on:click="quick([row.id], '{{ $key }}')" :disabled="busy">{{ $quickLabel }}</button>
                                                    @endforeach
                                                    <button type="button" class="{{ $chip }}" x-on:click="openTime([row.id])" :disabled="busy">{{ __('driver_check.bot_people.give_custom') }}</button>
                                                </div>
                                                <div>
                                                    <x-driver-check.button size="sm" icon="card" x-on:click="offer([row.id])" ::disabled="busy || !payReady" :title="__('driver_check.bot_people.offer_hint')">{{ __('driver_check.bot_people.offer') }}</x-driver-check.button>
                                                </div>
                                            </div>

                                            {{-- The time given, the payments --}}
                                            <div class="rounded-lg bg-white px-3 py-2 text-[12px] leading-relaxed text-gray-600 ring-1 ring-gray-100 dark:bg-white/[0.03] dark:text-gray-300 dark:ring-gray-800">
                                                <p class="font-semibold text-gray-800 dark:text-gray-100" x-text="t.details.grants"></p>
                                                <template x-for="grant in (details?.grants ?? [])" :key="grant.at + grant.minutes">
                                                    <p><span class="tabular-nums" x-text="time(grant.at)"></span> · <span x-text="grantLine(grant)"></span></p>
                                                </template>
                                                <p x-show="details && details.grants.length === 0" class="text-gray-400" x-text="t.details.none"></p>
                                                <p class="mt-1.5 font-semibold text-gray-800 dark:text-gray-100" x-text="t.details.orders"></p>
                                                <template x-for="order in (details?.orders ?? [])" :key="order.id">
                                                    <p class="tabular-nums" x-text="`#${order.id} · ${number(order.amount)} · ${order.status} · ${order.provider ?? ''} · ${time(order.paid_at)}`"></p>
                                                </template>
                                                <p x-show="details && details.orders.length === 0" class="text-gray-400" x-text="t.details.none"></p>
                                                <p x-show="!details" class="text-gray-400">…</p>
                                            </div>
                                        </div>

                                        @if ($sender)
                                            {{-- The note and own limits --}}
                                            <form class="flex flex-col gap-3" x-on:submit.prevent="saveWork(row)">
                                                <p class="{{ $label }}">{{ __('driver_check.bot_people.parts.work') }}</p>
                                                <x-driver-check.field :label="__('driver_check.sender_bot.users.note')" :hint="__('driver_check.sender_bot.users.note_hint')">
                                                    <x-driver-check.input maxlength="255" autocomplete="off" x-model="draft.note" />
                                                </x-driver-check.field>
                                                <div>
                                                    <p class="text-[12.5px] font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.users.limits') }}</p>
                                                    <p class="mb-2 text-[12px] text-gray-500" x-text="limitsHint()"></p>
                                                    <div class="grid grid-cols-2 gap-3">
                                                        <x-driver-check.field :label="__('driver_check.sender_bot.users.limit_active')">
                                                            <x-driver-check.input type="number" min="1" ::max="sender?.max.active" x-model="draft.limit_active" />
                                                        </x-driver-check.field>
                                                        <x-driver-check.field :label="__('driver_check.sender_bot.users.limit_per_day')">
                                                            <x-driver-check.input type="number" min="1" ::max="sender?.max.per_day" x-model="draft.limit_per_day" />
                                                        </x-driver-check.field>
                                                    </div>
                                                </div>
                                                <div>
                                                    <x-driver-check.button type="submit" size="sm" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.users.save') }}</x-driver-check.button>
                                                </div>
                                            </form>

                                            {{-- A message, the way to the person's work --}}
                                            <div class="flex flex-col gap-3">
                                                <p class="{{ $label }}">{{ __('driver_check.bot_people.parts.message') }}</p>
                                                <form class="flex flex-col gap-2" x-on:submit.prevent="messageUser(row)">
                                                    <textarea x-model="draft.text" rows="3" maxlength="3500" class="{{ $textarea }}" placeholder="{{ __('driver_check.sender_bot.users.message_placeholder') }}"></textarea>
                                                    <div>
                                                        <x-driver-check.button type="submit" size="sm" icon="send" ::disabled="busy || !sender?.connected || draft.text.trim() === ''">{{ __('driver_check.sender_bot.users.send') }}</x-driver-check.button>
                                                    </div>
                                                </form>
                                                <div class="flex flex-wrap gap-x-4 gap-y-1.5">
                                                    <a :href="personUrl(endpoints.posts, row)" class="{{ $link }}" x-text="work.users.show_posts + ' →'"></a>
                                                    <a :href="personUrl(endpoints.history, row)" class="{{ $link }}" x-text="work.users.show_history + ' →'"></a>
                                                    <a :href="personUrl(endpoints.chats, row)" class="{{ $link }}" x-text="work.users.show_chat + ' →'"></a>
                                                    <template x-if="row.username">
                                                        <a :href="'https://t.me/' + row.username" target="_blank" rel="noopener" class="{{ $link }}" x-text="'@' + row.username + ' ↗'"></a>
                                                    </template>
                                                </div>
                                                <div x-show="(row.work?.active_posts ?? 0) + (row.work?.paused_posts ?? 0) > 0">
                                                    <x-driver-check.button size="sm" variant="danger" icon="stop" x-on:click="stopUser(row)" ::disabled="busy">{{ __('driver_check.sender_bot.users.stop_all') }}</x-driver-check.button>
                                                </div>
                                            </div>
                                        @else
                                            {{-- The profiles --}}
                                            <div class="flex flex-col gap-2 text-[12.5px] text-gray-600 dark:text-gray-300">
                                                <p class="{{ $label }}">{{ __('driver_check.bot_people.cols.profiles') }}</p>
                                                <p x-text="profilesLine(row)"></p>
                                                <p x-text="t.since_short.replace(':time', time(row.since))"></p>
                                                <template x-if="row.username">
                                                    <a :href="'https://t.me/' + row.username" target="_blank" rel="noopener" class="{{ $link }}" x-text="'@' + row.username + ' ↗'"></a>
                                                </template>
                                            </div>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </template>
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
                            @foreach (__('driver_check.bot_people.units') as $value => $unitLabel)
                                <option value="{{ $value }}">{{ $unitLabel }}</option>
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
