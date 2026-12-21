/*
|--------------------------------------------------------------------------
| The bots' people and their subscription («Подписчики», 12-21)
|--------------------------------------------------------------------------
|
| One page in the sender bot's section and one in the profile bot's
| (`bot`: sender / security), the same component. Everyone of the bot,
| filtered and searched here (the list is whole); the status, time given
| and the bill for one person or for all the ticked ones at once - each
| told by the bot. The data: /api/telegram/bot-people (BotPeopleController).
|
| 12-21 later ("Пользователи и Подписчики - одна страница"): in the sender
| bot each person also carries `work` (posts, copies, leads, note, own
| limits, whether the admin heard of the request); a row opens into access,
| note and limits, a message. The tiles on top are the filters.
|
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { everyVisible, stages } from './stages';
import { formatDate, formatNumber, EM_DASH } from './format';

const REFRESH = 60000;

/* "Ends soon": a subscription with less than this left. */
const ENDING_MINUTES = 3 * 24 * 60;

const STATE_TONES = { active: 'ok', free: 'ok', waiting: 'warn', new: '', ended: 'warn', denied: 'bad', banned: 'bad' };

/* The tiles that are more than one state. */
const GROUPS = { waiting: ['waiting', 'new'], closed: ['denied', 'banned'] };

const QUICK = { '10m': 10, '1d': 1440, '7d': 7 * 1440, '30d': 30 * 1440 };

const UNITS = { minutes: 1, hours: 60, days: 1440 };

