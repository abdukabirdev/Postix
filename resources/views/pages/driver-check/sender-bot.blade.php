@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.sender_' . $page))

@section('content')

@php
    $toggleTrack = 'absolute inset-0 rounded-full bg-gray-300 transition peer-checked:bg-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/50 dark:bg-gray-700';
    $toggleKnob = 'absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-4';
@endphp

<div
    x-data="dcSenderBot({
        part: @js($part),
        page: @js($page),
        endpoints: {
            show: @js(route('api.telegram.sender-bot')),
            update: @js(route('api.telegram.sender-bot.update')),
            connect: @js(route('api.telegram.sender-bot.connect')),
            disconnect: @js(route('api.telegram.sender-bot.disconnect')),
            hook: @js(route('api.telegram.sender-bot.hook')),
            hookSet: @js(route('api.telegram.sender-bot.hook.set')),
            notify: @js(route('api.telegram.sender-bot.notify')),
            notifyTest: @js(route('api.telegram.sender-bot.notify.test')),
            limits: @js(route('api.telegram.sender-bot.limits')),
            stats: @js(route('api.telegram.sender-bot.stats')),
            users: @js(route('api.telegram.sender-bot.users')),
            usersUpdate: @js(route('api.telegram.sender-bot.users.update', '__ID__')),
            usersStop: @js(route('api.telegram.sender-bot.users.stop', '__ID__')),
            usersMessage: @js(route('api.telegram.sender-bot.users.message', '__ID__')),
            usersBroadcast: @js(route('api.telegram.sender-bot.users.broadcast')),
            decide: @js(route('api.telegram.sender-bot.users.decide', '__ID__')),
            renotify: @js(route('api.telegram.sender-bot.users.renotify', '__ID__')),
            groups: @js(route('api.telegram.sender-bot.groups')),
            groupsStore: @js(route('api.telegram.sender-bot.groups.store')),
            groupsCheck: @js(route('api.telegram.sender-bot.groups.check')),
            groupsUpdate: @js(route('api.telegram.sender-bot.groups.update', '__ID__')),
            groupsDestroy: @js(route('api.telegram.sender-bot.groups.destroy', '__ID__')),
            posts: @js(route('api.telegram.sender-bot.posts')),
            postStop: @js(route('api.telegram.sender-bot.posts.stop', '__ID__')),
            postShow: @js(route('api.telegram.sender-bot.posts.show', '__ID__')),
            postAction: @js(str_replace('/pause', '/__ACTION__', route('api.telegram.sender-bot.posts.action', ['senderBotPost' => '__ID__', 'action' => 'pause']))),
            options: @js(route('api.telegram.sender-bot.options')),
            relay: @js(route('api.telegram.sender-bot.relay')),
            history: @js(route('api.telegram.sender-bot.history')),
            leads: @js(route('api.telegram.sender-bot.leads')),
            links: @js(route('api.telegram.sender-bot.links')),
            linkIps: @js(route('api.telegram.sender-bot.links.ips')),
            linksPeople: @js(route('driver-check.sender-bot.links-people')),
            chats: @js(route('api.telegram.sender-bot.chats')),
            chat: @js(route('api.telegram.sender-bot.chats.show', '__ID__')),
            chatSend: @js(route('api.telegram.sender-bot.chats.store', '__ID__')),
        },
        translations: @js(__('driver_check.sender_bot')),
    })"
