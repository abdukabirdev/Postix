@extends('layouts.driver-check')

@section('title', __('driver_check.tree.pages.' . $bot . '_broadcast'))

{{--
    A mailing of a bot to its people (the owner, 12-21: "кнопка для массовой
    отправки рекламы всем пользователям, как делают другие боты"). One view
    in each bot's section ($bot: sender / security). The data comes from
    /api/telegram/bot-broadcasts (BotBroadcastController); the bot's own
    minute command sends (BotBroadcasts).

    12-21 later ("нужно настройка, а потом внизу визуально как будет
    выглядеть в стиле Telegram; файл; без «null», если нет подписи; кнопки:
    сколько, цвет, рядом"): the settings in four steps, then the message
    drawn as Telegram shows it, then the mailings.
--}}

@section('content')

@php
    $step = 'flex items-center gap-2 text-[11.5px] font-semibold uppercase tracking-[0.08em] text-gray-600 dark:text-gray-400';
    $stepNo = 'flex h-5 w-5 items-center justify-center rounded-full bg-gray-900 text-[11px] font-bold text-white dark:bg-white dark:text-gray-900';
    $mini = 'h-8 w-full min-w-0 rounded-md border border-gray-200 bg-white px-2 text-[13px] text-gray-900 outline-none transition focus:border-brand-500 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white';
@endphp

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

        {{-- The message: the settings --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300"><x-driver-check.icon name="mail" class="h-[18px] w-[18px]" /></span>
                <div class="flex-1">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ __('driver_check.bot_broadcast.compose') }}
                        <span x-show="draft.id" x-cloak class="ml-1 text-gray-400" x-text="'#' + draft.id"></span>
                    </h2>
                    <p class="mt-0.5 text-[12px] text-gray-500">{{ __('driver_check.bot_broadcast.compose_hint') }}</p>
                </div>
                <x-driver-check.button size="sm" icon="plus" x-show="draft.id" x-cloak x-on:click="fresh()">{{ __('driver_check.bot_broadcast.new') }}</x-driver-check.button>
            </div>

            <form class="flex flex-col divide-y divide-gray-100 dark:divide-gray-800" x-on:submit.prevent="start()" autocomplete="off">

                {{-- 1. The words --}}
                <section class="flex flex-col gap-2 px-5 py-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="{{ $step }}"><span class="{{ $stepNo }}">1</span>{{ __('driver_check.bot_broadcast.text') }}</p>
                        <div class="flex flex-wrap items-center gap-0.5 rounded-lg border border-gray-200 bg-gray-50 p-0.5 dark:border-gray-700 dark:bg-white/[0.03]">
                            @foreach (['b' => '<b>B</b>', 'i' => '<i>I</i>', 'u' => '<u>U</u>', 's' => '<s>S</s>', 'code' => '<span class="font-mono text-[11px]">&lt;/&gt;</span>', 'spoiler' => '<span class="rounded bg-gray-400/60 px-1 text-[10px]">▒▒</span>', 'quote' => '❝', 'link' => '🔗'] as $kind => $face)
                                <button type="button" class="flex h-7 min-w-7 items-center justify-center rounded-md px-1.5 text-[13px] text-gray-700 transition hover:bg-white hover:shadow-sm dark:text-gray-200 dark:hover:bg-white/[0.08]" x-on:mousedown.prevent x-on:click="format('{{ $kind }}')" title="{{ __('driver_check.bot_broadcast.format.' . $kind) }}">{!! $face !!}</button>
                            @endforeach
                        </div>
                    </div>
                    <textarea
                        x-ref="text"
                        x-model="draft.text"
                        rows="6"
                        :maxlength="textMax()"
                        placeholder="{{ __('driver_check.bot_broadcast.text_placeholder') }}"
                        class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 font-mono text-[13px] leading-relaxed text-gray-900 outline-none transition focus:border-brand-500 focus:ring-[3px] focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                    ></textarea>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11.5px] text-gray-400">
                        <span>{{ __('driver_check.bot_broadcast.text_hint') }}</span>
                        <span class="tabular-nums" x-text="textCount()"></span>
                    </div>
                </section>

                {{-- 2. The file --}}
                <section class="flex flex-col gap-2 px-5 py-4">
                    <p class="{{ $step }}"><span class="{{ $stepNo }}">2</span>{{ __('driver_check.bot_broadcast.file') }} <span class="font-normal normal-case tracking-normal text-gray-400">· {{ __('driver_check.bot_broadcast.file_hint') }}</span></p>
                    <input type="file" x-ref="file" class="hidden" x-on:change="pickFile($event)">

                    <template x-if="!previewKind">
                        <button
                            type="button"
                            class="flex items-center justify-center gap-3 rounded-xl border-2 border-dashed border-gray-200 px-4 py-5 text-[13px] text-gray-500 transition hover:border-brand-400 hover:text-brand-700 dark:border-gray-700 dark:hover:text-brand-300"
                            x-on:click="$refs.file.click()"
                            x-on:dragover.prevent
                            x-on:drop.prevent="dropped($event)"
                        >
                            <x-driver-check.icon name="upload" class="h-5 w-5" />
                            <span>{{ __('driver_check.bot_broadcast.file_drop') }}</span>
                        </button>
                    </template>

                    <template x-if="previewKind">
                        <div class="flex items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-gray-700 dark:bg-white/[0.03]">
                            <template x-if="previewKind === 'photo' && previewUrl">
                                <img :src="previewUrl" alt="" class="h-11 w-11 shrink-0 rounded-lg object-cover">
                            </template>
                            <span x-show="previewKind !== 'photo' || !previewUrl" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-brand-500 text-lg text-white" x-text="previewKind === 'video' ? '▶' : '📄'"></span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[13px] font-medium text-gray-900 dark:text-white" x-text="previewName"></p>
                                <p class="text-[12px] text-gray-500"><span x-text="t.media[previewKind]"></span><span x-show="previewSize" x-text="' · ' + previewSize"></span></p>
                            </div>
                            <x-driver-check.button size="sm" variant="ghost" x-on:click="$refs.file.click()">{{ __('driver_check.bot_broadcast.file_change') }}</x-driver-check.button>
                            <x-driver-check.button size="sm" variant="ghost" icon="trash" x-on:click="removeFile()">{{ __('driver_check.bot_broadcast.file_remove') }}</x-driver-check.button>
                        </div>
                    </template>
                </section>

                {{-- 3. The buttons, in rows --}}
                <section class="flex flex-col gap-2.5 px-5 py-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="{{ $step }}"><span class="{{ $stepNo }}">3</span>{{ __('driver_check.bot_broadcast.buttons.title') }}</p>
                        <span class="text-[11.5px] text-gray-400">{{ __('driver_check.bot_broadcast.buttons.hint') }}</span>
                    </div>

                    <template x-for="(row, r) in draft.buttons" :key="r">
                        <div class="rounded-xl border border-gray-200 bg-gray-50/60 p-2.5 dark:border-gray-700 dark:bg-white/[0.02]">
                            <div class="mb-2 flex items-center justify-between text-[11.5px] font-medium text-gray-500">
                                <span x-text="t.buttons.row.replace(':n', r + 1)"></span>
                                <button type="button" class="font-medium text-brand-600 hover:underline disabled:opacity-40 dark:text-brand-400" x-on:click="addBeside(r)" :disabled="!canRowMax(r)" x-text="'+ ' + t.buttons.add_beside"></button>
                            </div>
                            <div class="grid gap-2" :style="`grid-template-columns: repeat(${Math.min(row.length, 3)}, minmax(0, 1fr))`">
                                <template x-for="(button, b) in row" :key="b">
                                    <div class="flex flex-col gap-1.5 rounded-lg border border-gray-200 bg-white p-2 dark:border-gray-700 dark:bg-gray-950">
                                        <div class="flex items-center gap-1.5">
                                            <input type="text" x-model="button.text" maxlength="64" :placeholder="t.buttons.text" class="{{ $mini }} font-medium">
                                            <button type="button" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md text-gray-400 hover:bg-error-50 hover:text-error-600 dark:hover:bg-error-500/10" x-on:click="removeButton(r, b)" :title="t.buttons.remove">✕</button>
                                        </div>
                                        <input type="url" x-model="button.url" maxlength="500" placeholder="https://" class="{{ $mini }} font-mono text-[12px]">
                                        <div class="flex items-center justify-between gap-2">
                                            <div class="flex items-center gap-1">
                                                @foreach (['' => 'bg-gray-300 dark:bg-gray-600', 'primary' => 'bg-[#3390ec]', 'success' => 'bg-[#31b545]', 'danger' => 'bg-[#e53935]'] as $style => $dot)
                                                    <button
                                                        type="button"
                                                        class="h-5 w-5 rounded-full {{ $dot }} ring-offset-2 transition dark:ring-offset-gray-950"
                                                        :class="(button.style || '') === '{{ $style }}' ? 'ring-2 ring-gray-900 dark:ring-white' : 'opacity-70 hover:opacity-100'"
                                                        x-on:click="button.style = '{{ $style }}'"
                                                        title="{{ __('driver_check.bot_broadcast.buttons.colors.' . ($style ?: 'default')) }}"
                                                    ></button>
                                                @endforeach
                                            </div>
                                            <div class="flex items-center gap-0.5 text-[11px]">
                                                <button type="button" x-show="r > 0 || b > 0" class="rounded px-1.5 py-0.5 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:hover:bg-white/[0.06] dark:hover:text-gray-200" x-on:click="moveRow(r, b, b > 0 ? 'down' : 'up')" :title="b > 0 ? t.buttons.own_row : t.buttons.up_row" x-text="b > 0 ? '↓' : '↑'"></button>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    <div class="flex flex-wrap items-center gap-2">
                        <x-driver-check.button size="sm" icon="plus" x-on:click="addRow()" ::disabled="draft.buttons.length >= 10">{{ __('driver_check.bot_broadcast.buttons.add_row') }}</x-driver-check.button>
                        <span x-show="draft.buttons.length === 0" class="text-[12px] text-gray-400">{{ __('driver_check.bot_broadcast.buttons.none') }}</span>
                    </div>
                </section>

                {{-- 4. To whom --}}
                <section class="flex flex-col gap-2 px-5 py-4">
                    <p class="{{ $step }}"><span class="{{ $stepNo }}">4</span>{{ __('driver_check.bot_broadcast.audience') }}</p>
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
                    <p class="text-[12px] text-gray-500">{{ __('driver_check.bot_broadcast.audience_hint') }}</p>

                    {{-- The ones picked by hand --}}
                    <div x-show="draft.audience === 'chosen'" x-cloak class="mt-1 rounded-xl border border-gray-200 dark:border-gray-800">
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
                </section>

                <div class="flex flex-wrap items-center gap-2 bg-gray-50/70 px-5 py-3.5 dark:bg-white/[0.02]">
                    <x-driver-check.button type="submit" variant="primary" icon="send" ::disabled="busy">{{ __('driver_check.bot_broadcast.start') }}</x-driver-check.button>
                    <x-driver-check.button x-on:click="test()" ::disabled="busy || !admin" :title="__('driver_check.bot_broadcast.test_hint')">{{ __('driver_check.bot_broadcast.test') }}</x-driver-check.button>
                    <x-driver-check.button variant="ghost" x-on:click="saveDraft()" ::disabled="busy">{{ __('driver_check.bot_broadcast.save') }}</x-driver-check.button>
                    <span x-show="stages.main.loaded && !admin" x-cloak class="text-[12px] text-gray-500">{{ __('driver_check.bot_broadcast.no_admin') }}</span>
                </div>
            </form>
        </x-driver-check.surface>

        {{-- The message as Telegram shows it --}}
        <x-driver-check.surface class="overflow-hidden">
            <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-3 dark:border-gray-800">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('driver_check.bot_broadcast.preview.title') }}</h2>
                <span class="text-[11.5px] text-gray-400">{{ __('driver_check.bot_broadcast.preview.hint') }}</span>
            </div>

            <div class="flex justify-center bg-gray-100 p-4 sm:p-6 dark:bg-black/40">
                <div class="w-full max-w-[440px] overflow-hidden rounded-2xl shadow-xl ring-1 ring-black/5">
                    {{-- The chat's head --}}
                    <div class="flex items-center gap-3 bg-white px-4 py-2.5 dark:bg-[#17212b]">
                        <span class="text-[#3390ec]">‹</span>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-[#72d5fd] to-[#2a9ef1] text-[15px] font-semibold text-white" x-text="botLetter()"></span>
                        <div class="min-w-0 flex-1 leading-tight">
                            <p class="truncate text-[14.5px] font-semibold text-gray-900 dark:text-white" x-text="botName()"></p>
                            <p class="text-[12.5px] text-gray-500 dark:text-[#708499]">{{ __('driver_check.bot_broadcast.preview.bot') }}</p>
                        </div>
                    </div>

                    {{-- The chat --}}
                    <div class="relative min-h-[260px] px-3 py-4" style="background: linear-gradient(160deg, #cfe6c0 0%, #a9d3a7 35%, #b4dcc6 65%, #d8e7b8 100%);">
                        <div class="pointer-events-none absolute inset-0 hidden dark:block" style="background: linear-gradient(160deg, #0e1621 0%, #13202d 50%, #0e1621 100%);"></div>

                        <div class="relative flex flex-col items-start gap-1">
                            <p x-show="previewEmpty" class="mx-auto my-16 rounded-full bg-black/20 px-3 py-1 text-[12.5px] text-white">{{ __('driver_check.bot_broadcast.preview.empty') }}</p>

                            <template x-if="!previewEmpty">
                                <div class="flex w-[86%] flex-col gap-1">
                                    {{-- The bubble --}}
                                    <div class="relative overflow-hidden rounded-2xl rounded-bl-md bg-white shadow-sm dark:bg-[#182533]">
                                        {{-- The file --}}
                                        <template x-if="previewKind === 'photo'">
                                            <div class="bg-black/5">
                                                <img x-show="previewUrl" :src="previewUrl" alt="" class="block max-h-[360px] w-full object-cover">
                                                <div x-show="!previewUrl" class="flex h-44 items-center justify-center text-4xl text-gray-400">🖼</div>
                                            </div>
                                        </template>
                                        <template x-if="previewKind === 'video'">
                                            <div class="relative bg-black">
                                                <video x-show="previewUrl" :src="previewUrl" muted playsinline preload="metadata" class="block max-h-[360px] w-full object-cover"></video>
                                                <div x-show="!previewUrl" class="h-44"></div>
                                                <span class="absolute left-1/2 top-1/2 flex h-12 w-12 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-black/50 text-xl text-white">▶</span>
                                            </div>
                                        </template>
                                        <template x-if="previewKind === 'document'">
                                            <div class="flex items-center gap-3 px-3 pt-3" :class="draft.text.trim() === '' && 'pb-3'">
                                                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[#3390ec] text-white">
                                                    <x-driver-check.icon name="download" class="h-5 w-5" />
                                                </span>
                                                <div class="min-w-0">
                                                    <p class="truncate text-[14px] font-medium text-gray-900 dark:text-white" x-text="previewName"></p>
                                                    <p class="text-[12.5px] text-gray-500 dark:text-[#708499]" x-text="previewSize || t.media.document"></p>
                                                </div>
                                            </div>
                                        </template>

                                        {{-- The words (none - no caption at all) and the time --}}
                                        <div class="relative px-3 pb-1.5 pt-2" :class="draft.text.trim() === '' && previewKind !== 'document' ? 'absolute bottom-1 right-1 !p-0' : ''">
                                            <div
                                                x-show="draft.text.trim() !== ''"
                                                class="whitespace-pre-wrap break-words text-[14.5px] leading-[1.4] text-gray-900 dark:text-white [&_a]:text-[#168acd] [&_a]:no-underline dark:[&_a]:text-[#6ab3f3] [&_blockquote]:my-1 [&_blockquote]:rounded-md [&_blockquote]:border-l-[3px] [&_blockquote]:border-[#3390ec] [&_blockquote]:bg-[#3390ec]/10 [&_blockquote]:px-2 [&_blockquote]:py-1 [&_code]:rounded [&_code]:bg-black/[0.06] [&_code]:px-1 [&_code]:font-mono [&_code]:text-[13px] dark:[&_code]:bg-white/10 [&_pre]:rounded-md [&_pre]:bg-black/[0.06] [&_pre]:p-2 [&_pre]:font-mono [&_pre]:text-[13px] [&_.tg-spoiler]:rounded [&_.tg-spoiler]:bg-gray-400/70 [&_.tg-spoiler]:text-transparent [&_.tg-spoiler]:transition hover:[&_.tg-spoiler]:bg-transparent hover:[&_.tg-spoiler]:text-inherit"
                                                x-html="previewHtml"
                                            ></div>
                                            <p class="float-right -mb-0.5 ml-2 mt-0.5 text-[11.5px]" :class="draft.text.trim() === '' && previewKind !== 'document' ? 'rounded-full bg-black/40 px-1.5 text-white' : 'text-gray-400 dark:text-[#6d7f8f]'" x-text="clock"></p>
                                            <div class="clear-both"></div>
                                        </div>
                                    </div>

                                    {{-- The buttons: rows, colours, the link mark --}}
                                    <template x-for="(row, r) in cleanRows()" :key="'p' + r">
                                        <div class="flex gap-1">
                                            <template x-for="(button, b) in row" :key="'p' + r + '-' + b">
                                                <a
                                                    :href="/^(https?:|tg:)/i.test(button.url) ? button.url : null"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="relative flex min-h-[38px] min-w-0 flex-1 items-center justify-center rounded-lg px-3 py-1.5 text-center text-[13.5px] font-medium text-white backdrop-blur-sm transition hover:brightness-110"
                                                    :class="{
                                                        'bg-black/25 dark:bg-white/[0.08]': !button.style,
                                                        'bg-[#3390ec]': button.style === 'primary',
                                                        'bg-[#31b545]': button.style === 'success',
                                                        'bg-[#e53935]': button.style === 'danger',
                                                    }"
                                                >
                                                    <span class="truncate" x-text="button.text || '…'"></span>
                                                    <span class="absolute right-1.5 top-1 text-[9px] opacity-80">↗</span>
                                                </a>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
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
