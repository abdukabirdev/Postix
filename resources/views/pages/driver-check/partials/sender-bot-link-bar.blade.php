{{-- A day / an hour of the links page: the opens as a bar ($rows: the list, $row: the line), then on to Telegram and people. --}}
<td class="min-w-[160px]">
    <div class="flex items-center gap-2">
        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.07]">
            <div class="h-full rounded-full bg-brand-500" :style="`width: ${bar({{ $row }}.opens, most({{ $rows }}, 'opens'))}`"></div>
        </div>
        <span class="w-10 text-right text-[12px] tabular-nums text-gray-700 dark:text-gray-200" x-text="number({{ $row }}.opens)"></span>
    </div>
</td>
<td class="dc-num"><span x-text="{{ $row }}.gone ? number({{ $row }}.gone) : '—'"></span> <span x-show="{{ $row }}.gone" class="text-[11px] text-gray-400" x-text="linkShare({{ $row }})"></span></td>
<td class="dc-num" x-text="{{ $row }}.people ? number({{ $row }}.people) : '—'"></td>
