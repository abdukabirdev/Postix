@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_broadcast'))

{{--
    A mailing of a bot to its people (the owner, 12-21: "кнопка для массовой
    отправки рекламы всем пользователям, как делают другие боты"). One view
    in each bot's section ($bot: sender / security). The data comes from
    /api/telegram/bot-broadcasts (BotBroadcastController); the bot's own
    minute command sends (BotBroadcasts).
--}}

@section('content')

<div
    x-data="dcBotBroadcast({
        bot: @js($bot),
        endpoints: {
            index: @js(route('api.telegram.bot-broadcasts')),
            store: @js(route('api.telegram.bot-broadcasts.store')),
            update: @js(route('api.telegram.bot-broadcasts.update', ['broadcast' => '__ID__'])),
            destroy: @js(route('api.telegram.bot-broadcasts.destroy', ['broadcast' => '__ID__'])),
            media: @js(route('api.telegram.bot-broadcasts.media', ['broadcast' => '__ID__'])),
            test: @js(route('api.telegram.bot-broadcasts.test', ['broadcast' => '__ID__'])),
            start: @js(route('api.telegram.bot-broadcasts.start', ['broadcast' => '__ID__'])),
            state: @js(route('api.telegram.bot-broadcasts.state', ['broadcast' => '__ID__'])),
            takeBack: @js(route('api.telegram.bot-broadcasts.take-back', ['broadcast' => '__ID__'])),
        },
        translations: @js(__('driver_check.bot_broadcast')),
    })"
