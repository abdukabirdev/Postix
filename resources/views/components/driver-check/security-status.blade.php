{{--
    Zanjeer Security: a person's status, changed by hand (the owner, 12-19) -
    allowed, waits for the payment, denied, ban. For every profile of the
    person. `profile`: the Alpine expression of the profile id the request
    goes to (row.id on Профили, row.profile_id on Пользователи).
--}}
@props(['profile' => 'row.id'])

<select
    class="mt-1 block rounded-lg border border-gray-300 bg-white px-2 py-1 text-[12.5px] text-gray-800 disabled:opacity-60 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
    :disabled="busy || !{{ $profile }}"
    x-effect="$el.value = row.status ?? ''"
    x-on:change="setStatus({{ $profile }}, row, $event)"
    :title="row.status_manual ? @js(__('driver_check.security_bot.profiles.status_manual')) : ''"
>
    <option value="" disabled x-text="statusAuto(row)"></option>
    @foreach (\App\Application\Telegram\SecurityBot\SecurityBotAccess::STATUSES as $status)
        <option value="{{ $status }}">{{ __('driver_check.security_bot.profiles.statuses.' . $status) }}</option>
    @endforeach
</select>
