/*
|--------------------------------------------------------------------------
| People of the base: when they were online, when they wrote
|--------------------------------------------------------------------------
|
| One person is one row of telegram_scraped_users whichever page lists them
| (Contacts, Group invites > People, Join group > People), and what Telegram
| told of them (last_seen_at, seen_status, last_posted_at - PeopleActivity)
| is shown the same way on every one. The words are
| driver_check.invites.activity.
|
*/

const pad = (n) => String(n).padStart(2, '0');

/* 12:40 today, 29.10 12:40 another day. */
export function shortTime(iso) {
    const date = new Date(iso);

    if (!iso || Number.isNaN(date.getTime())) {
        return '';
    }

    const clock = `${pad(date.getHours())}:${pad(date.getMinutes())}`;

    return date.toDateString() === new Date().toDateString()
        ? clock
        : `${pad(date.getDate())}.${pad(date.getMonth() + 1)} ${clock}`;
}

/**
 * When they were online: "в сети", "был в сети 29.10 12:40", "был недавно",
 * "давно не был"... Empty when nothing is known.
 *
 * @param {object} row  last_seen_at, seen_status
 * @param {object} a    driver_check.invites.activity
 */
export function seenText(row, a) {
    const status = row.seen_status;

    /* A moment told (offline), or an old row with the time and no kind. */
    if (row.last_seen_at && (status === 'offline' || !status)) {
        return a.seen_at.replace(':time', shortTime(row.last_seen_at));
    }

    return status ? (a.seen?.[status] ?? status) : '';
}

/** "писал 29.10 12:40", empty when no message of theirs was seen. */
export function postedText(row, a) {
    return row.last_posted_at ? a.posted.replace(':time', shortTime(row.last_posted_at)) : '';
}

/** Dot colour by how lately they were online: the invite's active / slightly active / inactive. */
export function seenDot(row) {
    const status = row.seen_status;

    if (status === 'online' || status === 'recently') {
        return 'bg-success-500';
    }

    if (['last_week', 'last_month', 'long_ago'].includes(status)) {
        return 'bg-gray-400';
    }

    if (!row.last_seen_at) {
        return 'bg-gray-300 dark:bg-gray-600';
    }

    const hours = (Date.now() - new Date(row.last_seen_at).getTime()) / 3600000;

    /* PeopleActivity::ACTIVE_HOURS and LOW_HOURS. */
    if (hours < 72) {
        return 'bg-success-500';
    }

    return hours < 96 ? 'bg-warning-500' : 'bg-gray-400';
}