export function botPeoplePage(config) {
    const t = config.translations;

    return {
        ...stages({ main: 'loadMain' }),

        t,
        bot: config.bot,
        endpoints: config.endpoints,
        /* The sender bot's words of the old «Пользователи» page; null in the profile bot. */
        work: config.work,

        people: [],
        counts: {},
        /* The sender bot: its name, connected, the common limits. */
        sender: null,
        payReady: false,
        loaded: false,
        busy: false,
        timers: [],

        filter: 'all',
        search: '',
        shown: 200,
        picked: {},

        /* The time window: for whom (ids), how much. */
        timeOpen: false,
        timeIds: [],
        timeAmount: 7,
        timeUnit: 'days',
        timeNote: '',

        /* One person opened: the time given, the payments; the note, limits, a message (sender). */
        openId: null,
        details: null,
        draft: { note: '', limit_active: '', limit_per_day: '', text: '' },

        init() {
            this.loadStage('main');
            this.timers.push(everyVisible(REFRESH, () => {
                if (!this.busy && !this.timeOpen) {
                    this.loadStage('main');
                }
            }));

            this.$watch('filter', () => { this.shown = 200; });
            this.$watch('search', () => { this.shown = 200; });
        },

        destroy() {
            this.timers.forEach((stop) => stop());
            this.timers = [];
            this.stopStages();
        },

        async loadMain() {
            const json = await requestJson(`${this.endpoints.index}?bot=${this.bot}`);
            this.people = json.people ?? [];
            this.counts = json.counts ?? {};
            this.payReady = !!json.pay_ready;
            this.sender = json.sender ?? null;
            this.loaded = true;

            /* Ticks of people gone from the list drop. */
            const ids = new Set(this.people.map((row) => row.id));
            Object.keys(this.picked).forEach((id) => {
                if (!ids.has(Number(id))) {
                    delete this.picked[id];
                }
            });
        },

        /* ---------------- the list ---------------- */

        /* The tiles: what each counts is what it shows below. */
        tiles() {
            const c = this.counts;
            const ending = this.people.filter((row) => this.ending(row)).length;

            return [
                { value: 'all', label: t.filters.all, count: c.all },
                ...(this.work ? [{ value: 'pending', label: t.filters.pending, count: c.pending, warn: (c.pending ?? 0) > 0 }] : []),
                { value: 'active', label: t.filters.active, count: c.active },
                { value: 'ending', label: t.filters.ending, count: ending, warn: ending > 0 },
                { value: 'waiting', label: t.filters.waiting, count: (c.waiting ?? 0) + (c.new ?? 0) },
                { value: 'ended', label: t.filters.ended, count: c.ended },
                { value: 'free', label: t.filters.free, count: c.free },
                { value: 'closed', label: t.filters.closed, count: (c.denied ?? 0) + (c.banned ?? 0) },
            ];
        },

        fits(row) {
            if (this.filter === 'all') {
                return true;
            }

            if (this.filter === 'ending') {
                return this.ending(row);
            }

            if (this.filter === 'pending') {
                return row.bot_status === 'pending';
            }

            return (GROUPS[this.filter] ?? [this.filter]).includes(row.state);
        },

        ending(row) {
            return row.state === 'active' && row.left_minutes !== null && row.left_minutes < ENDING_MINUTES;
        },

        get matching() {
            const query = this.search.trim().toLowerCase().replace(/^@/, '');

            return this.people.filter((row) => {
                if (!this.fits(row)) {
                    return false;
                }

                if (query === '') {
                    return true;
                }

                return String(row.id).includes(query)
                    || (row.name ?? '').toLowerCase().includes(query)
                    || (row.username ?? '').toLowerCase().includes(query)
                    || (row.work?.note ?? '').toLowerCase().includes(query);
            });
        },

        get visible() {
            return this.matching.slice(0, this.shown);
        },

        /* ---------------- ticks ---------------- */

        get pickedIds() {
            return Object.keys(this.picked).filter((id) => this.picked[id]).map(Number);
        },

        toggle(row) {
            this.picked[row.id] = !this.picked[row.id];
        },

        allVisiblePicked() {
            return this.visible.length > 0 && this.visible.every((row) => this.picked[row.id]);
        },

        toggleVisible() {
            const on = !this.allVisiblePicked();
            this.visible.forEach((row) => { this.picked[row.id] = on; });
        },

        unpick() {
            this.picked = {};
        },

        /* ---------------- actions ---------------- */

        async act(url, body, confirmText, method = 'POST') {
            if (this.busy || (confirmText && !window.confirm(confirmText))) {
                return false;
            }

            this.busy = true;

            try {
                const json = await requestJson(url, method, { bot: this.bot, ...body });
                notify(json.message);
                await this.loadStage('main');

                if (this.openId !== null) {
                    this.loadDetails(this.openId);
                }

                return true;
            } catch (error) {
                notify(error?.message || 'Error', false);
                await this.loadStage('main');

                return false;
            } finally {
                this.busy = false;
            }
        },

        /* The status of one: told at once; of many: asked first. */
        setStatus(ids, status) {
            if (!status) {
                return;
            }

            const confirmText = ids.length > 1
                ? t.confirm.status.replace(':status', t.statuses[status]).replace(':count', ids.length)
                : null;

            this.act(this.endpoints.status, { ids, status }, confirmText).then((done) => {
                if (done && ids.length > 1) {
                    this.unpick();
                }
            });
        },

        offer(ids) {
            const confirmText = ids.length > 1 ? t.confirm.offer.replace(':count', ids.length) : null;

            this.act(this.endpoints.offer, { ids }, confirmText);
        },

        quick(ids, key) {
            this.give(ids, QUICK[key]);
        },

        give(ids, minutes, note = null) {
            const confirmText = ids.length > 1
                ? t.confirm.time.replace(':time', this.duration(minutes)).replace(':count', ids.length)
                : null;

            return this.act(this.endpoints.time, { ids, minutes, note }, confirmText);
        },

        openTime(ids) {
            this.timeIds = ids;
            this.timeAmount = 7;
            this.timeUnit = 'days';
            this.timeNote = '';
            this.timeOpen = true;
        },

        async giveCustom() {
            const minutes = Math.round((Number(this.timeAmount) || 0) * UNITS[this.timeUnit]);

            if (minutes < 1) {
                return;
            }

            if (await this.give(this.timeIds, minutes, this.timeNote || null)) {
                this.timeOpen = false;
            }
        },

        /* ---------------- one person ---------------- */

        async openPerson(row) {
            if (this.openId === row.id) {
                this.openId = null;
                this.details = null;

                return;
            }

            this.openId = row.id;
            this.details = null;
            this.draft = {
                note: row.work?.note ?? '',
                limit_active: row.work?.limit_active ?? '',
                limit_per_day: row.work?.limit_per_day ?? '',
                text: '',
            };
            this.loadDetails(row.id);
        },

        /* ---------------- the sender bot's work ---------------- */

        url(name, row) {
            return this.endpoints[name].replace('__ID__', row.ref);
        },

        reject(row) {
            if (window.confirm(this.work.confirm.reject.replace(':name', this.person(row)))) {
                this.setStatus([row.id], 'denied');
            }
        },

        renotify(row) {
            this.act(this.url('renotify', row), {});
        },

        saveWork(row) {
            const number = (value) => (String(value ?? '').trim() === '' ? null : Number(value));

            this.act(this.url('usersUpdate', row), {
                note: String(this.draft.note || '').trim() || null,
                limit_active: number(this.draft.limit_active),
                limit_per_day: number(this.draft.limit_per_day),
            }, null, 'PATCH');
        },

        stopUser(row) {
            this.act(this.url('usersStop', row), {}, this.work.confirm.stop_user.replace(':name', this.person(row)));
        },

        async messageUser(row) {
            const text = String(this.draft.text || '').trim();

            if (text !== '' && await this.act(this.url('usersMessage', row), { text })) {
                this.draft.text = '';
            }
        },

        personUrl(base, row) {
            return `${base}?user=${row.ref}`;
        },

        /* What the listener did with the request. */
        noticeLine(row) {
            const w = row.work;
            const n = this.work?.users.notice;

            if (!w || !n) {
                return null;
            }

            if (w.notified_at) {
                return { tone: 'ok', text: n.sent.replace(':time', this.time(w.notified_at)) };
            }

            if (w.notify_error) {
                return { tone: 'bad', text: n.failed, title: w.notify_error };
            }

            return { tone: 'warn', text: n.waiting };
        },

        limitsLine(row) {
            const w = row.work;
            const line = this.work.users.limits_line.replace(':active', w.limits.max_active).replace(':day', w.limits.per_day);

            return w.limit_active || w.limit_per_day ? `${line} · ${this.work.users.limits_own}` : line;
        },

        limitsHint() {
            const l = this.sender?.limits ?? {};

            return this.work.users.limits_hint.replace(':active', l.max_active ?? '—').replace(':day', l.per_day ?? '—');
        },

        async loadDetails(id) {
            try {
                const json = await requestJson(`${this.endpoints.show.replace('__ID__', id)}?bot=${this.bot}`);

                if (this.openId === id) {
                    this.details = json;
                }
            } catch (error) {
                notify(error?.message || 'Error', false);
            }
        },

        grantLine(grant) {
            const how = grant.kind === 'coupon' ? t.details.coupon.replace(':code', grant.code ?? '') : t.details.manual;

            return `+${this.duration(grant.minutes)} · ${how} · ${t.details.until.replace(':time', this.time(grant.until))}${grant.note ? ' · ' + grant.note : ''}`;
        },

        /* ---------------- words ---------------- */

        person(row) {
            return row.name || (row.username ? `@${row.username}` : `ID ${row.id}`);
        },

        handle(row) {
            const language = row.language === 'uz' ? "O'zbekcha" : (row.language === 'ru' ? 'Русский' : null);

            return [row.username ? `@${row.username}` : null, `ID ${row.id}`, language].filter(Boolean).join(' · ');
        },

        stateTone(row) {
            return this.ending(row) ? 'warn' : (STATE_TONES[row.state] ?? '');
        },

        /* The request waiting for the admin says so first; else the subscription. */
        accessLabel(row) {
            return row.bot_status === 'pending' && this.work ? t.pending : (t.states[row.state] ?? row.state);
        },

        accessTone(row) {
            return row.bot_status === 'pending' && this.work ? 'warn' : this.stateTone(row);
        },

        stateLine(row) {
            if (row.state === 'active') {
                return `${t.until.replace(':time', this.time(row.paid_until))} · ${t.left.replace(':left', this.duration(row.left_minutes))}`;
            }

            if (row.state === 'ended') {
                return t.until.replace(':time', this.time(row.paid_until));
            }

            return '';
        },

        profilesLine(row) {
            if (!row.profiles) {
                return t.no_profiles;
            }

            return t.profiles.replace(':on', row.profiles_on).replace(':all', row.profiles);
        },

        duration(minutes) {
            const m = Math.max(0, Number(minutes) || 0);
            const u = t.units;

            if (m >= 1440 && m % 1440 === 0) {
                return `${m / 1440} ${u.days}`;
            }

            if (m >= 1440) {
                return `${Math.floor(m / 1440)} ${u.days} ${Math.floor((m % 1440) / 60)} ${u.hours}`;
            }

            if (m >= 60) {
                return `${Math.floor(m / 60)} ${u.hours}${m % 60 ? ' ' + (m % 60) + ' ' + u.minutes : ''}`;
            }

            return `${m} ${u.minutes}`;
        },

        number(value) {
            return formatNumber(value ?? 0);
        },

        time(value) {
            return value ? formatDate(value) : EM_DASH;
        },
    };
}