>
    <x-driver-check.shell>

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.sender_' . $page)"
            :description="__('driver_check.sender_bot.about.' . $page)"
        >
            <x-slot:actions>
                <x-driver-check.button
                    size="icon"
                    x-on:click="load()"
                    ::disabled="loading"
                    :title="__('telegram.ui.refresh')"
                    :aria-label="__('telegram.ui.refresh')"
                >
                    <x-driver-check.icon name="refresh" class="h-4 w-4" ::class="loading && 'animate-spin'" />
                </x-driver-check.button>
            </x-slot:actions>
        </x-driver-check.page-header>

        <x-driver-check.error-alert :title="__('driver_check.sender_bot.load_failed')" retry="load()" />

        <div x-show="!loaded && loading" class="dc-skeleton h-40 rounded-2xl bg-gray-100 dark:bg-white/[0.06]"></div>

        <template x-if="loaded">
            <div class="flex flex-col gap-5">

                @if ($part !== 'settings')
                {{-- Every page but the settings needs the bot first --}}
                <p x-show="!bot.connected" x-cloak class="rounded-xl border border-warning-200 bg-warning-25 px-4 py-3 text-[13px] text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/[0.07] dark:text-warning-300">
                    {{ __('driver_check.sender_bot.needs_bot') }}
                    <a href="{{ route('driver-check.sender-bot.settings') }}" class="font-semibold underline-offset-2 hover:underline">{{ __('driver_check.tree.pages.sender_settings') }} →</a>
                </p>

                <p x-show="bot.connected && state().key !== 'on'" x-cloak class="flex items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 px-4 py-2.5 text-[12.5px] text-gray-600 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-300">
                    <span class="dc-dot shrink-0" :class="state().tone"></span>
                    <span x-text="state().text"></span>
                </p>
                @endif

                @if ($part === 'posts' || $part === 'history')
                {{-- One person's list: who, and the way back to everyone --}}
                <p x-show="personTitle()" x-cloak class="flex flex-wrap items-center gap-2 rounded-xl border border-brand-200 bg-brand-25 px-4 py-2.5 text-[13px] text-brand-800 dark:border-brand-500/30 dark:bg-brand-500/[0.07] dark:text-brand-300">
                    <x-driver-check.icon name="user" class="h-4 w-4 shrink-0" />
                    <span class="font-medium" x-text="personTitle()"></span>
                    <button type="button" class="ml-auto text-[12.5px] font-semibold underline-offset-2 hover:underline" x-on:click="resetPerson()" x-text="part === 'history' ? t.history.reset : t.posts.reset"></button>
                </p>
                @endif

                @if ($part === 'requests' || $part === 'posts' || $part === 'leads')
                {{-- The readings: each is the filter of the list below --}}
                <div class="dc-stats">
                    <template x-for="tile in tiles()" :key="tile.value">
                        <button type="button" class="dc-stat" :aria-pressed="filter === tile.value" x-on:click="setFilter(tile.value)">
                            <p class="dc-stat__label" x-text="tile.label"></p>
                            <p class="dc-stat__value" :class="tile.warn && 'text-warning-600 dark:text-warning-400'" x-text="number(tile.total ?? 0)"></p>
                        </button>
                    </template>
                </div>
                @endif

                @if ($part === 'overview')
                {{-- ===================== Overview ===================== --}}
                <div x-show="!stats" class="dc-skeleton h-24 rounded-xl bg-gray-100 dark:bg-white/[0.06]"></div>

                <template x-if="stats">
                    <div class="flex flex-col gap-5">

                        @if ($page === 'overview')
                        {{-- Today, with yesterday and the week under each reading --}}
                        <div>
                            <p class="mb-2 text-[12px] font-semibold uppercase tracking-wide text-gray-500">{{ __('driver_check.sender_bot.overview.today') }}</p>
                            <div class="dc-stats">
                                <template x-for="key in ['posts', 'posters', 'copies', 'failed', 'leads', 'requests']" :key="key">
                                    <div class="dc-stat">
                                        <p class="dc-stat__label" x-text="t.overview.tiles[key]"></p>
                                        <p class="dc-stat__value" :class="key === 'failed' && stats.periods.today.failed > 0 && 'text-error-600 dark:text-error-400'" x-text="number(stats.periods.today[key] ?? 0)"></p>
                                        <p class="mt-0.5 truncate text-[11.5px] text-gray-500" x-text="then(key)"></p>
                                    </div>
                                </template>
                            </div>
                        </div>

                        {{-- What is waiting to go --}}
                        <x-driver-check.block :title="__('driver_check.sender_bot.overview.queue.title')" :flush="false">
                            <x-slot:actions>
                                <a href="{{ route('driver-check.sender-bot.posts') }}" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400">{{ __('driver_check.tree.pages.sender_posts') }} →</a>
                            </x-slot:actions>

                            <dl class="grid grid-cols-2 gap-x-6 gap-y-3 text-[12.5px] sm:grid-cols-3 xl:grid-cols-6">
                                <div>
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.active') }}</dt>
                                    <dd class="text-lg font-semibold tabular-nums text-gray-950 dark:text-white" x-text="number(stats.queue.active)"></dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.paused') }}</dt>
                                    <dd class="text-lg font-semibold tabular-nums text-gray-950 dark:text-white" x-text="number(stats.queue.paused)"></dd>
                                </div>
                                <div :title="t.overview.queue.late_hint">
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.late') }}</dt>
                                    <dd class="text-lg font-semibold tabular-nums" :class="stats.queue.late > 0 ? 'text-error-600 dark:text-error-400' : 'text-gray-950 dark:text-white'" x-text="number(stats.queue.late)"></dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.next') }}</dt>
                                    <dd class="text-lg font-semibold tabular-nums text-gray-950 dark:text-white" x-text="stats.queue.next_at ? time(stats.queue.next_at) : '—'"></dd>
                                </div>
                                <div class="col-span-2 sm:col-span-1">
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.hour') }}</dt>
                                    <dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100" x-text="t.overview.queue.hour_value.replace(':copies', number(stats.queue.copies_next_hour)).replace(':rounds', number(stats.queue.rounds_next_hour)).replace(':groups', number(stats.queue.groups))"></dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500">{{ __('driver_check.sender_bot.overview.queue.groups') }}</dt>
                                    <dd class="text-lg font-semibold tabular-nums" :class="stats.queue.groups === 0 ? 'text-error-600 dark:text-error-400' : 'text-gray-950 dark:text-white'" x-text="number(stats.queue.groups)"></dd>
                                </div>
                            </dl>
                            <p x-show="stats.queue.late > 0" x-cloak class="mt-3 rounded-lg bg-error-50 px-3 py-2 text-[12.5px] text-error-700 dark:bg-error-500/10 dark:text-error-400" x-text="t.overview.queue.late_hint"></p>
                        </x-driver-check.block>

                        {{-- Today by hour: a bar an hour --}}
                        <x-driver-check.block :title="__('driver_check.sender_bot.overview.hours.title')" :hint="__('driver_check.sender_bot.overview.hours.hint')" :flush="false">
                            <div class="flex h-28 items-end gap-[3px]">
                                <template x-for="h in stats.hours" :key="h.hour">
                                    <div class="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1" :title="String(h.hour).padStart(2, '0') + ':00 · ' + number(h.copies) + (h.failed ? ' · ⚠️ ' + number(h.failed) : '')">
                                        <div class="w-full rounded-t-[3px]" :class="h.failed > 0 && h.copies === 0 ? 'bg-error-400' : 'bg-brand-500'" :style="`height: ${h.copies || h.failed ? Math.min(100, Math.max(4, (h.copies || h.failed) / most(stats.hours, 'copies') * 100)) : 0}%`"></div>
                                    </div>
                                </template>
                            </div>
                            <div class="mt-1 flex gap-[3px] text-[10px] tabular-nums text-gray-400">
                                <template x-for="h in stats.hours" :key="'l' + h.hour">
                                    <span class="min-w-0 flex-1 text-center" x-text="h.hour % 3 === 0 ? h.hour : ''"></span>
                                </template>
                            </div>
                        </x-driver-check.block>
                        @endif

                        <div class="flex flex-col gap-5">
                            @if ($page === 'days')
                            {{-- A line a day --}}
                            <x-driver-check.block :title="__('driver_check.sender_bot.overview.days.title')">
                                <x-driver-check.table min="480px">
                                    <thead>
                                        <tr>
                                            <th>{{ __('driver_check.sender_bot.overview.days.cols.day') }}</th>
                                            <th class="dc-num">{{ __('driver_check.sender_bot.overview.days.cols.posts') }}</th>
                                            <th class="dc-num">{{ __('driver_check.sender_bot.overview.days.cols.posters') }}</th>
                                            <th>{{ __('driver_check.sender_bot.overview.days.cols.copies') }}</th>
                                            <th class="dc-num">{{ __('driver_check.sender_bot.overview.days.cols.failed') }}</th>
                                            <th class="dc-num">{{ __('driver_check.sender_bot.overview.days.cols.leads') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="day in stats.days" :key="day.day">
                                            <tr :data-off="(day.posts === 0 && day.copies === 0) || null">
                                                <td class="whitespace-nowrap tabular-nums text-gray-700 dark:text-gray-200" x-text="dayLabel(day.day)"></td>
                                                <td class="dc-num" x-text="number(day.posts)"></td>
                                                <td class="dc-num" x-text="number(day.posters)"></td>
                                                <td class="min-w-[110px]">
                                                    <div class="flex items-center gap-2">
                                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.07]">
                                                            <div class="h-full rounded-full bg-brand-500" :style="`width: ${bar(day.copies, most(stats.days, 'copies'))}`"></div>
                                                        </div>
                                                        <span class="w-10 text-right text-[12px] tabular-nums text-gray-700 dark:text-gray-200" x-text="number(day.copies)"></span>
                                                    </div>
                                                </td>
                                                <td class="dc-num" :class="day.failed > 0 && 'text-error-600 dark:text-error-400'" x-text="day.failed ? number(day.failed) : '—'"></td>
                                                <td class="dc-num" x-text="day.leads ? number(day.leads) : '—'"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </x-driver-check.table>
                            </x-driver-check.block>
                            @endif

                            @if ($page === 'top')
                            {{-- Who posts the most --}}
                            <x-driver-check.block :title="__('driver_check.sender_bot.overview.top.title')">
                                <p x-show="stats.top.length === 0" class="dc-none">{{ __('driver_check.sender_bot.overview.top.empty') }}</p>
                                <div x-show="stats.top.length > 0">
                                    <x-driver-check.table min="440px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.overview.top.cols.person') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.overview.top.cols.posts') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.overview.top.cols.copies') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.overview.top.cols.leads') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="row in stats.top" :key="row.id">
                                                <tr>
                                                    <td>
                                                        <a :href="personUrl(@js(route('driver-check.sender-bot.posts')), row)" class="dc-main block max-w-[220px] truncate hover:underline" x-text="row.name"></a>
                                                        <span x-show="row.username" class="dc-sub2" x-text="'@' + row.username"></span>
                                                    </td>
                                                    <td class="dc-num" x-text="number(row.posts)"></td>
                                                    <td class="dc-num" x-text="number(row.copies)"></td>
                                                    <td class="dc-num" x-text="row.leads ? number(row.leads) : '—'"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>
                                </div>
                            </x-driver-check.block>
                            @endif
                        </div>

                        @if ($page === 'groups_today')
                        {{-- Each group today, the ones in trouble first --}}
                        <x-driver-check.block :title="__('driver_check.sender_bot.overview.groups.title')" count="number(stats.groups.length)">
                            <x-slot:actions>
                                <a href="{{ route('driver-check.sender-bot.groups') }}" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400">{{ __('driver_check.tree.pages.sender_groups') }} →</a>
                            </x-slot:actions>

                            <p x-show="stats.groups.length === 0" class="dc-none">{{ __('driver_check.sender_bot.overview.groups.empty') }}</p>
                            <div x-show="stats.groups.length > 0">
                                <x-driver-check.table min="760px">
                                    <thead>
                                        <tr>
                                            <th>{{ __('driver_check.sender_bot.overview.groups.cols.group') }}</th>
                                            <th>{{ __('driver_check.sender_bot.overview.groups.cols.state') }}</th>
                                            <th class="dc-num">{{ __('driver_check.sender_bot.overview.groups.cols.today') }}</th>
                                            <th>{{ __('driver_check.sender_bot.overview.groups.cols.last') }}</th>
                                            <th>{{ __('driver_check.sender_bot.overview.groups.cols.error') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="group in stats.groups" :key="group.id">
                                            <tr :data-off="!group.is_active || null">
                                                <td>
                                                    <template x-if="group.link">
                                                        <a :href="group.link" target="_blank" rel="noopener" class="dc-main block max-w-[260px] truncate hover:underline" x-text="group.title"></a>
                                                    </template>
                                                    <span x-show="!group.link" class="dc-main block max-w-[260px] truncate" x-text="group.title"></span>
                                                </td>
                                                <td>
                                                    <span class="dc-tag" :data-tone="groupHealth(group).tone" x-text="groupHealth(group).text"></span>
                                                    <span class="dc-sub2" x-text="groupState(group)"></span>
                                                </td>
                                                <td class="dc-num">
                                                    <span x-text="number(group.today)"></span>
                                                    <span x-show="group.today_failed > 0" class="dc-sub2 text-error-600 dark:text-error-400" x-text="t.posts.failed_copies.replace(':count', group.today_failed)"></span>
                                                </td>
                                                <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="group.last_sent_at ? time(group.last_sent_at) : '—'"></td>
                                                <td class="max-w-[260px] truncate text-[12.5px] text-error-600 dark:text-error-400" :title="group.last_error || ''" x-text="group.last_error || ''"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </x-driver-check.table>
                            </div>
                        </x-driver-check.block>
                        @endif
                    </div>
                </template>
                @endif

                @if ($part === 'broadcast')
                {{-- ===================== A word to everyone let in ===================== --}}
                <x-driver-check.block :title="__('driver_check.sender_bot.overview.broadcast.title')" :flush="false">
                    <form class="flex flex-col gap-3" x-on:submit.prevent="broadcast()">
                        <p class="text-[12.5px] text-gray-500" x-text="t.overview.broadcast.hint.replace(':count', number(counts.approved ?? 0))"></p>
                        <textarea
                            x-model="broadcastText"
                            rows="3"
                            maxlength="3500"
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-[13px] text-gray-900 outline-none focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                            placeholder="{{ __('driver_check.sender_bot.overview.broadcast.placeholder') }}"
                        ></textarea>
                        <div>
                            <x-driver-check.button type="submit" variant="primary" icon="send" ::disabled="busy || !bot.connected || broadcastText.trim() === '' || !counts.approved">{{ __('driver_check.sender_bot.overview.broadcast.send') }}</x-driver-check.button>
                        </div>
                    </form>
                </x-driver-check.block>
                @endif

                @if ($part === 'requests')
                {{-- ===================== Users ===================== --}}
                <div class="dc-toolbar">
                    <div class="dc-toolbar__grow">
                        <x-driver-check.search model="search" :placeholder="__('driver_check.sender_bot.users.search')" />
                    </div>
                    <div class="dc-toolbar__end">
                        <a x-show="botLink" x-cloak :href="botLink" target="_blank" rel="noopener" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="'@' + bot.username"></a>
                    </div>
                </div>

                <x-driver-check.block :title="__('driver_check.sender_bot.users.title')" count="number(rows.length)">
                    <div x-show="!rowsLoaded" class="dc-block__wait">
                        <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                        <div class="dc-skeleton h-3 w-1/2 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                    </div>

                    <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none" x-text="filter === 'pending' && !search ? t.users.empty_pending : t.users.empty"></p>

                    <div x-show="rowsLoaded && rows.length > 0" x-cloak>
                        <x-driver-check.table min="880px">
                            <thead>
                                <tr>
                                    <th>{{ __('driver_check.sender_bot.users.cols.person') }}</th>
                                    <th>{{ __('driver_check.sender_bot.users.cols.status') }}</th>
                                    <th>{{ __('driver_check.sender_bot.users.cols.activity') }}</th>
                                    <th class="dc-num">{{ __('driver_check.sender_bot.users.cols.copies') }}</th>
                                    <th class="dc-num">{{ __('driver_check.sender_bot.users.cols.leads') }}</th>
                                    <th>{{ __('driver_check.sender_bot.users.cols.seen') }}</th>
                                    <th class="dc-acts"></th>
                                </tr>
                            </thead>
                            <template x-for="user in rows" :key="user.id">
                                <tbody>
                                    <tr :data-off="user.status === 'rejected' || user.status === 'blocked' || null">
                                        <td>
                                            <span class="dc-main flex max-w-[260px] items-center gap-1.5">
                                                <span class="truncate" x-text="userName(user)"></span>
                                                <span x-show="user.is_admin" class="dc-tag shrink-0" data-tone="run" x-text="t.users.admin"></span>
                                                <span x-show="user.operator" class="dc-tag shrink-0" data-tone="ok" :title="user.operator" x-text="t.users.ours"></span>
                                            </span>
                                            <span class="dc-sub2 truncate" x-text="userSub(user) + ' · ' + language(user.language)"></span>
                                            <span x-show="user.note" class="dc-sub2 max-w-[260px] truncate text-gray-700 dark:text-gray-200" :title="user.note" x-text="'📝 ' + user.note"></span>
                                        </td>
                                        <td>
                                            <span class="dc-tag" :data-tone="userTone(user)" x-text="t.users.status[user.status]"></span>
                                            <span class="dc-sub2 tabular-nums" x-text="user.decided_at ? t.users.decided.replace(':time', time(user.decided_at)) : (user.requested_at ? time(user.requested_at) : '')"></span>
                                            {{-- A request waiting: whether the admin heard of it --}}
                                            <template x-if="user.status === 'pending' && noticeLine(user)">
                                                <span class="mt-1 flex items-center gap-1.5">
                                                    <span class="dc-tag" :data-tone="noticeLine(user).tone" :title="noticeLine(user).title || ''" x-text="noticeLine(user).text"></span>
                                                    <button x-show="user.notify_error" type="button" class="text-[12px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click="renotify(user)" :disabled="busy">{{ __('driver_check.sender_bot.users.renotify') }}</button>
                                                </span>
                                            </template>
                                        </td>
                                        <td class="whitespace-nowrap">
                                            <a :href="personUrl(@js(route('driver-check.sender-bot.posts')), user)" class="font-medium tabular-nums text-brand-600 hover:underline dark:text-brand-400" :title="t.users.show_posts" x-text="number(user.posts)"></a>
                                            <span class="text-[12px] tabular-nums text-gray-500" x-text="' · ' + t.users.today.replace(':count', user.today_posts)"></span>
                                            <span x-show="user.active_posts + user.paused_posts > 0" class="dc-sub2 tabular-nums" x-text="t.users.running.replace(':active', user.active_posts).replace(':paused', user.paused_posts)"></span>
                                            <span x-show="user.last_post_at" class="dc-sub2 tabular-nums" x-text="user.last_post_at ? '⏱ ' + time(user.last_post_at) : ''"></span>
                                            <span x-show="user.limit_active || user.limit_per_day" class="dc-sub2 tabular-nums font-medium text-gray-700 dark:text-gray-200" x-text="'⚙️ ' + limitsLine(user)"></span>
                                        </td>
                                        <td class="dc-num">
                                            <span x-text="number(user.copies)"></span>
                                            <span x-show="user.copies_today > 0" class="dc-sub2" x-text="t.users.today.replace(':count', number(user.copies_today))"></span>
                                        </td>
                                        <td class="dc-num" x-text="user.leads ? number(user.leads) : '—'"></td>
                                        <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="user.last_seen_at ? time(user.last_seen_at) : t.users.never"></td>
                                        <td class="dc-acts">
                                            <div class="flex justify-end gap-1.5">
                                                <template x-if="user.status === 'pending' || user.status === 'rejected' || user.status === 'new'">
                                                    <x-driver-check.button size="sm" variant="primary" icon="check" x-on:click="decide(user, 'approve')" ::disabled="busy">{{ __('driver_check.sender_bot.users.approve') }}</x-driver-check.button>
                                                </template>
                                                <template x-if="user.status === 'pending' || user.status === 'new'">
                                                    <x-driver-check.button size="icon" x-on:click="decide(user, 'reject')" ::disabled="busy" :title="__('driver_check.sender_bot.users.reject')" :aria-label="__('driver_check.sender_bot.users.reject')"><x-driver-check.icon name="x-circle" class="h-4 w-4" /></x-driver-check.button>
                                                </template>
                                                <x-driver-check.button size="icon" variant="ghost" x-on:click="toggleManage(user)" ::title="t.users.manage" ::aria-label="t.users.manage">
                                                    <x-driver-check.icon name="chevron-down" class="h-4 w-4 transition" ::class="manage === user.id && 'rotate-180'" />
                                                </x-driver-check.button>
                                            </div>
                                        </td>
                                    </tr>

                                    {{-- Managing one person: note, own limits, a message, stop all, block --}}
                                    <tr x-show="manage === user.id" x-cloak>
                                        <td colspan="7" class="!whitespace-normal bg-gray-50/70 dark:bg-white/[0.02]">
                                            <div class="grid gap-5 py-2 lg:grid-cols-3">
                                                <form class="flex flex-col gap-3" x-on:submit.prevent="saveUser(user)">
                                                    <x-driver-check.field :label="__('driver_check.sender_bot.users.note')" :hint="__('driver_check.sender_bot.users.note_hint')">
                                                        <x-driver-check.input maxlength="255" autocomplete="off" x-model="draft.note" />
                                                    </x-driver-check.field>
                                                    <div>
                                                        <p class="text-[12.5px] font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.users.limits') }}</p>
                                                        <p class="mb-2 text-[12px] text-gray-500" x-text="limitsHint()"></p>
                                                        <div class="grid grid-cols-2 gap-3">
                                                            <x-driver-check.field :label="__('driver_check.sender_bot.users.limit_active')">
                                                                <x-driver-check.input type="number" min="1" ::max="data.max.active" x-model="draft.limit_active" />
                                                            </x-driver-check.field>
                                                            <x-driver-check.field :label="__('driver_check.sender_bot.users.limit_per_day')">
                                                                <x-driver-check.input type="number" min="1" ::max="data.max.per_day" x-model="draft.limit_per_day" />
                                                            </x-driver-check.field>
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <x-driver-check.button type="submit" size="sm" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.users.save') }}</x-driver-check.button>
                                                    </div>
                                                </form>

                                                <form class="flex flex-col gap-3" x-on:submit.prevent="messageUser(user)">
                                                    <p class="text-[12.5px] font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.users.message') }}</p>
                                                    <textarea
                                                        x-model="draft.text"
                                                        rows="4"
                                                        maxlength="3500"
                                                        class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-[13px] text-gray-900 outline-none focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                                                        placeholder="{{ __('driver_check.sender_bot.users.message_placeholder') }}"
                                                    ></textarea>
                                                    <div>
                                                        <x-driver-check.button type="submit" size="sm" icon="send" ::disabled="busy || !bot.connected || draft.text.trim() === ''">{{ __('driver_check.sender_bot.users.send') }}</x-driver-check.button>
                                                    </div>
                                                </form>

                                                <div class="flex flex-col items-start gap-2.5 text-[12.5px]">
                                                    <a :href="personUrl(@js(route('driver-check.sender-bot.posts')), user)" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="t.users.show_posts + ' →'"></a>
                                                    <a :href="personUrl(@js(route('driver-check.sender-bot.history')), user)" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="t.users.show_history + ' →'"></a>
                                                    <a :href="personUrl(@js(route('driver-check.sender-bot.chats')), user)" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="t.users.show_chat + ' →'"></a>
                                                    <template x-if="user.username">
                                                        <a :href="'https://t.me/' + user.username" target="_blank" rel="noopener" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="'@' + user.username + ' ↗'"></a>
                                                    </template>
                                                    <div class="mt-1 flex flex-wrap gap-2">
                                                        <x-driver-check.button x-show="user.active_posts + user.paused_posts > 0" size="sm" variant="danger" icon="stop" x-on:click="stopUser(user)" ::disabled="busy">{{ __('driver_check.sender_bot.users.stop_all') }}</x-driver-check.button>
                                                        <template x-if="user.status === 'approved' && !user.is_admin">
                                                            <x-driver-check.button size="sm" variant="ghost" icon="lock" x-on:click="decide(user, 'block')" ::disabled="busy">{{ __('driver_check.sender_bot.users.block') }}</x-driver-check.button>
                                                        </template>
                                                        <template x-if="user.status === 'blocked'">
                                                            <x-driver-check.button size="sm" icon="check" x-on:click="decide(user, 'unblock')" ::disabled="busy">{{ __('driver_check.sender_bot.users.unblock') }}</x-driver-check.button>
                                                        </template>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </template>
                        </x-driver-check.table>
                    </div>
                </x-driver-check.block>
                @endif

                @if ($part === 'posts')
                {{-- ===================== Posts ===================== --}}
                <div class="dc-toolbar">
                    <div class="dc-toolbar__grow">
                        <x-driver-check.search model="search" :placeholder="__('driver_check.sender_bot.posts.search')" />
                    </div>
                    <div class="dc-toolbar__end">
                        <button
                            type="button"
                            class="rounded-full border px-3.5 py-1.5 text-[12.5px] font-medium transition"
                            :class="todayOnly
                                ? 'border-brand-500 bg-brand-500 text-white'
                                : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-200'"
                            :aria-pressed="todayOnly"
                            x-on:click="toggleToday()"
                        >{{ __('driver_check.sender_bot.posts.today') }}</button>
                    </div>
                </div>

                <x-driver-check.block :title="__('driver_check.sender_bot.posts.title')" count="number(rows.length)">
                    <div x-show="!rowsLoaded" class="dc-block__wait">
                        <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                        <div class="dc-skeleton h-3 w-1/2 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                    </div>

                    <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none">{{ __('driver_check.sender_bot.posts.empty') }}</p>

                    <div x-show="rowsLoaded && rows.length > 0" x-cloak>
                        <x-driver-check.table min="1000px">
                            <thead>
                                <tr>
                                    <th class="dc-num">#</th>
                                    <th>{{ __('driver_check.sender_bot.posts.cols.text') }}</th>
                                    <th>{{ __('driver_check.sender_bot.posts.cols.who') }}</th>
                                    <th>{{ __('driver_check.sender_bot.posts.cols.progress') }}</th>
                                    <th>{{ __('driver_check.sender_bot.posts.cols.next') }}</th>
                                    <th class="dc-num">{{ __('driver_check.sender_bot.posts.cols.copies') }}</th>
                                    <th class="dc-num">{{ __('driver_check.sender_bot.posts.cols.leads') }}</th>
                                    <th>{{ __('driver_check.sender_bot.posts.cols.status') }}</th>
                                    <th class="dc-acts"></th>
                                </tr>
                            </thead>
                            <template x-for="post in rows" :key="post.id">
                                <tbody>
                                    <tr :data-off="(post.status !== 'active' && post.status !== 'paused') || null">
                                        <td class="dc-num text-gray-500" x-text="post.id"></td>
                                        <td>
                                            <button type="button" class="dc-main block max-w-[240px] truncate text-left hover:underline" :title="post.text || ''" x-on:click="toggleDetails(post)" x-text="preview(post)"></button>
                                            <span class="dc-sub2">
                                                <span x-text="time(post.created_at)"></span>
                                                <span x-show="post.groups" x-text="' · ' + (post.groups || []).length + ' 👥'"></span>
                                                <span x-show="post.repeat_of_id" x-text="' · ' + t.posts.repeat_of.replace(':id', post.repeat_of_id)"></span>
                                            </span>
                                        </td>
                                        <td>
                                            <template x-if="post.user">
                                                <a :href="personUrl(@js(route('driver-check.sender-bot.posts')), post.user)" class="block max-w-[170px] truncate hover:underline" x-text="post.user.name"></a>
                                            </template>
                                            <template x-if="!post.user && post.relay">
                                                <span class="block max-w-[170px]">
                                                    <a x-show="post.relay.url" :href="post.relay.url" target="_blank" rel="noopener" class="block truncate hover:underline" x-text="post.relay.name || '—'"></a>
                                                    <span x-show="!post.relay.url" class="block truncate" x-text="post.relay.name || '—'"></span>
                                                    <span class="dc-sub2" x-text="post.relay.ref + ' · ' + (post.relay.url ? t.relay.from_channel : t.relay.no_link)"></span>
                                                </span>
                                            </template>
                                            <span x-show="!post.user && !post.relay">—</span>
                                            <span x-show="post.user && post.user.username" class="dc-sub2" x-text="post.user ? '@' + post.user.username : ''"></span>
                                        </td>
                                        <td class="min-w-[140px]">
                                            <div class="flex items-center gap-2">
                                                <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.07]">
                                                    <div class="h-full rounded-full" :class="post.status === 'failed' ? 'bg-error-500' : (post.status === 'paused' ? 'bg-warning-500' : 'bg-brand-500')" :style="`width: ${progress(post)}%`"></div>
                                                </div>
                                                <span class="text-[12px] tabular-nums text-gray-600 dark:text-gray-300" x-text="post.sent_times + ' / ' + post.times"></span>
                                            </div>
                                            <span x-show="post.times > 1" class="dc-sub2 tabular-nums" x-text="'⏱ ' + interval(post.interval_minutes)"></span>
                                        </td>
                                        <td class="tabular-nums text-gray-600 dark:text-gray-300" x-text="post.status === 'active' && post.next_at ? time(post.next_at) : '—'"></td>
                                        <td class="dc-num">
                                            <span x-text="number(post.copies)"></span>
                                            <span x-show="post.failed > 0" class="dc-sub2 text-error-600 dark:text-error-400" :title="post.last_error || ''" x-text="t.posts.failed_copies.replace(':count', post.failed)"></span>
                                        </td>
                                        <td class="dc-num" x-text="post.leads ? number(post.leads) : '—'"></td>
                                        <td>
                                            <span class="dc-tag" :data-tone="postTone(post)" :title="post.last_error || ''" x-text="postStatus(post)"></span>
                                            <span x-show="post.delete_asked_at && !post.copies_deleted_at" class="dc-sub2 text-warning-600" x-text="t.posts.deleting"></span>
                                        </td>
                                        <td class="dc-acts">
                                            <div class="flex justify-end gap-1">
                                                <x-driver-check.button x-show="post.status === 'active'" size="icon" variant="ghost" x-on:click="postAction(post, 'pause')" ::disabled="busy" :title="__('driver_check.sender_bot.posts.actions.pause')" :aria-label="__('driver_check.sender_bot.posts.actions.pause')"><x-driver-check.icon name="clock" class="h-4 w-4" /></x-driver-check.button>
                                                <x-driver-check.button x-show="post.status === 'paused'" size="icon" x-on:click="postAction(post, 'resume')" ::disabled="busy" :title="__('driver_check.sender_bot.posts.actions.resume')" :aria-label="__('driver_check.sender_bot.posts.actions.resume')"><x-driver-check.icon name="play" class="h-4 w-4" /></x-driver-check.button>
                                                <x-driver-check.button x-show="post.status === 'active' || post.status === 'paused'" size="icon" variant="ghost" x-on:click="postAction(post, 'now')" ::disabled="busy" :title="__('driver_check.sender_bot.posts.actions.now')" :aria-label="__('driver_check.sender_bot.posts.actions.now')"><x-driver-check.icon name="send" class="h-4 w-4" /></x-driver-check.button>
                                                <x-driver-check.button x-show="post.status === 'active' || post.status === 'paused'" size="icon" variant="danger" x-on:click="stopPost(post)" ::disabled="busy" :title="__('driver_check.sender_bot.posts.stop')" :aria-label="__('driver_check.sender_bot.posts.stop')"><x-driver-check.icon name="stop" class="h-4 w-4" /></x-driver-check.button>
                                                <x-driver-check.button x-show="post.deletable > 0 && !post.delete_asked_at" size="icon" variant="ghost" x-on:click="postAction(post, 'delete')" ::disabled="busy" :title="__('driver_check.sender_bot.posts.actions.delete')" :aria-label="__('driver_check.sender_bot.posts.actions.delete')">
                                                    <x-driver-check.icon name="trash" class="h-4 w-4" />
                                                </x-driver-check.button>
                                                <x-driver-check.button size="icon" variant="ghost" x-on:click="toggleDetails(post)" ::title="open === post.id ? t.posts.actions.hide : t.posts.actions.details" ::aria-label="open === post.id ? t.posts.actions.hide : t.posts.actions.details">
                                                    <x-driver-check.icon name="chevron-down" class="h-4 w-4 transition" ::class="open === post.id && 'rotate-180'" />
                                                </x-driver-check.button>
                                            </div>
                                        </td>
                                    </tr>

                                    {{-- The post in full: message, groups, rounds group by group, drivers, its history --}}
                                    <tr x-show="open === post.id" x-cloak>
                                        <td colspan="9" class="!whitespace-normal bg-gray-50/70 dark:bg-white/[0.02]">
                                            <p x-show="!details[post.id]" class="py-2 text-[12.5px] text-gray-500">{{ __('driver_check.sender_bot.posts.detail.loading') }}</p>
                                            <template x-if="details[post.id]">
                                                <div class="grid gap-5 py-2 lg:grid-cols-2">
                                                    <div class="flex flex-col gap-4">
                                                        <div>
                                                            <p class="mb-1 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.posts.detail.text') }}</p>
                                                            <p class="whitespace-pre-wrap break-words rounded-xl bg-white px-3.5 py-3 text-[13px] text-gray-800 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-100 dark:ring-gray-800" x-text="details[post.id].text || t.posts.media"></p>
                                                        </div>
                                                        <div>
                                                            <p class="mb-1 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.posts.detail.groups') }}</p>
                                                            <p class="text-[13px] text-gray-700 dark:text-gray-200" x-text="groupsOf(details[post.id])"></p>
                                                        </div>
                                                        <div>
                                                            <p class="mb-1.5 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.posts.detail.rounds') }}</p>
                                                            <p x-show="details[post.id].rounds.length === 0" class="text-[12.5px] text-gray-500">{{ __('driver_check.sender_bot.posts.detail.no_rounds') }}</p>
                                                            <div class="flex flex-col gap-2">
                                                                <template x-for="round in details[post.id].rounds" :key="round.round">
                                                                    <div class="rounded-xl bg-white px-3.5 py-2.5 ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
                                                                        <p class="mb-1 flex items-center justify-between text-[12.5px] font-medium text-gray-800 dark:text-gray-100">
                                                                            <span x-text="t.posts.detail.round.replace(':round', round.round)"></span>
                                                                            <span class="tabular-nums text-gray-500" x-text="time(round.at) + ' · ' + round.ok + '/' + round.sends.length"></span>
                                                                        </p>
                                                                        <ul class="flex flex-col gap-0.5 text-[12.5px]">
                                                                            <template x-for="(send, i) in round.sends" :key="i">
                                                                                <li class="flex items-center gap-2">
                                                                                    <span class="dc-dot shrink-0" :class="send.error ? 'bg-error-500' : (send.deleted_at ? 'bg-gray-400' : 'bg-success-500')"></span>
                                                                                    <span class="min-w-0 truncate text-gray-700 dark:text-gray-200" x-text="send.group"></span>
                                                                                    <a x-show="send.link" :href="send.link" target="_blank" rel="noopener" class="shrink-0 text-brand-600 hover:underline dark:text-brand-400">{{ __('driver_check.sender_bot.posts.detail.open') }} ↗</a>
                                                                                    <span x-show="send.deleted_at" class="shrink-0 text-gray-400" x-text="t.posts.detail.deleted"></span>
                                                                                    <span x-show="send.error" class="min-w-0 truncate text-error-600 dark:text-error-400" :title="send.error" x-text="send.error"></span>
                                                                                </li>
                                                                            </template>
                                                                        </ul>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="flex flex-col gap-4">
                                                        <div x-show="details[post.id].leads.length > 0">
                                                            <p class="mb-1.5 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.posts.detail.leads') }}</p>
                                                            <ul class="flex flex-col gap-1 text-[12.5px]">
                                                                <template x-for="lead in details[post.id].leads" :key="lead.id">
                                                                    <li class="flex flex-wrap items-center gap-2">
                                                                        <span class="font-medium text-gray-800 dark:text-gray-100" x-text="lead.driver.name"></span>
                                                                        <span x-show="lead.driver.phone" class="tabular-nums text-gray-600 dark:text-gray-300" x-text="lead.driver.phone"></span>
                                                                        <span class="dc-tag" :data-tone="leadTone(lead)" x-text="leadStatus(lead)"></span>
                                                                        <span class="text-gray-400" x-text="time(lead.created_at)"></span>
                                                                    </li>
                                                                </template>
                                                            </ul>
                                                        </div>
                                                        <div>
                                                            <p class="mb-1.5 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.posts.detail.events') }}</p>
                                                            <ol class="flex flex-col gap-1.5 border-l border-gray-200 pl-3.5 text-[12.5px] dark:border-gray-800">
                                                                <template x-for="event in details[post.id].events" :key="event.id">
                                                                    <li class="relative">
                                                                        <span class="dc-dot absolute -left-[19px] top-1.5" :class="eventTone(event) === 'bad' ? 'bg-error-500' : (eventTone(event) === 'ok' ? 'bg-success-500' : (eventTone(event) === 'warn' ? 'bg-warning-500' : 'bg-gray-300 dark:bg-gray-600'))"></span>
                                                                        <span class="text-gray-800 dark:text-gray-100" x-text="eventText(event)"></span>
                                                                        <span class="block text-[11.5px] text-gray-400" x-text="time(event.at) + ' · ' + actorName(event)"></span>
                                                                    </li>
                                                                </template>
                                                            </ol>
                                                        </div>
                                                    </div>
                                                </div>
                                            </template>
                                        </td>
                                    </tr>
                                </tbody>
                            </template>
                        </x-driver-check.table>
                    </div>
                </x-driver-check.block>
                @endif

                @if ($part === 'leads')
                {{-- ===================== Drivers ===================== --}}
                <x-driver-check.block :title="__('driver_check.sender_bot.leads.title')" count="number(rows.length)">
                    <div x-show="!rowsLoaded" class="dc-block__wait">
                        <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                    </div>

                    <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none">{{ __('driver_check.sender_bot.leads.empty') }}</p>

                    <div x-show="rowsLoaded && rows.length > 0" x-cloak>
                        <x-driver-check.table min="900px">
                            <thead>
                                <tr>
                                    <th>{{ __('driver_check.sender_bot.leads.cols.driver') }}</th>
                                    <th>{{ __('driver_check.sender_bot.leads.cols.post') }}</th>
                                    <th>{{ __('driver_check.sender_bot.leads.cols.operator') }}</th>
                                    <th>{{ __('driver_check.sender_bot.leads.cols.result') }}</th>
                                    <th>{{ __('driver_check.sender_bot.leads.cols.time') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="lead in rows" :key="lead.id">
                                    <tr>
                                        <td>
                                            <template x-if="driverLink(lead.driver)">
                                                <a :href="driverLink(lead.driver)" target="_blank" rel="noopener" class="dc-main block max-w-[220px] truncate hover:underline" x-text="lead.driver.name"></a>
                                            </template>
                                            <span x-show="!driverLink(lead.driver)" class="dc-main block max-w-[220px] truncate" x-text="lead.driver.name"></span>
                                            <span class="dc-sub2 tabular-nums" x-text="[lead.driver.username ? '@' + lead.driver.username : null, lead.driver.phone, 'ID ' + lead.driver.telegram_id].filter(Boolean).join(' · ')"></span>
                                        </td>
                                        <td>
                                            <template x-if="lead.post">
                                                <span>
                                                    <span class="block max-w-[260px] truncate text-gray-800 dark:text-gray-100" :title="lead.post.text" x-text="'#' + lead.post.id + ' · ' + lead.post.text"></span>
                                                    <span class="dc-sub2" x-text="t.leads.source[lead.source] ?? lead.source"></span>
                                                </span>
                                            </template>
                                            <span x-show="!lead.post" class="text-gray-400">—</span>
                                        </td>
                                        <td>
                                            <template x-if="lead.operator">
                                                <a :href="personUrl(@js(route('driver-check.sender-bot.posts')), lead.operator)" class="block max-w-[180px] truncate hover:underline" x-text="lead.operator.name"></a>
                                            </template>
                                            <span x-show="!lead.operator" class="text-gray-400">—</span>
                                        </td>
                                        <td>
                                            <span class="dc-tag" :data-tone="leadTone(lead)" :title="lead.error || ''" x-text="leadStatus(lead)"></span>
                                        </td>
                                        <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="time(lead.created_at)"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </x-driver-check.table>
                    </div>
                </x-driver-check.block>
                @endif

                @if ($part === 'chats')
                {{-- ===================== Conversations ===================== --}}
                <div class="grid items-start gap-4 lg:grid-cols-[340px_minmax(0,1fr)]">
                    {{-- Everyone who wrote or was written to, the latest first --}}
                    <x-driver-check.surface class="overflow-hidden">
                        <div class="border-b border-gray-100 p-3 dark:border-gray-800">
                            <x-driver-check.input type="search" autocomplete="off" x-model="search" x-on:input.debounce.400ms="load(true)" :placeholder="__('driver_check.sender_bot.chats.search')" />
                        </div>

                        <div x-show="!rowsLoaded" class="p-4">
                            <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                        </div>

                        <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none p-4">{{ __('driver_check.sender_bot.chats.empty') }}</p>

                        <ul x-show="rowsLoaded && rows.length > 0" x-cloak class="max-h-[70vh] divide-y divide-gray-100 overflow-y-auto dark:divide-gray-800">
                            <template x-for="chat in rows" :key="chat.user.id">
                                <li>
                                    <button
                                        type="button"
                                        class="flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-gray-50 dark:hover:bg-white/[0.03]"
                                        :class="chatOpen === chat.user.id && 'bg-brand-25 dark:bg-brand-500/[0.08]'"
                                        x-on:click="openChat(chat.user.id)"
                                    >
                                        <span class="min-w-0 flex-1">
                                            <span class="flex items-center gap-2">
                                                <span class="truncate text-[13px] font-semibold text-gray-900 dark:text-white" x-text="chat.user.name"></span>
                                                <span class="dc-tag shrink-0" :data-tone="userTone(chat.user)" x-text="t.users.status[chat.user.status] ?? chat.user.status"></span>
                                            </span>
                                            <span class="mt-0.5 block truncate text-[12.5px] text-gray-500 dark:text-gray-400" :class="chat.unread > 0 && 'font-semibold text-gray-900 dark:text-white'" x-text="chatPreview(chat.last)"></span>
                                        </span>
                                        <span class="flex shrink-0 flex-col items-end gap-1">
                                            <span class="text-[11px] tabular-nums text-gray-400" x-text="time(chat.last.at)"></span>
                                            <span x-show="chat.unread > 0" class="dc-nav__badge" x-text="chat.unread"></span>
                                        </span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </x-driver-check.surface>

                    {{-- The conversation open: the messages and the answer --}}
                    <x-driver-check.surface class="flex min-h-[420px] flex-col overflow-hidden">
                        <p x-show="!chatOpen" class="dc-none m-auto p-6 text-center">{{ __('driver_check.sender_bot.chats.pick') }}</p>
                        <div x-show="chatOpen && !thread" x-cloak class="p-5">
                            <div class="dc-skeleton h-3 w-1/2 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                        </div>

                        <template x-if="thread">
                            <div class="flex min-h-0 flex-1 flex-col">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-gray-100 px-5 py-3 dark:border-gray-800">
                                    <span class="text-sm font-semibold text-gray-950 dark:text-white" x-text="thread.user.name"></span>
                                    <span class="dc-tag" :data-tone="userTone(thread.user)" x-text="t.users.status[thread.user.status] ?? thread.user.status"></span>
                                    <template x-if="thread.user.username">
                                        <a :href="'https://t.me/' + thread.user.username" target="_blank" rel="noopener" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="'@' + thread.user.username + ' ↗'"></a>
                                    </template>
                                    <span class="text-[12px] tabular-nums text-gray-400" x-text="'ID ' + thread.user.telegram_user_id"></span>
                                </div>

                                {{-- The whole dialog or only the admin's part --}}
                                <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 px-4 py-2 dark:border-gray-800">
                                    <template x-for="key in ['all', 'admin']" :key="key">
                                        <button
                                            type="button"
                                            class="rounded-full px-3 py-1 text-[12px] font-medium transition"
                                            :class="chatFilter === key ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-white/[0.06] dark:text-gray-300'"
                                            x-on:click="chatFilter = key"
                                            x-text="t.chats.filters[key]"
                                        ></button>
                                    </template>
                                </div>

                                <div x-ref="chatScroll" class="flex max-h-[65vh] min-h-[300px] flex-1 flex-col gap-2 overflow-y-auto bg-gray-50 px-4 py-4 dark:bg-white/[0.02]">
                                    <div x-show="thread.more" class="text-center">
                                        <button type="button" class="text-[12px] font-medium text-brand-600 hover:underline disabled:opacity-50 dark:text-brand-400" x-on:click="loadOlder()" :disabled="chatOlder" x-text="'↑ ' + t.chats.older"></button>
                                    </div>
                                    <p x-show="!thread.more" class="text-center text-[11px] text-gray-400">{{ __('driver_check.sender_bot.chats.since') }}</p>
                                    <p x-show="chatMessages().length === 0" class="dc-none m-auto">{{ __('driver_check.sender_bot.chats.no_messages') }}</p>
                                    <template x-for="message in chatMessages()" :key="message.id">
                                        <div class="flex" :class="message.direction === 'out' ? 'justify-end' : 'justify-start'">
                                            {{-- A button the person pressed: a small line, not a bubble --}}
                                            <template x-if="chatWho(message) === 'press'">
                                                <p class="rounded-full border border-dashed border-gray-300 bg-white px-3 py-1 text-[12px] text-gray-600 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-300">
                                                    <span x-text="'👆 ' + t.chats.pressed + ': '"></span><span class="font-semibold" x-text="message.text ? '«' + message.text + '»' : '…'"></span>
                                                    <span class="ml-1 text-[10.5px] tabular-nums text-gray-400" x-text="time(message.at)"></span>
                                                </p>
                                            </template>

                                            <template x-if="chatWho(message) !== 'press'">
                                                <div
                                                    class="max-w-[85%] rounded-2xl px-3.5 py-2 text-[13px] leading-snug shadow-sm sm:max-w-[70%]"
                                                    :class="{
                                                        person: 'rounded-bl-md border border-gray-200 bg-white text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100',
                                                        bot: 'rounded-br-md border border-gray-200 bg-gray-100 text-gray-800 dark:border-gray-700 dark:bg-white/[0.06] dark:text-gray-200',
                                                        admin: 'rounded-br-md bg-brand-500 text-white',
                                                    }[chatWho(message)] + (chatWho(message) === 'person' && message.to_admin ? ' ring-2 ring-amber-400' : '')"
                                                >
                                                    <p x-show="chatWho(message) === 'bot'" class="text-[11px] font-semibold text-gray-500 dark:text-gray-400" x-text="'🤖 ' + t.chats.bot"></p>
                                                    <p x-show="chatWho(message) === 'admin'" class="text-[11px] font-semibold opacity-80" x-text="t.chats.you"></p>
                                                    <p x-show="chatWho(message) === 'person' && message.to_admin" class="text-[11px] font-semibold text-amber-600 dark:text-amber-400" x-text="'✉️ ' + t.chats.to_admin"></p>
                                                    <p x-show="chatKind(message.kind)" class="text-[11.5px] font-medium opacity-80" x-text="chatKind(message.kind)"></p>
                                                    <p x-show="message.text" class="whitespace-pre-wrap break-words" x-text="message.text"></p>
                                                    {{-- The buttons the bot gave under it --}}
                                                    <div x-show="message.buttons && message.buttons.length" class="mt-1.5 flex flex-col gap-1">
                                                        <template x-for="(line, i) in (message.buttons || [])" :key="i">
                                                            <div class="flex flex-wrap gap-1">
                                                                <template x-for="(label, j) in line" :key="j">
                                                                    <span class="flex-1 rounded-md border border-gray-300 bg-white px-2 py-0.5 text-center text-[11.5px] text-gray-700 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200" x-text="label"></span>
                                                                </template>
                                                            </div>
                                                        </template>
                                                    </div>
                                                    <p class="mt-1 text-right text-[10.5px] tabular-nums opacity-70" x-text="chatMeta(message)"></p>
                                                    <p x-show="message.error" class="mt-0.5 text-[11px] font-semibold" x-text="'⚠ ' + t.chats.not_delivered + ': ' + message.error"></p>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>

                                <form class="flex items-end gap-2 border-t border-gray-100 p-3 dark:border-gray-800" x-on:submit.prevent="sendChat()">
                                    <textarea
                                        x-model="chatText"
                                        rows="2"
                                        maxlength="3500"
                                        class="min-h-[44px] flex-1 resize-y rounded-xl border border-gray-300 bg-white px-3 py-2 text-[13px] text-gray-900 outline-none focus:border-brand-400 focus:ring-2 focus:ring-brand-500/20 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                                        :placeholder="t.chats.placeholder"
                                        x-on:keydown.ctrl.enter.prevent="sendChat()"
                                        x-on:keydown.meta.enter.prevent="sendChat()"
                                    ></textarea>
                                    <x-driver-check.button type="submit" icon="send" ::disabled="busy || !bot.connected || chatText.trim() === ''">{{ __('driver_check.sender_bot.chats.send') }}</x-driver-check.button>
                                </form>
                                <p class="px-4 pb-3 text-[11.5px] text-gray-400">{{ __('driver_check.sender_bot.chats.hint') }}</p>
                            </div>
                        </template>
                    </x-driver-check.surface>
                </div>
                @endif

                @if ($part === 'links' && $page !== 'ips')
                {{-- ===================== Link visits ===================== --}}
                {{-- The filters: the period, whose visits; the rest behind "Filters" (the owner, 12-04: not all at once). --}}
                <x-driver-check.surface class="flex flex-col gap-3 p-3">
                    <div class="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between">
                        <x-driver-check.chips items="linkPeriods()" selected="links.period" action="setLinkPeriod" />
                        <p class="text-[12.5px] tabular-nums text-gray-500" x-show="extra.from" x-text="rangeLabel()"></p>
                    </div>

                    {{-- Whose visits (the owner, 12-04): everybody unless asked. --}}
                    <div class="flex flex-wrap items-center gap-2.5">
                        <x-driver-check.chips items="linkWho()" selected="links.who" action="setLinkWho" />
                        <p class="text-[12px] text-gray-500" x-show="oursHidden()" x-text="oursHidden()"></p>
                        <button type="button" x-on:click="linkMore = !linkMore" class="ml-auto inline-flex items-center gap-1.5 text-[12.5px] font-medium text-gray-500 hover:text-gray-900 dark:hover:text-white">
                            <x-driver-check.icon name="filter" class="h-3.5 w-3.5" />
                            <span>{{ __('driver_check.sender_bot.links.filters.more') }}</span>
                            <span x-show="linkMoreCount() > 0" class="rounded-full bg-brand-500 px-1.5 text-[11px] text-white" x-text="linkMoreCount()"></span>
                        </button>
                    </div>

                    <div x-show="links.period === 'custom'" x-cloak class="grid grid-cols-2 gap-2 sm:max-w-md">
                        <x-driver-check.input type="date" x-model="links.from" x-on:change="applyLinks()" :aria-label="__('driver_check.sender_bot.links.filters.from')" />
                        <x-driver-check.input type="date" x-model="links.to" x-on:change="applyLinks()" :aria-label="__('driver_check.sender_bot.links.filters.to')" />
                    </div>

                    <div x-show="linkMore" x-cloak class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                        <x-driver-check.field :label="__('driver_check.sender_bot.links.filters.group')">
                            <x-driver-check.select x-on:change="setLinkFilter('group', $event.target.value)">
                                <option value="" :selected="links.group === ''">{{ __('driver_check.sender_bot.links.filters.all_groups') }}</option>
                                <template x-for="g in extra.options?.groups ?? []" :key="g.id">
                                    <option :value="g.id" :selected="String(links.group) === String(g.id)" x-text="g.title"></option>
                                </template>
                            </x-driver-check.select>
                        </x-driver-check.field>

                        <x-driver-check.field :label="__('driver_check.sender_bot.links.filters.link')">
                            <x-driver-check.select x-on:change="setLinkFilter('name', $event.target.value)">
                                <option value="" :selected="links.name === ''">{{ __('driver_check.sender_bot.links.filters.all_links') }}</option>
                                <template x-for="l in extra.options?.links ?? []" :key="l.name + l.kind">
                                    <option :value="l.name" :selected="links.name === l.name" x-text="'@' + l.name + ' · ' + linkKind(l.kind)"></option>
                                </template>
                            </x-driver-check.select>
                        </x-driver-check.field>

                        <x-driver-check.field :label="__('driver_check.sender_bot.links.filters.kind')">
                            <x-driver-check.select x-on:change="setLinkFilter('kind', $event.target.value)">
                                <option value="" :selected="links.kind === ''">{{ __('driver_check.sender_bot.links.filters.all_kinds') }}</option>
                                @foreach (__('driver_check.sender_bot.links.kinds') as $kindKey => $kindLabel)
                                    <option value="{{ $kindKey }}" :selected="links.kind === '{{ $kindKey }}'">{{ $kindLabel }}</option>
                                @endforeach
                            </x-driver-check.select>
                        </x-driver-check.field>

                        <x-driver-check.field :label="__('driver_check.sender_bot.links.filters.device')">
                            <x-driver-check.select x-on:change="setLinkFilter('device', $event.target.value)">
                                <option value="" :selected="links.device === ''">{{ __('driver_check.sender_bot.links.filters.all_devices') }}</option>
                                @foreach (__('driver_check.sender_bot.links.devices') as $deviceKey => $deviceLabel)
                                    <option value="{{ $deviceKey }}" :selected="links.device === '{{ $deviceKey }}'">{{ $deviceLabel }}</option>
                                @endforeach
                            </x-driver-check.select>
                        </x-driver-check.field>
                    </div>

                    {{-- The filters chosen by a click in the tables, and the reset. --}}
                    <div x-show="linkActive().length > 0" x-cloak class="flex flex-wrap items-center gap-2">
                        <template x-for="chip in linkActive()" :key="chip.key">
                            <button type="button" x-on:click="setLinkFilter(chip.key, '')"
                                class="inline-flex max-w-full items-center gap-1.5 rounded-full border border-brand-200 bg-brand-50 px-3 py-1 text-[12.5px] font-medium text-brand-700 transition hover:border-brand-300 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-300">
                                <span class="truncate" x-text="chip.label"></span>
                                <span aria-hidden="true" class="text-[14px] leading-none">×</span>
                            </button>
                        </template>
                        <button type="button" x-on:click="resetLinks()" class="text-[12.5px] font-medium text-gray-500 underline-offset-2 hover:text-gray-900 hover:underline dark:hover:text-white">{{ __('driver_check.sender_bot.links.filters.reset') }}</button>
                    </div>
                </x-driver-check.surface>

                <div x-show="!rowsLoaded" class="dc-skeleton h-24 rounded-xl bg-gray-100 dark:bg-white/[0.06]"></div>

                <template x-if="rowsLoaded && extra.totals">
                    <div class="flex flex-col gap-5">
                        @if ($page === 'links')
                        {{-- The funnel: opened the page, went on to Telegram, how many people. --}}
                        <div class="dc-stats">
                            <div class="dc-stat">
                                <p class="dc-stat__label">{{ __('driver_check.sender_bot.links.tiles.opens') }}</p>
                                <p class="dc-stat__value" x-text="number(extra.totals.opens)"></p>
                            </div>
                            <div class="dc-stat">
                                <p class="dc-stat__label">{{ __('driver_check.sender_bot.links.tiles.gone') }}</p>
                                <p class="dc-stat__value" x-text="number(extra.totals.gone)"></p>
                                <p class="mt-0.5 text-[11.5px] text-gray-500" x-text="goneNote(extra.totals)"></p>
                            </div>
                            <div class="dc-stat">
                                <p class="dc-stat__label">{{ __('driver_check.sender_bot.links.tiles.people') }}</p>
                                <p class="dc-stat__value" x-text="number(extra.totals.people)"></p>
                                <p class="mt-0.5 text-[11.5px] text-gray-500" x-text="t.links.notes.new.replace(':n', number(extra.totals.new))"></p>
                            </div>
                            <div class="dc-stat">
                                <p class="dc-stat__label">{{ __('driver_check.sender_bot.links.tiles.posts') }}</p>
                                <p class="dc-stat__value" x-text="number(extra.totals.posts)"></p>
                            </div>
                            <div class="dc-stat">
                                <p class="dc-stat__label">{{ __('driver_check.sender_bot.links.tiles.groups') }}</p>
                                <p class="dc-stat__value" x-text="number(extra.totals.groups)"></p>
                            </div>
                        </div>
                        @endif

                        <p x-show="extra.totals.opens === 0 && extra.totals.gone === 0" class="dc-none">{{ __('driver_check.sender_bot.links.empty') }}</p>

                        <div x-show="extra.totals.opens > 0 || extra.totals.gone > 0" class="flex flex-col gap-5">
                            @if ($page !== 'links_people')
                            {{-- One table a page (the owner, 12-04): by post, group, link, day and hour, device. A row opens its people. --}}
                            <x-driver-check.surface class="overflow-hidden">
                                @if ($page === 'links')
                                {{-- By post --}}
                                <div>
                                    <p x-show="!extra.posts.length" class="dc-none px-4 py-4">{{ __('driver_check.sender_bot.links.by_post_hint') }}</p>
                                    <div x-show="extra.posts.length">
                                        <x-driver-check.table min="640px">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('driver_check.sender_bot.links.cols.post') }}</th>
                                                    @include('pages.driver-check.partials.sender-bot-link-heads')
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="row in linkSorted(extra.posts)" :key="row.post.id">
                                                    <tr class="cursor-pointer" x-on:click="drill('post', row.post.id)">
                                                        <td class="!whitespace-normal">
                                                            <span class="block font-medium text-gray-900 dark:text-gray-100" x-text="postLabel(row.post)"></span>
                                                            <span class="dc-sub2 max-w-[360px] truncate" x-text="row.post.text"></span>
                                                        </td>
                                                        @include('pages.driver-check.partials.sender-bot-link-cells')
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </x-driver-check.table>
                                    </div>
                                </div>
                                @endif

                                @if ($page === 'links_groups')
                                {{-- By group --}}
                                <div>
                                    <p x-show="!extra.groups.length" class="dc-none px-4 py-4">—</p>
                                    <div x-show="extra.groups.length">
                                        <x-driver-check.table min="600px">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('driver_check.sender_bot.links.cols.group') }}</th>
                                                    @include('pages.driver-check.partials.sender-bot-link-heads')
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="row in linkSorted(extra.groups)" :key="row.group.id">
                                                    <tr class="cursor-pointer" x-on:click="drill('group', row.group.id)">
                                                        <td><span class="block max-w-[280px] truncate font-medium text-gray-900 dark:text-gray-100" x-text="row.group.title"></span></td>
                                                        @include('pages.driver-check.partials.sender-bot-link-cells')
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </x-driver-check.table>
                                    </div>
                                </div>
                                @endif

                                @if ($page === 'links_names')
                                {{-- By link --}}
                                <div>
                                    <x-driver-check.table min="600px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.links.cols.link') }}</th>
                                                @include('pages.driver-check.partials.sender-bot-link-heads')
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="row in linkSorted(extra.links)" :key="row.name + row.kind">
                                                <tr class="cursor-pointer" x-on:click="drill('name', row.name)">
                                                    <td>
                                                        <span class="flex items-center gap-1.5">
                                                            <span class="block max-w-[220px] truncate font-medium text-gray-900 dark:text-gray-100" x-text="'@' + row.name"></span>
                                                            <a :href="'https://t.me/' + row.name" target="_blank" rel="noopener" x-on:click.stop class="text-gray-400 hover:text-brand-500" title="t.me">↗</a>
                                                        </span>
                                                        <span class="dc-sub2" x-text="linkKind(row.kind)"></span>
                                                    </td>
                                                    @include('pages.driver-check.partials.sender-bot-link-cells')
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>
                                </div>
                                @endif

                                @if ($page === 'links_time')
                                {{-- By day --}}
                                <p class="border-b border-gray-100 px-4 py-2.5 text-[13px] font-semibold text-gray-900 dark:border-gray-800 dark:text-white">{{ __('driver_check.sender_bot.links.tabs.days') }}</p>
                                <div>
                                    <x-driver-check.table min="560px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.links.cols.day') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.opens') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.links.cols.gone') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.links.cols.people') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="day in extra.days" :key="day.day">
                                                <tr class="cursor-pointer" :data-off="(day.opens === 0 && day.gone === 0) || null" x-on:click="drillDay(day.day)">
                                                    <td class="whitespace-nowrap tabular-nums text-gray-700 dark:text-gray-200" x-text="dayLabel(day.day)"></td>
                                                    @include('pages.driver-check.partials.sender-bot-link-bar', ['rows' => 'extra.days', 'row' => 'day'])
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>
                                </div>

                                {{-- By hour --}}
                                <p class="border-y border-gray-100 px-4 py-2.5 text-[13px] font-semibold text-gray-900 dark:border-gray-800 dark:text-white">{{ __('driver_check.sender_bot.links.tabs.hours') }}</p>
                                <div>
                                    <x-driver-check.table min="560px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.links.cols.hour') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.opens') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.links.cols.gone') }}</th>
                                                <th class="dc-num">{{ __('driver_check.sender_bot.links.cols.people') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="hour in extra.hours" :key="hour.hour">
                                                <tr :data-off="(hour.opens === 0 && hour.gone === 0) || null">
                                                    <td class="whitespace-nowrap tabular-nums text-gray-700 dark:text-gray-200" x-text="hourLabel(hour.hour)"></td>
                                                    @include('pages.driver-check.partials.sender-bot-link-bar', ['rows' => 'extra.hours', 'row' => 'hour'])
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>
                                </div>
                                @endif

                                @if ($page === 'links_devices')
                                {{-- By device --}}
                                <div>
                                    <x-driver-check.table min="560px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.links.cols.device') }}</th>
                                                @include('pages.driver-check.partials.sender-bot-link-heads')
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="row in linkSorted(extra.devices)" :key="row.device + row.telegram">
                                                <tr class="cursor-pointer" x-on:click="drill('device', row.device)">
                                                    <td>
                                                        <span class="block font-medium text-gray-900 dark:text-gray-100" x-text="t.links.devices[row.device] ?? row.device"></span>
                                                        <span class="dc-sub2" x-text="row.telegram ? t.links.in_telegram : t.links.in_browser"></span>
                                                    </td>
                                                    @include('pages.driver-check.partials.sender-bot-link-cells')
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>
                                </div>
                                @endif
                            </x-driver-check.surface>
                            @endif

                            @if ($page === 'links_people')
                            {{-- Every visit, the newest first, a page at a time --}}
                            <x-driver-check.block :title="__('driver_check.sender_bot.links.recent')" :hint="__('driver_check.sender_bot.links.recent_hint', ['n' => \App\Application\Telegram\Services\SenderBotLinkClicks::LIST_SIZE])" count="number(rows.length)">
                                <x-slot:actions>
                                    <x-driver-check.chips items="linkSteps()" selected="(links.step || 'all')" action="setLinkStep" />
                                </x-slot:actions>

                                <p x-show="!rows.length" class="dc-none px-4 py-4">—</p>
                                <div x-show="rows.length">
                                    <x-driver-check.table min="900px">
                                        <thead>
                                            <tr>
                                                <th>{{ __('driver_check.sender_bot.links.cols.time') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.link') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.step') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.post') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.group') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.device') }}</th>
                                                <th>{{ __('driver_check.sender_bot.links.cols.person') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="click in rows" :key="click.id">
                                                <tr>
                                                    <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="time(click.at)"></td>
                                                    <td>
                                                        <button type="button" class="block max-w-[180px] truncate text-left text-gray-900 hover:underline dark:text-gray-100" x-on:click="setLinkFilter('name', click.name)" x-text="'@' + click.name"></button>
                                                        <span class="dc-sub2" x-text="linkKind(click.kind)"></span>
                                                    </td>
                                                    <td><span class="dc-tag" :data-tone="click.step === 'go' || click.step === 'auto' ? 'ok' : undefined" x-text="t.links.steps[click.step] ?? click.step"></span></td>
                                                    <td class="!whitespace-normal">
                                                        <button type="button" x-show="click.post" class="block max-w-[260px] truncate text-left hover:underline" x-on:click="click.post && setLinkFilter('post', click.post.id)" x-text="click.post ? postLabel(click.post) : ''"></button>
                                                        <span x-show="!click.post" class="text-gray-400">—</span>
                                                    </td>
                                                    <td>
                                                        <button type="button" x-show="click.group" class="block max-w-[180px] truncate text-left hover:underline" x-on:click="click.group && setLinkFilter('group', click.group.id)" x-text="click.group?.title ?? ''"></button>
                                                        <span x-show="!click.group" class="text-gray-400">—</span>
                                                    </td>
                                                    <td class="whitespace-nowrap text-gray-600 dark:text-gray-300">
                                                        <span class="block" x-text="click.device"></span>
                                                        <span x-show="click.ip" class="dc-sub2 font-mono" :class="click.our_ip && '!text-emerald-600 font-semibold dark:!text-emerald-400'" :title="click.our_ip ? t.links.ours.our_ip : null" x-text="click.ip"></span>
                                                    </td>
                                                    <td>
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            <button type="button" class="rounded bg-gray-100 px-1.5 py-0.5 font-mono text-[11.5px] text-gray-600 hover:bg-brand-50 hover:text-brand-700 dark:bg-white/[0.07] dark:text-gray-300" :title="t.links.person_hint" x-on:click="setLinkFilter('visitor', click.visitor)" x-text="click.visitor.slice(0, 6)"></button>
                                                            <span x-show="click.mark" class="dc-tag" :data-tone="click.mark?.ours ? 'ok' : undefined" x-text="markLabel(click.mark)"></span>
                                                        </div>
                                                    </td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </x-driver-check.table>

                                    <div x-show="more" class="border-t border-gray-100 px-4 py-3 text-center dark:border-gray-800">
                                        <x-driver-check.button size="sm" x-on:click="loadMore()" ::disabled="busy">{{ __('driver_check.sender_bot.links.more') }}</x-driver-check.button>
                                    </div>
                                </div>
                            </x-driver-check.block>
                            @endif
                        </div>
                    </div>
                </template>
                @endif

                @if ($page === 'ips')
                {{-- ===================== Our addresses ===================== --}}
                <x-driver-check.surface class="flex flex-col gap-3 p-4">
                    <x-driver-check.field :label="__('driver_check.sender_bot.links.ours.ips_label')">
                        <x-driver-check.input type="text" x-model="ipsDraft" x-on:keydown.enter.prevent="saveIps()" placeholder="93.188.81.10, 93.188.81.0/24" />
                    </x-driver-check.field>
                    <p class="text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.links.ours.ips_hint') }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-driver-check.button size="sm" variant="primary" x-on:click="saveIps()" ::disabled="busy">{{ __('driver_check.sender_bot.links.ours.save') }}</x-driver-check.button>
                        <button type="button" x-show="extra.my_ip" x-on:click="addMyIp()" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400"
                            x-text="t.links.ours.add_mine.replace(':ip', extra.my_ip ?? '')"></button>
                    </div>
                </x-driver-check.surface>
                @endif

                @if ($part === 'history')
                {{-- ===================== History ===================== --}}
                <div class="flex flex-wrap gap-2">
                    <template x-for="chip in historyFilters()" :key="chip.value">
                        <button
                            type="button"
                            class="rounded-full border px-3.5 py-1.5 text-[12.5px] font-medium transition"
                            :class="filter === chip.value
                                ? 'border-brand-500 bg-brand-500 text-white'
                                : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-200'"
                            x-on:click="setFilter(chip.value)"
                            x-text="chip.label"
                        ></button>
                    </template>
                </div>

                <x-driver-check.block :title="__('driver_check.sender_bot.history.title')" count="number(rows.length)">
                    <div x-show="!rowsLoaded" class="dc-block__wait">
                        <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                        <div class="dc-skeleton h-3 w-1/2 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                    </div>

                    <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none">{{ __('driver_check.sender_bot.history.empty') }}</p>

                    <div x-show="rowsLoaded && rows.length > 0" x-cloak>
                        <x-driver-check.table min="820px">
                            <thead>
                                <tr>
                                    <th>{{ __('driver_check.sender_bot.history.cols.time') }}</th>
                                    <th>{{ __('driver_check.sender_bot.history.cols.event') }}</th>
                                    <th>{{ __('driver_check.sender_bot.history.cols.person') }}</th>
                                    <th>{{ __('driver_check.sender_bot.history.cols.who') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="event in rows" :key="event.id">
                                    <tr>
                                        <td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="time(event.at)"></td>
                                        <td class="!whitespace-normal">
                                            <span class="flex items-start gap-2">
                                                <span class="dc-dot mt-1.5 shrink-0" :class="eventTone(event) === 'bad' ? 'bg-error-500' : (eventTone(event) === 'ok' ? 'bg-success-500' : (eventTone(event) === 'warn' ? 'bg-warning-500' : (eventTone(event) === 'run' ? 'bg-brand-500' : 'bg-gray-300 dark:bg-gray-600')))"></span>
                                                <span>
                                                    <span class="text-gray-900 dark:text-gray-100" x-text="eventText(event)"></span>
                                                    <span x-show="event.post" class="dc-sub2 max-w-[420px] truncate" x-text="event.post ? '#' + event.post.id + ' · ' + event.post.text : ''"></span>
                                                </span>
                                            </span>
                                        </td>
                                        <td>
                                            <template x-if="event.user">
                                                <a :href="personUrl(@js(route('driver-check.sender-bot.history')), event.user)" class="block max-w-[180px] truncate hover:underline" x-text="event.user.name"></a>
                                            </template>
                                            <span x-show="!event.user" class="text-gray-400">—</span>
                                        </td>
                                        <td><span class="dc-tag" :data-tone="event.actor === 'admin' ? 'run' : undefined" x-text="actorName(event)"></span></td>
                                    </tr>
                                </template>
                            </tbody>
                        </x-driver-check.table>

                        <div x-show="more" class="border-t border-gray-100 px-4 py-3 text-center dark:border-gray-800">
                            <x-driver-check.button size="sm" x-on:click="loadMore()" ::disabled="busy">{{ __('driver_check.sender_bot.history.more') }}</x-driver-check.button>
                        </div>
                    </div>
                </x-driver-check.block>
                @endif

                @if ($part === 'groups')
                {{-- ===================== Groups ===================== --}}
                {{-- Adding a group: behind "Add a group", open by itself while there is none --}}
                <x-driver-check.surface x-show="addingGroup || (rowsLoaded && rows.length === 0)" x-cloak class="overflow-hidden">
                    <form class="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]" x-on:submit.prevent="addGroup()">
                        <div class="flex flex-col gap-2 text-[12.5px] leading-snug text-gray-600 dark:text-gray-300">
                            <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.groups.add_title') }}</p>
                            <ol class="flex list-decimal flex-col gap-1 pl-5">
                                @foreach (__('driver_check.sender_bot.groups.add_steps') as $step)
                                    <li>{{ $step }}</li>
                                @endforeach
                            </ol>
                        </div>
                        <div class="flex flex-col gap-2">
                            <x-driver-check.field :label="__('driver_check.sender_bot.groups.input')" :hint="__('driver_check.sender_bot.groups.input_hint')">
                                <x-driver-check.input autocomplete="off" spellcheck="false" x-model="groupInput" placeholder="@group_name / https://t.me/group / -1001234567890" />
                            </x-driver-check.field>
                            <div>
                                <x-driver-check.button type="submit" variant="primary" icon="plus" ::disabled="busy || !bot.connected || groupInput.trim() === ''">
                                    {{ __('driver_check.sender_bot.groups.add') }}
                                </x-driver-check.button>
                            </div>
                        </div>
                    </form>
                </x-driver-check.surface>

                <x-driver-check.block :title="__('driver_check.sender_bot.groups.title')" count="number(rows.length)">
                    <x-slot:actions>
                        <span class="hidden text-[12px] text-gray-500 sm:inline" x-text="t.groups.on_line.replace(':on', counts.groups_on ?? 0).replace(':all', counts.groups ?? 0)"></span>
                        <x-driver-check.button size="sm" icon="plus" x-on:click="addingGroup = !addingGroup">{{ __('driver_check.sender_bot.groups.add') }}</x-driver-check.button>
                        <x-driver-check.button size="sm" icon="sync" x-on:click="checkGroups()" ::disabled="busy || !bot.connected">{{ __('driver_check.sender_bot.groups.check') }}</x-driver-check.button>
                    </x-slot:actions>

                    <div x-show="!rowsLoaded" class="dc-block__wait">
                        <div class="dc-skeleton h-3 w-3/4 rounded bg-gray-100 dark:bg-white/[0.06]"></div>
                    </div>

                    <p x-show="rowsLoaded && rows.some((g) => !g.link)" x-cloak class="border-b border-gray-100 px-4 py-2.5 text-[12px] text-gray-500 dark:border-gray-800">{{ __('driver_check.sender_bot.groups.link_hint') }}</p>

                    <p x-show="rowsLoaded && rows.length === 0" x-cloak class="dc-none">{{ __('driver_check.sender_bot.groups.empty') }}</p>

                    <div x-show="rowsLoaded && rows.length > 0" x-cloak>
                        <x-driver-check.table min="860px">
                            <thead>
                                <tr>
                                    <th>{{ __('driver_check.sender_bot.groups.cols.group') }}</th>
                                    <th>{{ __('driver_check.sender_bot.groups.cols.bot') }}</th>
                                    <th>{{ __('driver_check.sender_bot.groups.cols.sending') }}</th>
                                    <th>{{ __('driver_check.sender_bot.groups.cols.link') }}</th>
                                    <th>{{ __('driver_check.sender_bot.groups.cols.last') }}</th>
                                    <th class="dc-num">{{ __('driver_check.sender_bot.groups.cols.copies') }}</th>
                                    <th class="dc-acts"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="group in rows" :key="group.id">
                                    <tr :data-off="!group.is_active || null">
                                        <td>
                                            <template x-if="groupLink(group)">
                                                <a :href="groupLink(group)" target="_blank" rel="noopener" class="dc-main block max-w-[280px] truncate hover:underline" x-text="group.title"></a>
                                            </template>
                                            <span x-show="!groupLink(group)" class="dc-main block max-w-[280px] truncate" x-text="group.title"></span>
                                            <span class="dc-sub2 tabular-nums" x-text="group.chat_id"></span>
                                        </td>
                                        <td>
                                            <span class="dc-tag" :data-tone="groupTone(group)" x-text="groupState(group)"></span>
                                            <span x-show="group.last_error" class="dc-sub2 max-w-[220px] truncate text-error-600 dark:text-error-400" :title="group.last_error" x-text="group.last_error"></span>
                                        </td>
                                        <td>
                                            <label class="flex w-fit cursor-pointer items-center gap-2 text-[12.5px] text-gray-700 dark:text-gray-200">
                                                <span class="relative inline-flex h-6 w-10 items-center">
                                                    <input type="checkbox" class="peer sr-only" :checked="group.is_active" :disabled="busy" x-on:change="toggleGroup(group)">
                                                    <span class="{{ $toggleTrack }}"></span>
                                                    <span class="{{ $toggleKnob }}"></span>
                                                </span>
                                                <span x-text="group.is_active ? t.groups.on : t.groups.off"></span>
                                            </label>
                                        </td>
                                        <td>
                                            <div class="flex items-center gap-2">
                                                <template x-if="group.link">
                                                    <a :href="group.link" target="_blank" rel="noopener" class="block max-w-[200px] truncate text-[12.5px] text-brand-600 hover:underline dark:text-brand-400" x-text="group.link.replace('https://', '')"></a>
                                                </template>
                                                <span x-show="!group.link" class="text-[12.5px] text-warning-600 dark:text-warning-400" x-text="t.groups.no_link"></span>
                                                <button x-show="!group.username" type="button" class="shrink-0 text-[12px] font-medium text-gray-500 hover:text-brand-600 hover:underline" x-on:click="setLink(group)" :disabled="busy" x-text="t.groups.set_link"></button>
                                            </div>
                                        </td>
                                        <td class="tabular-nums text-gray-600 dark:text-gray-300" x-text="group.last_sent_at ? time(group.last_sent_at) : '—'"></td>
                                        <td class="dc-num">
                                            <span x-text="number(group.copies)"></span>
                                            <span x-show="group.failed > 0" class="dc-sub2 text-error-600 dark:text-error-400" x-text="t.posts.failed_copies.replace(':count', group.failed)"></span>
                                        </td>
                                        <td class="dc-acts">
                                            <x-driver-check.button size="icon" variant="ghost" x-on:click="removeGroup(group)" ::disabled="busy" :title="__('driver_check.sender_bot.groups.remove')" :aria-label="__('driver_check.sender_bot.groups.remove')">
                                                <x-driver-check.icon name="trash" class="h-4 w-4" />
                                            </x-driver-check.button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </x-driver-check.table>
                    </div>
                </x-driver-check.block>
                @endif

                @if ($part === 'settings')
                {{-- ===================== Settings ===================== --}}

                @if ($page === 'settings')
                {{-- The bot: who it is, whether it answers, the switch, the link to share --}}
                <x-driver-check.surface class="overflow-hidden">
                    <div class="flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex min-w-0 items-center gap-4">
                            <span class="relative flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-400">
                                <x-driver-check.icon name="message" class="h-7 w-7" />
                                <span class="absolute -bottom-0.5 -right-0.5 h-3.5 w-3.5 rounded-full ring-2 ring-white dark:ring-gray-900" :class="state().tone"></span>
                            </span>
                            <div class="min-w-0">
                                <template x-if="bot.connected">
                                    <a class="block truncate text-lg font-semibold text-gray-950 hover:underline dark:text-white" :href="botLink" target="_blank" rel="noopener" x-text="'@' + bot.username"></a>
                                </template>
                                <p x-show="!bot.connected" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.bot.not_connected') }}</p>
                                <p x-show="bot.connected && bot.name" x-cloak class="truncate text-[13px] text-gray-500" x-text="bot.name"></p>
                                <p class="mt-1 flex items-center gap-1.5 text-[12.5px] text-gray-500">
                                    <span class="dc-dot shrink-0" :class="state().tone"></span>
                                    <span x-text="state().text"></span>
                                </p>
                            </div>
                        </div>

                        <div x-show="bot.connected" x-cloak class="flex flex-wrap items-center gap-2 sm:justify-end">
                            <label class="mr-1 flex cursor-pointer items-center gap-2 text-[13px] font-medium text-gray-700 dark:text-gray-200">
                                <span x-text="bot.enabled ? t.bot.is_on : t.bot.is_off"></span>
                                <span class="relative inline-flex h-6 w-10 items-center">
                                    <input type="checkbox" class="peer sr-only" :checked="bot.enabled" :disabled="busy" x-on:change="toggle()">
                                    <span class="{{ $toggleTrack }}"></span>
                                    <span class="{{ $toggleKnob }}"></span>
                                </span>
                            </label>
                            <x-driver-check.button size="sm" x-on:click="replacing = !replacing" ::disabled="busy">{{ __('driver_check.sender_bot.bot.replace') }}</x-driver-check.button>
                            <x-driver-check.button size="sm" variant="ghost" x-on:click="disconnect()" ::disabled="busy">{{ __('driver_check.sender_bot.bot.disconnect') }}</x-driver-check.button>
                        </div>
                    </div>

                    {{-- The link people open the bot by --}}
                    <div x-show="bot.connected" x-cloak class="flex flex-col gap-2 border-t border-gray-100 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                        <div class="min-w-0">
                            <p class="text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.bot.share') }}</p>
                            <p class="truncate text-[14px] font-medium tabular-nums text-gray-900 dark:text-gray-100" x-text="botLink"></p>
                        </div>
                        <div class="flex gap-2">
                            <x-driver-check.button size="sm" icon="copy" x-on:click="copyLink()">{{ __('driver_check.sender_bot.bot.copy') }}</x-driver-check.button>
                            <x-driver-check.button size="sm" icon="external" x-on:click="window.open(botLink, '_blank', 'noopener')">{{ __('driver_check.sender_bot.bot.open') }}</x-driver-check.button>
                        </div>
                    </div>

                    {{-- The webhook: set by itself when a bot is connected, here to see and set again --}}
                    <div x-show="bot.connected" x-cloak class="flex flex-col gap-2 border-t border-gray-100 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                        <div class="min-w-0">
                            <p class="text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.sender_bot.bot.webhook') }}</p>
                            <p x-show="hookState()" class="mt-0.5 flex items-center gap-1.5 text-[13px] text-gray-800 dark:text-gray-200">
                                <span class="dc-dot shrink-0" :class="hookState()?.tone"></span>
                                <span class="truncate" x-text="hookState()?.text"></span>
                                <span x-show="hook?.pending" class="shrink-0 text-[12px] tabular-nums text-gray-400" x-text="t.bot.webhook_pending.replace(':n', hook?.pending)"></span>
                            </p>
                            <p x-show="hookError" class="mt-0.5 text-[12.5px] text-error-600 dark:text-error-400" x-text="hookError"></p>
                            <p x-show="hook?.error" class="mt-0.5 text-[12px] text-gray-500" x-text="t.bot.webhook_error.replace(':time', time(hook?.error_at)).replace(':error', hook?.error)"></p>
                            <p class="mt-0.5 text-[11.5px] text-gray-400">{{ __('driver_check.sender_bot.bot.webhook_hint') }}</p>
                        </div>
                        <x-driver-check.button size="sm" icon="sync" x-on:click="setHook()" ::disabled="busy">{{ __('driver_check.sender_bot.bot.webhook_set') }}</x-driver-check.button>
                    </div>

                    <p x-show="bot.connected && bot.token" x-cloak class="border-t border-gray-100 px-5 py-2 text-[11.5px] tabular-nums text-gray-400 dark:border-gray-800" x-text="t.bot.token_line.replace(':token', bot.token)"></p>

                    <p
                        x-show="bot.connected && bot.error && !bot.alive"
                        x-cloak
                        class="border-t border-gray-100 bg-error-50/60 px-5 py-2.5 text-[12.5px] text-error-700 dark:border-gray-800 dark:bg-error-500/10 dark:text-error-400"
                        x-text="t.bot.last_error.replace(':time', time(bot.error_at)).replace(':error', bot.error)"
                    ></p>

                    {{-- The token: the first time, or another bot --}}
                    <form
                        x-show="!bot.connected || replacing"
                        x-cloak
                        class="grid gap-4 border-t border-gray-100 p-5 lg:grid-cols-2 dark:border-gray-800"
                        x-on:submit.prevent="connect()"
                    >
                        <ol class="flex list-decimal flex-col gap-1.5 pl-5 text-[12.5px] leading-snug text-gray-600 dark:text-gray-300">
                            @foreach (__('driver_check.sender_bot.bot.steps') as $step)
                                <li>{{ $step }}</li>
                            @endforeach
                        </ol>
                        <div class="flex flex-col gap-2">
                            <x-driver-check.field :label="__('driver_check.sender_bot.bot.token')" :hint="__('driver_check.sender_bot.bot.token_hint')">
                                <x-driver-check.input type="password" autocomplete="off" spellcheck="false" x-model="token" placeholder="123456789:AA…" />
                            </x-driver-check.field>
                            <div class="flex gap-2">
                                <x-driver-check.button type="submit" variant="primary" ::disabled="busy || token.trim() === ''">{{ __('driver_check.sender_bot.bot.connect') }}</x-driver-check.button>
                                <x-driver-check.button x-show="replacing" x-cloak x-on:click="replacing = false; token = ''" ::disabled="busy">{{ __('driver_check.sender_bot.bot.cancel') }}</x-driver-check.button>
                            </div>
                        </div>
                    </form>
                </x-driver-check.surface>

                @endif

                <div class="flex flex-col gap-5">
                    @if ($page === 'notify')
                    {{-- Who hears of a new request, and how --}}
                    <x-driver-check.surface class="flex flex-col overflow-hidden">
                        <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">
                                <x-driver-check.icon name="mail" class="h-[18px] w-[18px]" />
                            </span>
                            <div>
                                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.notify.title') }}</h2>
                                <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.notify.hint') }}</p>
                            </div>
                        </div>

                        <form class="flex flex-1 flex-col gap-4 p-5" x-on:submit.prevent="saveNotify()">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-driver-check.field :label="__('driver_check.sender_bot.notify.chat_id')" :hint="__('driver_check.sender_bot.notify.chat_hint')">
                                    <x-driver-check.input inputmode="numeric" autocomplete="off" spellcheck="false" x-model="form.chat_id" placeholder="8028326577" />
                                </x-driver-check.field>

                                <x-driver-check.field :label="__('driver_check.sender_bot.notify.listener')" :hint="__('driver_check.sender_bot.notify.listener_hint')">
                                    <select x-model="form.listener_key" class="h-9 w-full rounded-lg border border-gray-300 bg-white px-3 text-[13px] text-gray-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                                        <option value="">{{ __('driver_check.sender_bot.notify.listener_auto') }}</option>
                                        <template x-for="l in data.listeners" :key="l.key">
                                            <option :value="l.key" :selected="form.listener_key === l.key" x-text="l.name + (l.enabled ? '' : ' · ' + t.notify.listener_off)"></option>
                                        </template>
                                    </select>
                                </x-driver-check.field>
                            </div>

                            <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-gray-50 px-3.5 py-3 dark:bg-white/[0.03]">
                                <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                                    <input type="checkbox" class="peer sr-only" x-model="form.via_bot" :disabled="busy">
                                    <span class="{{ $toggleTrack }}"></span>
                                    <span class="{{ $toggleKnob }}"></span>
                                </span>
                                <span class="text-[12.5px] leading-snug">
                                    <span class="block font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.notify.via_bot') }}</span>
                                    <span class="block text-gray-500">{{ __('driver_check.sender_bot.notify.via_bot_hint') }}</span>
                                </span>
                            </label>

                            <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-gray-50 px-3.5 py-3 dark:bg-white/[0.03]">
                                <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                                    <input type="checkbox" class="peer sr-only" x-model="form.new_posts" :disabled="busy">
                                    <span class="{{ $toggleTrack }}"></span>
                                    <span class="{{ $toggleKnob }}"></span>
                                </span>
                                <span class="text-[12.5px] leading-snug">
                                    <span class="block font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.notify.new_posts') }}</span>
                                    <span class="block text-gray-500">{{ __('driver_check.sender_bot.notify.new_posts_hint') }}</span>
                                </span>
                            </label>

                            <dl class="flex flex-col gap-2 text-[12.5px]">
                                <div class="flex items-start gap-2">
                                    <dt class="w-32 shrink-0 text-gray-500">{{ __('driver_check.sender_bot.notify.who_now') }}</dt>
                                    <dd class="min-w-0 font-medium text-gray-800 dark:text-gray-100" x-text="data.notify.listener ? data.notify.listener.name : t.notify.nobody"></dd>
                                </div>
                                <div class="flex items-start gap-2">
                                    <dt class="w-32 shrink-0 text-gray-500">{{ __('driver_check.sender_bot.notify.last') }}</dt>
                                    <dd class="flex min-w-0 items-start gap-1.5">
                                        <span class="dc-tag" :data-tone="lastNoticeLine().tone" x-text="lastNoticeLine().text"></span>
                                    </dd>
                                </div>
                                <div x-show="testLine()" x-cloak class="flex items-start gap-2">
                                    <dt class="w-32 shrink-0 text-gray-500">{{ __('driver_check.sender_bot.notify.test') }}</dt>
                                    <dd class="min-w-0"><span class="dc-tag dc-break" :data-tone="testLine()?.tone" x-text="testLine()?.text"></span></dd>
                                </div>
                            </dl>

                            <div class="mt-auto flex flex-wrap gap-2 pt-1">
                                <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.save') }}</x-driver-check.button>
                                <x-driver-check.button icon="send" x-on:click="testNotify()" ::disabled="busy || !data.notify.chat_id">{{ __('driver_check.sender_bot.notify.test_button') }}</x-driver-check.button>
                            </div>
                        </form>
                    </x-driver-check.surface>
                    @endif

                    @if ($page === 'limits')
                    {{-- The limits of one post --}}
                    <x-driver-check.surface class="flex flex-col overflow-hidden">
                        <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">
                                <x-driver-check.icon name="sliders" class="h-[18px] w-[18px]" />
                            </span>
                            <div>
                                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.limits.title') }}</h2>
                                <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.limits.hint') }}</p>
                            </div>
                        </div>

                        <form class="flex flex-1 flex-col gap-4 p-5" x-on:submit.prevent="saveLimits()">
                            <div class="grid gap-4 sm:grid-cols-3">
                                <x-driver-check.field :label="__('driver_check.sender_bot.limits.max_times')">
                                    <x-driver-check.input type="number" min="1" ::max="data.max.times" x-model.number="form.max_times" />
                                </x-driver-check.field>
                                <x-driver-check.field :label="__('driver_check.sender_bot.limits.min_interval')">
                                    <x-driver-check.input type="number" min="1" ::max="data.max.interval" x-model.number="form.min_interval" />
                                </x-driver-check.field>
                                <x-driver-check.field :label="__('driver_check.sender_bot.limits.max_interval')">
                                    <x-driver-check.input type="number" min="1" ::max="data.max.interval" x-model.number="form.max_interval" />
                                </x-driver-check.field>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-driver-check.field :label="__('driver_check.sender_bot.limits.max_active')">
                                    <x-driver-check.input type="number" min="1" ::max="data.max.active" x-model.number="form.max_active" />
                                </x-driver-check.field>
                                <x-driver-check.field :label="__('driver_check.sender_bot.limits.per_day')">
                                    <x-driver-check.input type="number" min="1" ::max="data.max.per_day" x-model.number="form.per_day" />
                                </x-driver-check.field>
                            </div>

                            <div class="flex flex-col gap-2">
                                <p class="text-[12.5px] font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.limits.quiet') }}</p>
                                <div class="grid grid-cols-2 gap-4">
                                    <x-driver-check.field :label="__('driver_check.sender_bot.limits.quiet_from')">
                                        <x-driver-check.input type="time" x-model="form.quiet_from" />
                                    </x-driver-check.field>
                                    <x-driver-check.field :label="__('driver_check.sender_bot.limits.quiet_to')">
                                        <x-driver-check.input type="time" x-model="form.quiet_to" />
                                    </x-driver-check.field>
                                </div>
                                <p class="text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.limits.quiet_hint') }}</p>
                                <p x-show="data.quiet_now" x-cloak class="text-[12px] font-medium text-warning-700 dark:text-warning-400" x-text="t.limits.quiet_now.replace(':time', data.quiet_now ? time(data.quiet_now) : '')"></p>
                            </div>

                            <p class="rounded-xl bg-gray-50 px-3.5 py-3 text-[12.5px] leading-relaxed text-gray-600 dark:bg-white/[0.03] dark:text-gray-300">
                                <span class="block" x-text="t.limits.preview
                                    .replace(':times', form.max_times || 1)
                                    .replace(':min', interval(Number(form.min_interval) || 1))
                                    .replace(':max', interval(Number(form.max_interval) || 1))"></span>
                                <span class="block" x-text="t.limits.person_preview.replace(':active', form.max_active || 1).replace(':day', form.per_day || 1)"></span>
                            </p>

                            <div class="mt-auto pt-1">
                                <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.save') }}</x-driver-check.button>
                            </div>
                        </form>
                    </x-driver-check.surface>
                    @endif
                </div>

                @if ($page === 'options')
                {{-- Drivers: what they get when they forward a post --}}
                <x-driver-check.surface class="overflow-hidden">
                    <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">
                            <x-driver-check.icon name="truck" class="h-[18px] w-[18px]" />
                        </span>
                        <div>
                            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.options.title') }}</h2>
                            <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.options.hint') }}</p>
                        </div>
                    </div>

                    <form class="flex flex-col gap-3 p-5" x-on:submit.prevent="saveOptions()">
                        @foreach (['driver_contacts', 'contact_button', 'watermark'] as $option)
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-gray-50 px-3.5 py-3 dark:bg-white/[0.03]">
                                <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                                    <input type="checkbox" class="peer sr-only" x-model="form.{{ $option }}" :disabled="busy">
                                    <span class="{{ $toggleTrack }}"></span>
                                    <span class="{{ $toggleKnob }}"></span>
                                </span>
                                <span class="text-[12.5px] leading-snug">
                                    <span class="block font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.options.' . $option) }}</span>
                                    <span class="block text-gray-500">{{ __('driver_check.sender_bot.options.' . $option . '_hint') }}</span>
                                </span>
                            </label>
                        @endforeach

                        <div class="grid gap-4 sm:grid-cols-2" x-show="form.watermark" x-cloak>
                            <x-driver-check.field :label="__('driver_check.sender_bot.options.channel_url')" :hint="__('driver_check.sender_bot.options.channel_url_hint')">
                                <x-driver-check.input type="url" autocomplete="off" spellcheck="false" maxlength="255" x-model="form.channel_url" placeholder="https://t.me/egsgrouplogisticsrequest" />
                            </x-driver-check.field>

                            <x-driver-check.field :label="__('driver_check.sender_bot.options.channel_text')" :hint="__('driver_check.sender_bot.options.channel_text_hint')">
                                <x-driver-check.input autocomplete="off" maxlength="200" x-model="form.channel_text" />
                            </x-driver-check.field>
                        </div>

                        <div class="flex flex-wrap items-center gap-3 pt-1">
                            <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.save') }}</x-driver-check.button>
                            <a href="{{ route('driver-check.sender-bot.leads') }}" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" x-text="t.numbers.leads_today + ': ' + number(counts.leads_today ?? 0) + ' →'"></a>
                        </div>
                    </form>
                </x-driver-check.surface>
                @endif

                @if ($page === 'relay')
                {{-- The cargo requests of the channel, posted on behalf of their managers --}}
                <x-driver-check.surface class="overflow-hidden">
                    <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300">
                            <x-driver-check.icon name="send" class="h-[18px] w-[18px]" />
                        </span>
                        <div>
                            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.relay.title') }}</h2>
                            <p class="mt-0.5 text-[12px] leading-snug text-gray-500">{{ __('driver_check.sender_bot.relay.hint') }}</p>
                        </div>
                    </div>

                    <form class="flex flex-col gap-3 p-5" x-on:submit.prevent="saveRelay()">
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-gray-50 px-3.5 py-3 dark:bg-white/[0.03]">
                            <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                                <input type="checkbox" class="peer sr-only" x-model="form.relay_enabled" :disabled="busy">
                                <span class="{{ $toggleTrack }}"></span>
                                <span class="{{ $toggleKnob }}"></span>
                            </span>
                            <span class="text-[12.5px] leading-snug">
                                <span class="block font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.relay.enabled') }}</span>
                                <span class="block text-gray-500">{{ __('driver_check.sender_bot.relay.enabled_hint') }}</span>
                            </span>
                        </label>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-driver-check.field :label="__('driver_check.sender_bot.relay.channel')" :hint="__('driver_check.sender_bot.relay.channel_hint')">
                                <x-driver-check.input autocomplete="off" spellcheck="false" maxlength="255" x-model="form.relay_channel" placeholder="egsgrouplogisticsrequest" />
                            </x-driver-check.field>

                            <x-driver-check.field :label="__('driver_check.sender_bot.relay.test_channel')" :hint="__('driver_check.sender_bot.relay.test_channel_hint')">
                                <x-driver-check.input autocomplete="off" spellcheck="false" maxlength="255" x-model="form.relay_test_channel" placeholder="-1001234567890" />
                            </x-driver-check.field>

                            <x-driver-check.field :label="__('driver_check.sender_bot.relay.times')" :hint="__('driver_check.sender_bot.relay.times_hint')">
                                <x-driver-check.input type="number" min="1" max="20" x-model="form.relay_times" />
                            </x-driver-check.field>

                            <x-driver-check.field :label="__('driver_check.sender_bot.relay.interval')" :hint="__('driver_check.sender_bot.relay.interval_hint')">
                                <x-driver-check.input type="number" min="1" max="1440" x-model="form.relay_interval" />
                            </x-driver-check.field>

                            <x-driver-check.field :label="__('driver_check.sender_bot.relay.quick')" :hint="__('driver_check.sender_bot.relay.quick_hint')">
                                <div class="flex items-center gap-2">
                                    <x-driver-check.input type="number" min="1" max="20" x-model="form.relay_quick_times" />
                                    <span class="shrink-0 text-[12.5px] text-gray-500">{{ __('driver_check.sender_bot.relay.quick_every') }}</span>
                                    <x-driver-check.input type="number" min="1" max="1440" x-model="form.relay_quick_interval" />
                                </div>
                            </x-driver-check.field>
                        </div>

                        <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-gray-50 px-3.5 py-3 dark:bg-white/[0.03]">
                            <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                                <input type="checkbox" class="peer sr-only" x-model="form.relay_notify_authors" :disabled="busy">
                                <span class="{{ $toggleTrack }}"></span>
                                <span class="{{ $toggleKnob }}"></span>
                            </span>
                            <span class="text-[12.5px] leading-snug">
                                <span class="block font-medium text-gray-800 dark:text-gray-100">{{ __('driver_check.sender_bot.relay.notify_authors') }}</span>
                                <span class="block text-gray-500">{{ __('driver_check.sender_bot.relay.notify_authors_hint') }}</span>
                            </span>
                        </label>

                        <p class="text-[12.5px] text-gray-600 dark:text-gray-300" x-show="data.relay" x-cloak>
                            <span x-text="t.relay.today.replace(':count', number(data.relay?.today ?? 0)).replace(':no_link', number(data.relay?.without_link_today ?? 0))"></span>
                            <span x-show="data.relay?.cursor?.checked_at" class="text-gray-500" x-text="' · ' + t.relay.checked.replace(':time', time(data.relay?.cursor?.checked_at))"></span>
                            <span x-show="data.relay?.cursor?.error" class="block text-error-600 dark:text-error-400" x-text="data.relay?.cursor?.error"></span>
                        </p>

                        <div class="flex flex-wrap items-center gap-3 pt-1">
                            <x-driver-check.button type="submit" variant="primary" ::disabled="busy">{{ __('driver_check.sender_bot.save') }}</x-driver-check.button>
                        </div>
                    </form>
                </x-driver-check.surface>
                @endif

                @if ($page === 'flow')
                {{-- How it goes, from Start to the groups --}}
                <x-driver-check.surface class="overflow-hidden">
                    <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.sender_bot.flow.title') }}</h2>
                    </div>
                    <ol class="grid gap-px bg-gray-100 sm:grid-cols-2 xl:grid-cols-3 dark:bg-gray-800">
                        @foreach (__('driver_check.sender_bot.flow.steps') as $i => $step)
                            <li class="flex gap-3 bg-white px-5 py-4 dark:bg-gray-900">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-[12px] font-semibold text-brand-700 dark:bg-brand-500/10 dark:text-brand-400">{{ $i + 1 }}</span>
                                <span class="text-[12.5px] leading-snug text-gray-600 dark:text-gray-300">
                                    <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $step['title'] }}</span>
                                    {{ $step['text'] }}
                                </span>
                            </li>
                        @endforeach
                    </ol>
                </x-driver-check.surface>
                @endif
                @endif

            </div>
        </template>
    </x-driver-check.shell>
</div>

@endsection
