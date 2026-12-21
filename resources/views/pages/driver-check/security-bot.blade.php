@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.security_' . $page))

{{--
    The profile bot (Zanjeer Security): a bot people add to their own
    Telegram profile, getting every message of its private chats. One view,
    one page of it each ($page): connection, users, profiles, chats, inbox. The data
    comes from /api/telegram/security-bot (SecurityBotController).
--}}

@section('content')

@php
    $toggleTrack = 'absolute inset-0 rounded-full bg-gray-300 transition peer-checked:bg-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/50 dark:bg-gray-700';
    $toggleKnob = 'absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-4';
@endphp

<div
    x-data="dcSecurityBot({
        page: @js($page),
        endpoints: {
            show: @js(route('api.telegram.security-bot')),
            update: @js(route('api.telegram.security-bot.update')),
            connect: @js(route('api.telegram.security-bot.connect')),
            disconnect: @js(route('api.telegram.security-bot.disconnect')),
            hook: @js(route('api.telegram.security-bot.hook')),
            hookSet: @js(route('api.telegram.security-bot.hook.set')),
            profiles: @js(route('api.telegram.security-bot.profiles')),
            access: @js(route('api.telegram.security-bot.profiles.access', '__ID__')),
            inbox: @js(route('api.telegram.security-bot.inbox')),
            chats: @js(route('api.telegram.security-bot.chats')),
            chatsPage: @js(route('driver-check.security-bot.chats')),
            users: @js(route('api.telegram.security-bot.users')),
            chat: @js(route('api.telegram.security-bot.chats.show', ['securityBotConnection' => 0, 'chat' => 0])).replace(/\/0\/0$/, '/__P__/__C__'),
            chatExport: @js(route('api.telegram.security-bot.chats.export', ['securityBotConnection' => 0, 'chat' => 0])).replace(/\/0\/0\/export$/, '/__P__/__C__/export'),
            payload: @js(route('api.telegram.security-bot.inbox.show', '__ID__')),
            notice: @js(route('api.telegram.security-bot.inbox.notice', '__ID__')),
            options: @js(route('api.telegram.security-bot.options')),
        },
        translations: @js(__('driver_check.security_bot')),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.security_' . $page)"
            :description="__('driver_check.security_bot.description.' . $page)"
            fold
        >
            @if ($page !== 'connection')
                <x-slot:actions>
                    <x-driver-check.button
                        size="icon"
                        x-on:click="loadStages(['bot', '{{ ['inbox' => 'inbox', 'chats' => 'chats', 'users' => 'users'][$page] ?? 'profiles' }}']); '{{ $page }}' === 'chats' && refreshThread()"
                        ::disabled="anyStageLoading()"
                        :title="__('telegram.ui.refresh')"
                        :aria-label="__('telegram.ui.refresh')"
                    >
                        <x-driver-check.icon name="refresh" class="h-4 w-4" ::class="anyStageLoading() && 'animate-spin'" />
                    </x-driver-check.button>
                </x-slot:actions>
            @endif
        </x-driver-check.page-header>

        {{-- Where the bot stands, on every page --}}
        <div class="dc-state" :data-tone="loaded ? state().card : 'off'">
            <div class="dc-state__text">
                <p class="dc-state__title flex items-center gap-2">
                    <span class="dc-dot shrink-0" :class="loaded ? state().tone : 'bg-gray-300'"></span>
                    <template x-if="bot.connected">
                        <a class="truncate hover:underline" :href="botLink" target="_blank" rel="noopener" x-text="'@' + bot.username"></a>
                    </template>
                    <span x-show="!bot.connected" x-text="loaded ? t.bot.not_connected : '…'"></span>
                </p>
                <p class="dc-state__line" x-show="loaded" x-text="state().text"></p>
            </div>

            <div class="dc-state__acts" x-show="loaded && bot.connected" x-cloak>
                <label class="flex cursor-pointer items-center gap-2 text-[13px] font-medium text-gray-700 dark:text-gray-200">
                    <span x-text="bot.enabled ? t.bot.is_on : t.bot.is_off"></span>
                    <span class="relative inline-flex h-6 w-10 items-center">
                        <input type="checkbox" class="peer sr-only" :checked="bot.enabled" :disabled="busy" x-on:change="toggle($event)">
                        <span class="{{ $toggleTrack }}"></span>
                        <span class="{{ $toggleKnob }}"></span>
                    </span>
                </label>
            </div>
        </div>

        {{-- The numbers; not over the chats, they need the height --}}
        <div class="dc-stats" x-show="bot.connected && !['chats', 'users'].includes(page)" x-cloak>
            <a href="{{ route('driver-check.security-bot.profiles') }}" class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.security_bot.numbers.profiles_on') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(counts.profiles_on) : '—'"></p>
            </a>
            <a href="{{ route('driver-check.security-bot.inbox') }}" class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.security_bot.numbers.messages_today') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(counts.messages_today) : '—'"></p>
            </a>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.security_bot.numbers.updates_today') }}</p>
                <p class="dc-stat__value" x-text="loaded ? number(counts.updates_today) : '—'"></p>
            </div>
            <div class="dc-stat">
                <p class="dc-stat__label">{{ __('driver_check.security_bot.numbers.last_update') }}</p>
                <p class="dc-stat__value !text-[15px] !leading-[1.6]" x-text="loaded ? ago(data?.state?.update_at) : '—'" :title="time(data?.state?.update_at)"></p>
            </div>
        </div>

        @if ($page === 'connection')
        {{-- ===================== Connection ===================== --}}
        <x-driver-check.surface class="overflow-hidden">
            <div x-show="bot.connected" x-cloak class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 items-center gap-4">
                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-400">
                        <x-driver-check.icon name="shield" class="h-6 w-6" />
                    </span>
                    <div class="min-w-0">
                        <a class="block truncate text-lg font-semibold text-gray-950 hover:underline dark:text-white" :href="botLink" target="_blank" rel="noopener" x-text="'@' + bot.username"></a>
                        <p x-show="bot.name" class="truncate text-[13px] text-gray-500" x-text="bot.name"></p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                    <x-driver-check.button size="sm" x-on:click="replacing = !replacing" ::disabled="busy">{{ __('driver_check.security_bot.bot.replace') }}</x-driver-check.button>
                    <x-driver-check.button size="sm" variant="ghost" x-on:click="disconnect()" ::disabled="busy">{{ __('driver_check.security_bot.bot.disconnect') }}</x-driver-check.button>
                </div>
            </div>

            {{-- The business mode: without it nobody can add the bot to a profile --}}
            <div x-show="bot.connected" x-cloak class="flex flex-col gap-2 border-t border-gray-100 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                <div class="min-w-0">
                    <p class="text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.security_bot.bot.business') }}</p>
                    <p class="mt-0.5 flex items-center gap-1.5 text-[13px] text-gray-800 dark:text-gray-200">
                        <span class="dc-dot shrink-0" :class="bot.business ? 'bg-success-500' : 'bg-warning-500'"></span>
                        <span x-text="bot.business ? t.bot.business_on : t.bot.business_off"></span>
                    </p>
                </div>
                <x-driver-check.button size="sm" icon="refresh" x-show="!bot.business" x-on:click="recheck()" ::disabled="busy || stages.hook.loading">{{ __('driver_check.security_bot.bot.check') }}</x-driver-check.button>
            </div>

            {{-- The webhook: set by itself when a bot is connected, here to see and set again --}}
            <div x-show="bot.connected" x-cloak class="flex flex-col gap-2 border-t border-gray-100 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                <div class="min-w-0">
                    <p class="text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.security_bot.bot.webhook') }}</p>
                    <p x-show="stages.hook.loading && !hook" class="mt-0.5 text-[13px] text-gray-400">…</p>
                    <p x-show="hookState()" class="mt-0.5 flex items-center gap-1.5 text-[13px] text-gray-800 dark:text-gray-200">
                        <span class="dc-dot shrink-0" :class="hookState()?.tone"></span>
                        <span class="truncate" x-text="hookState()?.text"></span>
                        <span x-show="hook?.pending" class="shrink-0 text-[12px] tabular-nums text-gray-400" x-text="t.bot.webhook_pending.replace(':n', hook?.pending)"></span>
                    </p>
                    <p x-show="hookError || stages.hook.error" class="mt-0.5 text-[12.5px] text-error-600 dark:text-error-400" x-text="hookError || stages.hook.error"></p>
                    <p x-show="hook?.error" class="mt-0.5 text-[12px] text-gray-500" x-text="t.bot.webhook_error.replace(':time', time(hook?.error_at)).replace(':error', hook?.error)"></p>
                    <p class="dc-fold-hint mt-0.5 break-all text-[11.5px] text-gray-400">{{ __('driver_check.security_bot.bot.webhook_hint', ['url' => \App\Application\Telegram\SecurityBot\SecurityBotService::webhookUrl()]) }}</p>
                </div>
                <x-driver-check.button size="sm" icon="sync" x-on:click="setHook()" ::disabled="busy">{{ __('driver_check.security_bot.bot.webhook_set') }}</x-driver-check.button>
            </div>

            <p x-show="bot.connected && bot.token" x-cloak class="border-t border-gray-100 px-5 py-2 text-[11.5px] tabular-nums text-gray-400 dark:border-gray-800" x-text="t.bot.token_line.replace(':token', bot.token)"></p>

            {{-- The token: the first time, or another bot --}}
            <form
                x-show="loaded && (!bot.connected || replacing)"
                x-cloak
                class="grid gap-4 border-t border-gray-100 p-5 first:border-t-0 lg:grid-cols-2 dark:border-gray-800"
                x-on:submit.prevent="connect()"
            >
                <ol class="flex list-decimal flex-col gap-1.5 pl-5 text-[12.5px] leading-snug text-gray-600 dark:text-gray-300">
                    @foreach (__('driver_check.security_bot.bot.steps') as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ol>
                <div class="flex flex-col gap-2">
                    <x-driver-check.field :label="__('driver_check.security_bot.bot.token')" :hint="__('driver_check.security_bot.bot.token_hint')">
                        <x-driver-check.input type="password" autocomplete="off" spellcheck="false" x-model="token" placeholder="123456789:AA…" />
                    </x-driver-check.field>
                    <div class="flex gap-2">
                        <x-driver-check.button type="submit" variant="primary" ::disabled="busy || token.trim() === ''">{{ __('driver_check.security_bot.bot.connect') }}</x-driver-check.button>
                        <x-driver-check.button x-show="replacing" x-cloak x-on:click="replacing = false; token = ''" ::disabled="busy">{{ __('driver_check.security_bot.bot.cancel') }}</x-driver-check.button>
                    </div>
                </div>
            </form>
        </x-driver-check.surface>

        {{-- What the owner is told --}}
        <x-driver-check.block :title="__('driver_check.security_bot.notices.title')" :hint="__('driver_check.security_bot.notices.hint')" :flush="false" x-show="bot.connected" x-cloak>
            <div class="flex flex-col gap-4">
                @foreach (['deleted', 'own'] as $option)
                    <label class="flex cursor-pointer items-start justify-between gap-4" @if ($option === 'own') x-show="options.deleted" @endif>
                        <span class="min-w-0">
                            <span class="block text-[13.5px] font-medium text-gray-900 dark:text-gray-100">{{ __('driver_check.security_bot.notices.' . $option) }}</span>
                            <span class="dc-fold-hint mt-0.5 block text-[12.5px] text-gray-500">{{ __('driver_check.security_bot.notices.' . $option . '_hint') }}</span>
                        </span>
                        <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                            <input type="checkbox" class="peer sr-only" x-model="options.{{ $option }}" :disabled="busy" x-on:change="saveOptions()">
                            <span class="{{ $toggleTrack }}"></span>
                            <span class="{{ $toggleKnob }}"></span>
                        </span>
                    </label>
                @endforeach
                <details class="dc-more border-t border-gray-100 pt-3 dark:border-gray-800">
                    <summary>{{ __('driver_check.nav.more_about') }}</summary>
                <p class="text-[12.5px] text-gray-500">{{ __('driver_check.security_bot.notices.note') }}</p>
                </details>
            </div>
        </x-driver-check.block>

        {{-- How a person adds the bot to their profile --}}
        <x-driver-check.block :title="__('driver_check.security_bot.bot.how')" :flush="false" x-show="bot.connected" x-cloak>
            <ol class="flex list-decimal flex-col gap-1.5 pl-5 text-[13px] leading-snug text-gray-700 dark:text-gray-300">
                <template x-for="step in t.bot.how_steps" :key="step">
                    <li x-text="step.replace(':bot', '@' + (bot.username || '…'))"></li>
                </template>
            </ol>
            {{-- The owner's way in: Telegram's profile settings, where «Автоматизация чатов» is --}}
            <div class="mt-4 flex flex-wrap gap-2">
                <x-driver-check.button variant="primary" href="{{ \App\Application\Telegram\SecurityBot\SecurityBotNotifier::SETTINGS_LINK }}" icon="telegram">{{ __('driver_check.security_bot.bot.open_settings') }}</x-driver-check.button>
                <x-driver-check.button x-show="botLink" href="#" ::href="botLink" target="_blank" rel="noopener" icon="external">{{ __('driver_check.security_bot.bot.open_bot') }}</x-driver-check.button>
            </div>
        </x-driver-check.block>
        @endif

        @if ($page === 'users')
        {{-- ===================== Employees: who uses the bot and who does not ===================== --}}
        <div class="dc-stats">
            <template x-for="key in ['all', 'using', 'not_using', 'off']" :key="key">
                <button type="button" class="dc-stat" :aria-pressed="key !== 'all' && usersFilter === key ? 'true' : 'false'" x-on:click="key === 'all' ? (usersFilter = 'all') : setUsersFilter(key)">
                    <p class="dc-stat__label" x-text="t.users.stats[key]"></p>
                    <p class="dc-stat__value" :class="{ using: 'text-success-600 dark:text-success-400', not_using: 'text-gray-900 dark:text-white', off: 'text-error-600 dark:text-error-400' }[key] ?? ''" x-text="stages.users.loaded ? number(usersCounts[key]) : '—'"></p>
                </button>
            </template>
        </div>

        <x-driver-check.block :title="__('driver_check.security_bot.users.title')" stage="users" count="number(usersRows().length)">
            <div class="dc-toolbar">
                <div class="dc-toolbar__grow !min-w-[200px]">
                    <x-driver-check.search model="usersSearch" :placeholder="__('driver_check.security_bot.users.search')" debounce="200ms" />
                </div>
            </div>

            <p x-show="usersRows().length === 0" class="dc-none">{{ __('driver_check.security_bot.users.empty') }}</p>

            <div x-show="usersRows().length > 0">
                <x-driver-check.table min="980px">
                    <thead>
                        <tr>
                            <th>{{ __('driver_check.security_bot.users.employee') }}</th>
                            <th>{{ __('driver_check.security_bot.users.state') }}</th>
                            <th>{{ __('driver_check.security_bot.users.when') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.users.week') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.users.messages') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.users.chats') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.users.deleted') }}</th>
                            <th>{{ __('driver_check.security_bot.users.last') }}</th>
                            <th class="dc-acts"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in usersRows()" :key="row.id">
                            <tr :data-off="row.group === 'not_using'">
                                <td class="dc-main">
                                    <p class="font-medium text-gray-950 dark:text-white">
                                        <span x-text="row.name"></span>
                                        <span x-show="!row.active" class="dc-tag ml-1" x-text="t.users.inactive"></span>
                                    </p>
                                    <p class="dc-sub2" x-text="[row.username ? '@' + row.username : null, row.role ? (t.users.roles[row.role] ?? row.role) : null].filter(Boolean).join(' · ') || '—'"></p>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="userTone(row)" :title="t.users.hints[row.state]" x-text="t.users.states[row.state]"></span>
                                </td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="userWhen(row)"></td>
                                <td class="dc-num" x-text="row.profile_id ? number(row.week) : '—'"></td>
                                <td class="dc-num" x-text="row.profile_id ? number(row.messages) : '—'"></td>
                                <td class="dc-num" x-text="row.profile_id ? number(row.chats) : '—'"></td>
                                <td class="dc-num" :class="row.deleted > 0 && 'text-error-600 dark:text-error-400'" x-text="row.profile_id ? number(row.deleted) : '—'"></td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="ago(row.last_at)" :title="time(row.last_at)"></td>
                                <td class="dc-acts">
                                    <a x-show="row.profile_id && row.messages > 0" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" :href="userChats(row)">{{ __('driver_check.security_bot.users.open') }} →</a>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </div>
        </x-driver-check.block>

        {{-- Using it, not in the base --}}
        <div x-show="usersRows(false).length > 0" x-cloak>
            <x-driver-check.block :title="__('driver_check.security_bot.users.others_title')" stage="users" count="number(usersRows(false).length)">
                <x-driver-check.table min="980px">
                    <tbody>
                        <template x-for="row in usersRows(false)" :key="row.id">
                            <tr>
                                <td class="dc-main">
                                    <p class="font-medium text-gray-950 dark:text-white" x-text="row.name"></p>
                                    <p class="dc-sub2" x-text="[row.username ? '@' + row.username : null, 'ID ' + row.telegram_id].filter(Boolean).join(' · ')"></p>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="userTone(row)" :title="t.users.hints[row.state]" x-text="t.users.states[row.state]"></span>
                                </td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="userWhen(row)"></td>
                                <td class="dc-num" x-text="number(row.week)"></td>
                                <td class="dc-num" x-text="number(row.messages)"></td>
                                <td class="dc-num" x-text="number(row.chats)"></td>
                                <td class="dc-num" :class="row.deleted > 0 && 'text-error-600 dark:text-error-400'" x-text="number(row.deleted)"></td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="ago(row.last_at)" :title="time(row.last_at)"></td>
                                <td class="dc-acts">
                                    <a x-show="row.profile_id && row.messages > 0" class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" :href="userChats(row)">{{ __('driver_check.security_bot.users.open') }} →</a>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </x-driver-check.block>
        </div>
        @endif

        @if ($page === 'profiles')
        {{-- ===================== Profiles ===================== --}}
        <x-driver-check.block :title="__('driver_check.security_bot.profiles.title')" stage="profiles" count="number(profiles.length)">
            <p x-show="profiles.length === 0" class="dc-none">{{ __('driver_check.security_bot.profiles.empty') }}</p>

            <div x-show="profiles.length > 0">
                <x-driver-check.table min="1100px">
                    <thead>
                        <tr>
                            <th>{{ __('driver_check.security_bot.profiles.profile') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.access') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.status') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.rights') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.notices') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.profiles.chats') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.profiles.received') }}</th>
                            <th class="dc-num">{{ __('driver_check.security_bot.profiles.sent') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.connected') }}</th>
                            <th>{{ __('driver_check.security_bot.profiles.last') }}</th>
                            <th class="dc-acts"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in profiles" :key="row.id">
                            <tr :data-off="!row.enabled">
                                <td class="dc-main">
                                    <p class="font-medium text-gray-950 dark:text-white" x-text="row.name || ('ID ' + row.user_id)"></p>
                                    <p class="dc-sub2" x-text="profileHandle(row)"></p>
                                    <p x-show="profileNotes(row)" class="dc-sub2" x-text="profileNotes(row)"></p>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span class="dc-tag" :data-tone="accessState(row).tone" :title="accessState(row).title" x-text="accessState(row).text"></span>
                                    <span class="dc-tag ml-1" :data-tone="termsState(row).tone" :title="termsState(row).title" x-text="termsState(row).text"></span>
                                    <div class="mt-1 flex gap-2 text-[12px]">
                                        <button type="button" x-show="['pending', 'denied', 'expired'].includes(row.access)" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click="setAccess(row, true)" :disabled="busy" :title="row.paid_until || row.access === 'expired' ? t.profiles.allow_free : ''" x-text="t.profiles.allow"></button>
                                        <button type="button" x-show="['pending', 'operator', 'allowed', 'paid', 'expired'].includes(row.access)" class="font-medium text-gray-500 hover:text-error-600 hover:underline" x-on:click="setAccess(row, false)" :disabled="busy" x-text="t.profiles.deny"></button>
                                    </div>
                                </td>
                                <td>
                                    <span class="dc-tag" :data-tone="row.enabled ? 'ok' : ''" x-text="row.enabled ? t.profiles.on : t.profiles.off"></span>
                                </td>
                                <td class="max-w-[260px] text-[12.5px] text-gray-600 dark:text-gray-300" x-text="rightsLabel(row.rights)"></td>
                                <td class="max-w-[220px]">
                                    <span class="dc-tag" :data-tone="welcomeState(row).tone" :title="welcomeState(row).title" x-text="welcomeState(row).text"></span>
                                </td>
                                <td class="dc-num" x-text="number(row.chats)"></td>
                                <td class="dc-num" x-text="number(row.received)"></td>
                                <td class="dc-num" x-text="number(row.sent)"></td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="time(row.connected_at)"></td>
                                <td class="whitespace-nowrap text-[12.5px] text-gray-500" x-text="ago(row.last_update_at)" :title="time(row.last_update_at)"></td>
                                <td class="dc-acts">
                                    <a class="text-[12.5px] font-medium text-brand-600 hover:underline dark:text-brand-400" :href="@js(route('driver-check.security-bot.inbox')) + '?connection=' + encodeURIComponent(row.connection_id)">{{ __('driver_check.security_bot.profiles.inbox') }} →</a>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </x-driver-check.table>
            </div>
        </x-driver-check.block>
        @endif

        @if ($page === 'chats')
        {{-- ===================== Chats: a messenger, as in Telegram, read only ===================== --}}
        <x-driver-check.surface class="relative grid h-[calc(100dvh-19rem)] min-h-[540px] grid-cols-[minmax(0,1fr)] overflow-hidden lg:grid-cols-[320px_minmax(0,1fr)]">
            {{-- Every chat of every employee, the latest first; on a phone only until one is open --}}
            <aside class="min-h-0 flex-col border-gray-100 lg:flex lg:border-r dark:border-gray-800" :class="openKey ? 'hidden' : 'flex'">
                <div class="flex flex-col gap-2 border-b border-gray-100 p-3 dark:border-gray-800">
                    <x-driver-check.input type="search" autocomplete="off" x-model.debounce.400ms="chatsSearch" :placeholder="__('driver_check.security_bot.chats.search')" />
                    <div class="flex items-center gap-1">
                        <template x-for="key in ['all', 'deleted']" :key="key">
                            <button
                                type="button"
                                class="shrink-0 whitespace-nowrap rounded-full px-3 py-1 text-[12px] font-medium transition"
                                :class="chatsFilter === key ? 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/[0.06]'"
                                x-on:click="setChatsFilter(key)"
                                x-text="t.chats.list_filters[key]"
                            ></button>
                        </template>
                        <select
                            x-show="profiles.length > 1"
                            x-model="chatsProfile"
                            x-on:change="loadStage('chats')"
                            class="ml-auto min-w-0 max-w-[150px] truncate rounded-lg border-0 bg-gray-100 py-1 pl-2 pr-7 text-[12px] font-medium text-gray-700 focus:ring-2 focus:ring-brand-500/40 dark:bg-white/[0.06] dark:text-gray-200"
                            aria-label="{{ __('driver_check.security_bot.chats.all_profiles') }}"
                        >
                            <option value="">{{ __('driver_check.security_bot.chats.all_profiles') }}</option>
                            <template x-for="row in profiles" :key="row.id">
                                <option :value="String(row.id)" x-text="row.name || ('ID ' + row.user_id)" :selected="String(row.id) === chatsProfile"></option>
                            </template>
                        </select>
                    </div>
                </div>

                <div x-show="!stages.chats.loaded" class="flex flex-col gap-3 p-4">
                    <div class="dc-skeleton h-11 rounded-lg bg-gray-100 dark:bg-white/[0.06]"></div>
                    <div class="dc-skeleton h-11 rounded-lg bg-gray-100 dark:bg-white/[0.06]"></div>
                    <div class="dc-skeleton h-11 rounded-lg bg-gray-100 dark:bg-white/[0.06]"></div>
                </div>

                <p x-show="stages.chats.loaded && chats.length === 0" x-cloak class="dc-none p-4" x-text="chatsSearch.trim() !== '' || chatsFilter !== 'all' ? t.chats.nothing : t.chats.empty"></p>

                <ul x-show="stages.chats.loaded" x-cloak class="min-h-0 flex-1 overflow-y-auto py-1">
                    <template x-for="chat in chats" :key="chat.key">
                        <li class="px-1.5">
                            <button
                                type="button"
                                class="flex w-full items-center gap-3 rounded-lg px-2.5 py-2 text-left transition"
                                :class="openKey === chat.key ? 'bg-brand-50 dark:bg-brand-500/[0.12]' : 'hover:bg-gray-50 dark:hover:bg-white/[0.04]'"
                                x-on:click="openChat(chat.key)"
                            >
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[13px] font-bold" :class="chatColor(chat.chat.id)" x-text="chatInitials(chat.chat.name)"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-baseline gap-2">
                                        <span class="truncate text-[13.5px] font-semibold text-gray-900 dark:text-white" x-text="chat.chat.name"></span>
                                        <span class="ml-auto shrink-0 text-[11px] tabular-nums text-gray-400" x-text="chatWhen(chat.at)"></span>
                                    </span>
                                    <span class="mt-0.5 block truncate text-[12.5px]" :class="chat.last.deleted ? 'text-error-600 dark:text-error-400' : 'text-gray-500 dark:text-gray-400'" x-text="chatPreview(chat)"></span>
                                    <span class="mt-1 flex items-center gap-1.5 text-[11px]">
                                        <span class="truncate text-gray-400" x-text="t.chats.via.replace(':name', chat.profile.name || ('ID ' + chat.profile.user_id))"></span>
                                        <span x-show="chat.counts.deleted > 0" class="ml-auto shrink-0 rounded-full bg-error-50 px-1.5 font-semibold tabular-nums text-error-600 dark:bg-error-500/15 dark:text-error-400" x-text="'🗑 ' + chat.counts.deleted"></span>
                                        <span x-show="chat.counts.edited > 0" class="shrink-0 rounded-full bg-warning-50 px-1.5 font-semibold tabular-nums text-warning-700 dark:bg-warning-500/15 dark:text-warning-400" :class="chat.counts.deleted > 0 ? '' : 'ml-auto'" x-text="'✏️ ' + chat.counts.edited"></span>
                                    </span>
                                </span>
                            </button>
                        </li>
                    </template>
                </ul>
            </aside>

            {{-- The chat open --}}
            <section class="relative min-h-0 flex-col lg:flex" :class="openKey ? 'flex' : 'hidden'">
                <div x-show="!openKey" class="m-auto flex flex-col items-center gap-2 p-6 text-center text-gray-400">
                    <x-driver-check.icon name="message" class="h-8 w-8" />
                    <p class="text-[13px]" x-text="t.chats.pick"></p>
                </div>

                <div x-show="openKey" x-cloak class="flex min-h-0 flex-1 flex-col">
                    {{-- Who: the other side, whose profile; what to show; the file of it all --}}
                    <header class="flex items-center gap-3 border-b border-gray-100 px-3 py-2.5 sm:px-4 dark:border-gray-800">
                        <button type="button" class="-ml-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 lg:hidden dark:hover:bg-white/[0.06]" x-on:click="closeChat()" :title="t.chats.back" :aria-label="t.chats.back">
                            <x-driver-check.icon name="arrow-left" class="h-4 w-4" />
                        </button>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[12px] font-bold" :class="chatColor(thread?.chat?.id ?? openChatRow?.chat?.id)" x-text="chatInitials(thread?.chat?.name ?? openChatRow?.chat?.name)"></span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[14px] font-semibold text-gray-950 dark:text-white" x-text="thread?.chat?.name ?? openChatRow?.chat?.name ?? '…'"></span>
                            <span class="block truncate text-[12px] text-gray-500 dark:text-gray-400" x-text="[
                                (thread?.chat?.username ?? openChatRow?.chat?.username) ? '@' + (thread?.chat?.username ?? openChatRow?.chat?.username) : null,
                                t.chats.employee + ': ' + (thread?.profile?.name ?? openChatRow?.profile?.name ?? ''),
                                openChatRow ? t.chats.counts.messages.replace(':n', openChatRow.counts.messages) : null,
                                openChatRow?.counts.deleted ? t.chats.counts.deleted.replace(':n', openChatRow.counts.deleted) : null,
                            ].filter(Boolean).join(' · ')"></span>
                        </span>
                        <div class="hidden rounded-lg bg-gray-100 p-0.5 text-[12px] sm:flex dark:bg-white/[0.06]">
                            <template x-for="key in ['all', 'deleted', 'edited']" :key="key">
                                <button
                                    type="button"
                                    class="rounded-md px-2.5 py-1 font-medium transition"
                                    :class="threadFilter === key ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-800 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200'"
                                    x-on:click="setThreadFilter(key)"
                                    x-text="t.chats.filters[key]"
                                ></button>
                            </template>
                        </div>
                        <a x-show="openKey" :href="openKey ? exportUrl() : '#'" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:hover:bg-white/[0.06]" :title="t.chats.export" :aria-label="t.chats.export">
                            <x-driver-check.icon name="download" class="h-4 w-4" />
                        </a>
                    </header>

                    {{-- The messages --}}
                    <div class="relative flex min-h-0 flex-1 flex-col">
                        <div data-thread="scroll" x-on:scroll.passive="threadScrolled($el)" class="min-h-0 flex-1 overflow-y-auto bg-gray-50 px-3 py-3 sm:px-6 dark:bg-white/[0.02]">
                            <div x-show="!thread" class="mx-auto flex max-w-3xl flex-col gap-3 py-2">
                                <div class="dc-skeleton h-12 w-1/2 rounded-2xl bg-gray-200/70 dark:bg-white/[0.06]"></div>
                                <div class="dc-skeleton ml-auto h-12 w-1/3 rounded-2xl bg-gray-200/70 dark:bg-white/[0.06]"></div>
                                <div class="dc-skeleton h-16 w-2/5 rounded-2xl bg-gray-200/70 dark:bg-white/[0.06]"></div>
                            </div>

                            <div x-show="thread" class="mx-auto flex max-w-3xl flex-col">
                                <div x-show="threadOlder" class="pb-2 text-center text-[12px] text-gray-400" x-text="t.chats.loading_older"></div>
                                <p x-show="thread && !thread.more && threadFilter === 'all' && thread.messages.length > 0" class="pb-1 text-center text-[11px] text-gray-400" x-text="t.chats.since"></p>
                                <p x-show="thread && thread.messages.length === 0" class="dc-none py-10 text-center" x-text="t.chats.no_messages"></p>

                                <template x-for="item in threadItems()" :key="item.key">
                                    <div>
                                        <template x-if="item.day">
                                            <div class="flex justify-center pb-1 pt-3">
                                                <span class="rounded-full bg-white/90 px-3 py-0.5 text-[11.5px] font-medium text-gray-500 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900/90 dark:text-gray-400 dark:ring-gray-700" x-text="item.day"></span>
                                            </div>
                                        </template>

                                        <template x-if="item.message">
                                            <div class="flex" :class="[item.message.outgoing ? 'justify-end' : 'justify-start', item.first ? 'mt-2.5' : 'mt-0.5']">
                                                <div
                                                    class="max-w-[88%] rounded-2xl px-3 py-1.5 text-[13.5px] leading-snug sm:max-w-[72%]"
                                                    :class="item.message.deleted_at
                                                        ? 'bg-error-50 text-gray-900 ring-1 ring-error-300 dark:bg-error-500/15 dark:text-gray-100 dark:ring-error-500/40 ' + (item.first ? (item.message.outgoing ? 'rounded-tr-md' : 'rounded-tl-md') : '')
                                                        : (item.message.outgoing
                                                            ? 'bg-brand-500 text-white shadow-sm ' + (item.first ? 'rounded-tr-md' : '')
                                                            : 'bg-white text-gray-900 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-100 dark:ring-gray-800 ' + (item.first ? 'rounded-tl-md' : ''))"
                                                >
                                                    {{-- Who, on the first of a run --}}
                                                    <p x-show="item.first" class="text-[11.5px] font-semibold" :class="item.message.outgoing && !item.message.deleted_at ? 'text-white/85' : 'text-brand-600 dark:text-brand-400'" x-text="author(item.message)"></p>

                                                    {{-- A warning given on it --}}
                                                    <p x-show="item.message.warned" class="mt-0.5 inline-block rounded bg-warning-100 px-1.5 text-[11px] font-semibold text-warning-700 dark:bg-warning-500/20 dark:text-warning-300" x-text="t.inbox.warned?.[item.message.warned] ?? item.message.warned"></p>

                                                    {{-- Forwarded --}}
                                                    <p x-show="item.message.forward !== null" class="text-[11.5px] italic opacity-80" x-text="item.message.forward ? t.chats.forwarded.replace(':name', item.message.forward) : t.chats.forwarded_hidden"></p>

                                                    {{-- The message it answers --}}
                                                    <template x-if="item.message.reply">
                                                        <div class="my-1 rounded-md border-l-2 px-2 py-1 text-[12px]" :class="item.message.outgoing && !item.message.deleted_at ? 'border-white/80 bg-white/15' : 'border-brand-500 bg-brand-500/[0.07]'">
                                                            <span class="block font-semibold" :class="item.message.outgoing && !item.message.deleted_at ? 'text-white' : 'text-brand-600 dark:text-brand-400'" x-text="replyAuthor(item.message.reply)"></span>
                                                            <span class="block truncate opacity-80" x-text="item.message.reply.text || kindLabel(item.message.reply.kind) || '…'"></span>
                                                        </div>
                                                    </template>

                                                    {{-- The file --}}
                                                    <template x-if="item.message.media">
                                                        <div class="py-0.5">
                                                            <template x-if="item.message.media.url && item.message.kind === 'photo'">
                                                                <a :href="item.message.media.url" target="_blank" rel="noopener" class="-mx-1.5 mb-1 mt-0.5 block overflow-hidden rounded-xl bg-gray-100 dark:bg-white/[0.06]" :style="photoBox(item.message.media)">
                                                                    <img :src="item.message.media.url" loading="lazy" alt="" class="h-full w-full object-cover">
                                                                </a>
                                                            </template>
                                                            <template x-if="item.message.media.url && (item.message.kind === 'video' || item.message.kind === 'animation')">
                                                                <video :src="item.message.media.url" class="-mx-1.5 mb-1 mt-0.5 block max-h-[360px] w-[320px] max-w-[calc(100%+0.75rem)] rounded-xl bg-black" preload="metadata" playsinline :controls="item.message.kind === 'video'" :autoplay="item.message.kind === 'animation'" :loop="item.message.kind === 'animation'" :muted="item.message.kind === 'animation'"></video>
                                                            </template>
                                                            <template x-if="item.message.media.url && item.message.kind === 'video_note'">
                                                                <video :src="item.message.media.url" class="my-1 h-48 w-48 rounded-full bg-black object-cover" preload="metadata" playsinline controls></video>
                                                            </template>
                                                            <template x-if="item.message.media.url && (item.message.kind === 'voice' || item.message.kind === 'audio')">
                                                                <div class="py-1">
                                                                    <p x-show="item.message.kind === 'audio'" class="truncate text-[12.5px] font-semibold" x-text="[item.message.media.performer, item.message.media.title].filter(Boolean).join(' — ') || item.message.media.name || kindLabel('audio')"></p>
                                                                    <audio :src="item.message.media.url" controls preload="none" class="h-10 w-[260px] max-w-full"></audio>
                                                                </div>
                                                            </template>
                                                            <template x-if="item.message.media.url && item.message.kind === 'sticker'">
                                                                <div class="py-1">
                                                                    <template x-if="item.message.media.video">
                                                                        <video :src="item.message.media.url" class="h-36 w-36" autoplay loop muted playsinline></video>
                                                                    </template>
                                                                    <template x-if="!item.message.media.video && item.message.media.animated">
                                                                        <span class="text-[56px] leading-none" x-text="item.message.media.emoji || '🙂'"></span>
                                                                    </template>
                                                                    <template x-if="!item.message.media.video && !item.message.media.animated">
                                                                        <img :src="item.message.media.url" alt="" class="h-36 w-36 object-contain" loading="lazy">
                                                                    </template>
                                                                </div>
                                                            </template>
                                                            {{-- A document, or a file not on our disk --}}
                                                            <template x-if="item.message.kind === 'document' || !item.message.media.url">
                                                                <div class="my-1 flex min-w-[220px] items-center gap-2.5">
                                                                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[16px]" :class="item.message.outgoing && !item.message.deleted_at ? 'bg-white/20' : 'bg-brand-500/10'" x-text="item.message.kind === 'document' ? '📄' : '📎'"></span>
                                                                    <span class="min-w-0 flex-1">
                                                                        <span class="block truncate text-[13px] font-semibold" x-text="item.message.media.name || kindLabel(item.message.kind)"></span>
                                                                        <span class="flex items-center gap-2 text-[11.5px] opacity-75">
                                                                            <span x-text="fileSize(item.message.media.size)"></span>
                                                                            <template x-if="item.message.media.url">
                                                                                <a :href="item.message.media.url + '?download=1'" class="font-semibold underline-offset-2 hover:underline" x-text="t.chats.download"></a>
                                                                            </template>
                                                                            <span x-show="!item.message.media.url" x-text="fileState(item.message.media)"></span>
                                                                        </span>
                                                                    </span>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </template>

                                                    {{-- What it said before each edit --}}
                                                    <template x-for="(old, i) in item.message.history" :key="i">
                                                        <div class="my-1 rounded-md px-2 py-1 text-[12px]" :class="item.message.outgoing && !item.message.deleted_at ? 'bg-white/15' : 'bg-warning-50 dark:bg-warning-500/10'">
                                                            <span class="block text-[10.5px] font-semibold uppercase tracking-wide opacity-70" x-text="t.chats.was + ' · ' + chatClock(old.at)"></span>
                                                            <span class="block whitespace-pre-wrap break-words line-through decoration-1 opacity-80" x-text="old.text || '—'"></span>
                                                        </div>
                                                    </template>

                                                    <p x-show="item.message.text" class="whitespace-pre-wrap break-words" x-text="item.message.text"></p>

                                                    {{-- When; edited; deleted, by whom, when --}}
                                                    <p class="mt-0.5 flex flex-wrap items-center justify-end gap-x-1.5 text-[10.5px] tabular-nums" :class="item.message.outgoing && !item.message.deleted_at ? 'text-white/75' : 'text-gray-400'">
                                                        <span x-show="item.message.edited_at" x-text="t.chats.edited"></span>
                                                        <span x-text="chatClock(item.message.at)"></span>
                                                    </p>
                                                    <p x-show="item.message.deleted_at" class="mt-0.5 border-t border-error-200 pt-0.5 text-[11px] font-semibold text-error-600 dark:border-error-500/30 dark:text-error-400" x-text="'🗑 ' + (item.message.deleted_at ? deletedLine(item.message) : '')"></p>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <button
                            type="button"
                            x-show="threadAway"
                            x-cloak
                            class="absolute bottom-4 right-4 flex h-10 w-10 items-center justify-center rounded-full bg-white text-gray-600 shadow-md ring-1 ring-gray-200 hover:text-gray-900 dark:bg-gray-900 dark:text-gray-300 dark:ring-gray-700"
                            x-on:click="threadToBottom()"
                            :title="t.chats.down"
                            :aria-label="t.chats.down"
                        >
                            <x-driver-check.icon name="arrow-down" class="h-4 w-4" />
                        </button>
                    </div>
                </div>
            </section>
        </x-driver-check.surface>
        @endif

        @if ($page === 'inbox')
        {{-- ===================== Incoming ===================== --}}
        <x-driver-check.block stage="inbox">
            <div class="dc-toolbar">
                <x-driver-check.chips items="filters()" selected="filter" action="setFilter" />

                <div x-show="profiles.length > 0" x-cloak>
                    <x-driver-check.select x-model="connection" x-on:change="pickProfile()" class="!w-auto" aria-label="{{ __('driver_check.security_bot.inbox.all_profiles') }}">
                        <option value="">{{ __('driver_check.security_bot.inbox.all_profiles') }}</option>
                        <template x-for="row in profiles" :key="row.connection_id">
                            <option :value="row.connection_id" x-text="row.name || ('ID ' + row.user_id)" :selected="row.connection_id === connection"></option>
                        </template>
                    </x-driver-check.select>
                </div>

                <div class="dc-toolbar__grow !min-w-[170px]">
                    <x-driver-check.search model="search" :placeholder="__('driver_check.security_bot.inbox.search')" debounce="300ms" />
                </div>

                <div class="dc-toolbar__end">
                    <span class="inline-flex items-center gap-1.5 text-[11.5px] text-gray-400"><span class="dc-live"></span><span x-text="t.inbox.live"></span></span>
                </div>
            </div>

            <p x-show="rows.length === 0" class="dc-none">{{ __('driver_check.security_bot.inbox.empty') }}</p>

            <div x-show="rows.length > 0">
                <x-driver-check.table min="820px">
                    <thead>
                        <tr>
                            <th class="w-[150px]">{{ __('driver_check.security_bot.inbox.time') }}</th>
                            <th class="w-[150px]">{{ __('driver_check.security_bot.inbox.type') }}</th>
                            <th class="w-[170px]">{{ __('driver_check.security_bot.inbox.profile') }}</th>
                            <th class="w-[230px]">{{ __('driver_check.security_bot.inbox.chat') }}</th>
                            <th>{{ __('driver_check.security_bot.inbox.text') }}</th>
                        </tr>
                    </thead>
                    <template x-for="row in rows" :key="row.id">
                        <tbody>
                            <tr data-click x-on:click="toggleRow(row)" :aria-expanded="opened === row.id">
                                <td class="whitespace-nowrap text-[12.5px] tabular-nums text-gray-500" x-text="time(row.created_at)"></td>
                                <td>
                                    <span class="dc-tag" :data-tone="typeTone(row)" x-text="typeLabel(row)"></span>
                                    <span x-show="row.deleted_at" class="dc-tag ml-1" data-tone="bad" :title="time(row.deleted_at)" x-text="t.inbox.deleted_tag"></span>
                                </td>
                                <td class="truncate text-[12.5px] text-gray-600 dark:text-gray-300" x-text="row.profile || '—'"></td>
                                <td class="text-[12.5px]">
                                    <p class="truncate text-gray-800 dark:text-gray-200" x-text="rowWho(row)"></p>
                                </td>
                                <td class="dc-break text-[13px] text-gray-900 dark:text-gray-100">
                                    <p class="line-clamp-3 whitespace-pre-line" :class="row.deleted_at && 'text-gray-500 line-through decoration-gray-300'" x-text="rowText(row)"></p>
                                    <div x-show="rowTags(row).length > 0" class="mt-1 flex flex-wrap gap-1">
                                        <template x-for="tag in rowTags(row)" :key="tag.text">
                                            <span class="dc-tag" :data-tone="tag.tone" x-text="tag.text"></span>
                                        </template>
                                    </div>
                                    <template x-if="noticeState(row)">
                                        <div class="mt-1 flex flex-wrap items-center gap-2 text-[12px]">
                                            <span class="dc-tag" :data-tone="noticeState(row).tone" x-text="noticeState(row).text"></span>
                                            <span x-show="noticeState(row).error" class="text-error-600 dark:text-error-400" x-text="noticeState(row).error"></span>
                                            <button type="button" x-show="noticeState(row).again" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click.stop="resend(row)" :disabled="busy" x-text="t.inbox.resend"></button>
                                        </div>
                                    </template>
                                </td>
                            </tr>
                            <tr x-show="opened === row.id" x-cloak>
                                <td colspan="5" class="bg-gray-25 dark:bg-white/[0.02]">
                                    <p class="mb-1.5 text-[11.5px] font-medium uppercase tracking-wide text-gray-400">{{ __('driver_check.security_bot.inbox.payload') }}</p>
                                    <pre class="max-h-[420px] overflow-auto whitespace-pre-wrap break-all rounded-lg bg-white p-3 text-[11.5px] leading-relaxed text-gray-700 ring-1 ring-gray-100 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800" x-text="payloads[row.id] ?? '…'"></pre>
                                </td>
                            </tr>
                        </tbody>
                    </template>
                </x-driver-check.table>
            </div>

            <x-slot:foot>
                <span x-text="t.inbox.shown.replace(':n', number(rows.length))"></span>
            </x-slot:foot>
        </x-driver-check.block>
        @endif

    </x-driver-check.shell>
</div>

@endsection
