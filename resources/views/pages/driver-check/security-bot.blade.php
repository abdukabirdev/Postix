@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.security_' . $page))

{{--
    The profile bot (Zanjeer Security): a bot people add to their own
    Telegram profile, getting every message of its private chats. One view,
    one page of it each ($page): connection, profiles, inbox. The data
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
            payload: @js(route('api.telegram.security-bot.inbox.show', '__ID__')),
            notice: @js(route('api.telegram.security-bot.inbox.notice', '__ID__')),
            options: @js(route('api.telegram.security-bot.options')),
        },
        translations: @js(__('driver_check.security_bot')),
    })"
>
    <x-driver-check.shell>

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.security_' . $page)"
            :description="__('driver_check.security_bot.description.' . $page)"
        >
            @if ($page !== 'connection')
                <x-slot:actions>
                    <x-driver-check.button
                        size="icon"
                        x-on:click="loadStages(['bot', '{{ $page === 'inbox' ? 'inbox' : 'profiles' }}'])"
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
                        <input type="checkbox" class="peer sr-only" :checked="bot.enabled" :disabled="busy" x-on:change="toggle()">
                        <span class="{{ $toggleTrack }}"></span>
                        <span class="{{ $toggleKnob }}"></span>
                    </span>
                </label>
            </div>
        </div>

        {{-- The numbers --}}
        <div class="dc-stats" x-show="bot.connected" x-cloak>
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
                    <p class="mt-0.5 break-all text-[11.5px] text-gray-400">{{ __('driver_check.security_bot.bot.webhook_hint', ['url' => \App\Application\Telegram\SecurityBot\SecurityBotService::webhookUrl()]) }}</p>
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
                            <span class="mt-0.5 block text-[12.5px] text-gray-500">{{ __('driver_check.security_bot.notices.' . $option . '_hint') }}</span>
                        </span>
                        <span class="relative mt-0.5 inline-flex h-6 w-10 shrink-0 items-center">
                            <input type="checkbox" class="peer sr-only" x-model="options.{{ $option }}" :disabled="busy" x-on:change="saveOptions()">
                            <span class="{{ $toggleTrack }}"></span>
                            <span class="{{ $toggleKnob }}"></span>
                        </span>
                    </label>
                @endforeach
                <p class="border-t border-gray-100 pt-3 text-[12px] text-gray-400 dark:border-gray-800">{{ __('driver_check.security_bot.notices.note') }}</p>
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
                                    <div class="mt-1 flex gap-2 text-[12px]">
                                        <button type="button" x-show="['pending', 'denied'].includes(row.access)" class="font-medium text-brand-600 hover:underline dark:text-brand-400" x-on:click="setAccess(row, true)" :disabled="busy" x-text="t.profiles.allow"></button>
                                        <button type="button" x-show="['pending', 'operator', 'allowed'].includes(row.access)" class="font-medium text-gray-500 hover:text-error-600 hover:underline" x-on:click="setAccess(row, false)" :disabled="busy" x-text="t.profiles.deny"></button>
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
