{{-- The number columns of a links table (sender bot, links page): a press on one sorts by it. --}}
@foreach (['opens', 'gone', 'people', 'last_at'] as $sortKey)
    <th @class(['dc-num' => $sortKey !== 'last_at'])>
        <button type="button" x-on:click.stop="sortLinks('{{ $sortKey }}')" class="inline-flex items-center gap-1 uppercase hover:text-gray-900 dark:hover:text-white">
            {{ __('driver_check.sender_bot.links.cols.' . ($sortKey === 'last_at' ? 'last' : $sortKey)) }}
            <span class="text-[10px]" x-text="linkSortMark('{{ $sortKey }}')"></span>
        </button>
    </th>
@endforeach