>
    <x-driver-check.shell class="dc-calm">

        <x-driver-check.page-header
            :title="__('driver_check.tree.pages.' . $bot . '_broadcast')"
            :description="__('driver_check.bot_broadcast.description.' . $bot)"
            fold
        />

        {{-- The message --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300"><x-driver-check.icon name="mail" class="h-[18px] w-[18px]" /></span>
                <div class="flex-1">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ __('driver_check.bot_broadcast.compose') }}
                        <span x-show="draft.id" x-cloak class="ml-1 text-gray-400" x-text="'#' + draft.id"></span>
                    </h2>
                </div>
                <x-driver-check.button size="sm" icon="plus" x-show="draft.id" x-cloak x-on:click="fresh()">{{ __('driver_check.bot_broadcast.new') }}</x-driver-check.button>
            </div>

            <form class="flex flex-col gap-4 p-5" x-on:submit.prevent="start()" autocomplete="off">
                <x-driver-check.field :label="__('driver_check.bot_broadcast.text')" :hint="__('driver_check.bot_broadcast.text_hint')">
                    <textarea
                        x-model="draft.text"
                        rows="7"
                        :maxlength="textMax()"
                        class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 outline-none transition focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                    ></textarea>
                    <p class="mt-1 text-right text-[11.5px] tabular-nums text-gray-400" x-text="textCount()"></p>
                </x-driver-check.field>

                <div class="grid gap-4 lg:grid-cols-3">
                    <x-driver-check.field :label="__('driver_check.bot_broadcast.file')" :hint="__('driver_check.bot_broadcast.file_hint')">
                        <input type="file" x-ref="file" x-on:change="pickFile($event)" class="block w-full text-[13px] text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-[13px] file:font-medium dark:text-gray-300 dark:file:bg-white/[0.08] dark:file:text-gray-200">
                        <p x-show="draft.media_kind && !file" x-cloak class="mt-1.5 flex items-center gap-2 text-[12.5px] text-gray-600 dark:text-gray-300">
                            <span class="dc-tag" x-text="t.media[draft.media_kind]"></span>
                            <span class="truncate" x-text="draft.media_name"></span>
                        </p>
                        <button type="button" x-show="draft.media_kind || file" x-cloak class="mt-1 text-[12px] font-medium text-error-600 hover:underline" x-on:click="removeFile()" x-text="t.file_remove"></button>
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_broadcast.button_text')">
                        <x-driver-check.input x-model="draft.button_text" maxlength="64" />
                    </x-driver-check.field>
                    <x-driver-check.field :label="__('driver_check.bot_broadcast.button_url')">
                        <x-driver-check.input type="url" x-model="draft.button_url" maxlength="500" placeholder="https://" />
                    </x-driver-check.field>
                </div>

                {{-- To whom --}}
                <div>
                    <p class="mb-1.5 text-[12px] font-semibold text-gray-600 dark:text-gray-400">{{ __('driver_check.bot_broadcast.audience') }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        <template x-for="option in audienceList()" :key="option.value">
                            <button
                                type="button"
                                class="rounded-full border px-3 py-1 text-[12.5px] font-medium transition"
                                :class="draft.audience === option.value
                                    ? 'border-brand-500 bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300'
                                    : 'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'"
                                x-on:click="draft.audience = option.value"
                            >
                                <span x-text="option.label"></span>
                                <span class="ml-1 tabular-nums text-gray-400" x-text="number(option.count)"></span>
                            </button>
                        </template>
                    </div>
                    <p class="mt-1.5 text-[12px] text-gray-500">{{ __('driver_check.bot_broadcast.audience_hint') }}</p>

                    {{-- The ones picked by hand --}}
                    <div x-show="draft.audience === 'chosen'" x-cloak class="mt-3 rounded-xl border border-gray-200 dark:border-gray-800">
                        <div class="flex flex-wrap items-center gap-3 border-b border-gray-100 px-3 py-2 dark:border-gray-800">
                            <span class="text-[12.5px] font-semibold text-gray-700 dark:text-gray-200" x-text="t.picked.replace(':count', chosenIds.length)"></span>
                            <div class="ml-auto w-full sm:w-64">
                                <x-driver-check.input type="search" x-model.debounce.200ms="pickSearch" :placeholder="__('driver_check.bot_broadcast.search')" />
                            </div>
                        </div>
                        <div class="max-h-72 overflow-y-auto p-1">
                            <template x-for="row in pickable" :key="row.id">
                                <label class="flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-[13px] hover:bg-gray-50 dark:hover:bg-white/[0.04]">
                                    <input type="checkbox" class="h-4 w-4 rounded border-gray-300" x-model="chosen[row.id]">
                                    <span class="truncate text-gray-900 dark:text-gray-100" x-text="person(row)"></span>
                                    <span class="text-[11.5px] text-gray-400" x-text="row.username ? '@' + row.username : 'ID ' + row.id"></span>
                                </label>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <x-driver-check.button type="submit" variant="primary" icon="send" ::disabled="busy">{{ __('driver_check.bot_broadcast.start') }}</x-driver-check.button>
                    <x-driver-check.button x-on:click="test()" ::disabled="busy || !admin" :title="__('driver_check.bot_broadcast.test_hint')">{{ __('driver_check.bot_broadcast.test') }}</x-driver-check.button>
                    <x-driver-check.button variant="ghost" x-on:click="saveDraft()" ::disabled="busy">{{ __('driver_check.bot_broadcast.save') }}</x-driver-check.button>
                    <span x-show="stages.main.loaded && !admin" x-cloak class="text-[12px] text-gray-500">{{ __('driver_check.bot_broadcast.no_admin') }}</span>
                </div>
            </form>
        </x-driver-check.surface>

        {{-- The mailings --}}
        <x-driver-check.block :title="__('driver_check.bot_broadcast.list')" stage="main" count="broadcasts.length">
            <p x-show="stages.main.loaded && broadcasts.length === 0" x-cloak class="dc-none" x-text="t.empty"></p>

            <div x-show="broadcasts.length > 0" x-cloak class="divide-y divide-gray-100 dark:divide-gray-800">
                <template x-for="one in broadcasts" :key="one.id">
                    <div class="flex flex-col gap-2 px-5 py-4">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-[12px] tabular-nums text-gray-400" x-text="'#' + one.id"></span>
                            <span class="dc-tag" :data-tone="statusTone(one)" x-text="t.statuses[one.status] ?? one.status"></span>
                            <span class="dc-tag" x-text="t.audiences[one.audience] ?? one.audience"></span>
                            <span class="text-[12px] tabular-nums text-gray-500" x-text="time(one.started_at || one.created_at)"></span>
                            <div class="ml-auto flex flex-wrap gap-1.5">
                                <template x-if="one.status === 'draft'">
                                    <div class="flex gap-1.5">
                                        <x-driver-check.button size="sm" x-on:click="edit(one)" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.edit') }}</x-driver-check.button>
                                        <x-driver-check.button size="sm" variant="ghost" x-on:click="act(one, 'delete')" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.delete') }}</x-driver-check.button>
                                    </div>
                                </template>
                                <x-driver-check.button size="sm" icon="pause" x-show="one.status === 'sending'" x-on:click="act(one, 'pause')" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.pause') }}</x-driver-check.button>
                                <x-driver-check.button size="sm" icon="play" x-show="one.status === 'paused'" x-on:click="act(one, 'resume')" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.resume') }}</x-driver-check.button>
                                <x-driver-check.button size="sm" icon="stop" x-show="one.status === 'sending' || one.status === 'paused'" x-on:click="act(one, 'cancel')" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.cancel') }}</x-driver-check.button>
                                <x-driver-check.button size="sm" variant="ghost" icon="trash" x-show="one.can_take_back" x-on:click="act(one, 'take_back')" ::disabled="busy">{{ __('driver_check.bot_broadcast.actions.take_back') }}</x-driver-check.button>
                            </div>
                        </div>

                        <p class="text-[13px] leading-relaxed text-gray-800 dark:text-gray-200" x-text="preview(one)"></p>

                        <template x-if="one.status !== 'draft'">
                            <div class="flex flex-col gap-1">
                                <div class="h-1.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.06]">
                                    <div class="h-full rounded-full bg-brand-500 transition-all" :style="`width: ${progress(one)}%`"></div>
                                </div>
                                <p class="text-[12px] tabular-nums text-gray-500" x-text="line(one)"></p>
                            </div>
                        </template>

                        <p x-show="one.error" x-cloak class="text-[12px] text-error-600" x-text="one.error"></p>
                    </div>
                </template>
            </div>
        </x-driver-check.block>

    </x-driver-check.shell>
</div>

@endsection
