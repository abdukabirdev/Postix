{{-- The number cells of a links table row (`row`), under sender-bot-link-heads. --}}
<td class="dc-num" x-text="number(row.opens)"></td>
<td class="dc-num"><span x-text="number(row.gone)"></span> <span class="text-[11px] text-gray-400" x-text="linkShare(row)"></span></td>
<td class="dc-num" x-text="number(row.people)"></td>
<td class="whitespace-nowrap tabular-nums text-gray-600 dark:text-gray-300" x-text="row.last_at ? time(row.last_at) : '—'"></td>
