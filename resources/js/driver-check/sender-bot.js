/*
|--------------------------------------------------------------------------
| The sender bot
|--------------------------------------------------------------------------
|
| Our people press Start in the bot, choose a language and ask the admin;
| once let in they send a message, say how many times and how often, and
| the bot posts it into every group the admin turned on. One component for
| every page; a page is one piece of a part (the owner, 12-04: one thing a
| page) and loads what its part shows, plus the bot itself for the header. The posts and the history may be of one person (?user=ID in the
| address); the users and the posts are searched as you type.
|
| Also the badge of the left menu: the requests waiting, asked now and
| then; a new one lights it and says so in a toast.
|
*/

import { requestJson } from './monitoring';
import { inviteHelpers, notify } from './group-invites-shared';

const REFRESH = 15000;

const BADGE_REFRESH = 30000;

const USER_TONES = { pending: 'warn', approved: 'ok', rejected: 'bad', blocked: 'bad', new: undefined };

const POST_TONES = { active: 'run', paused: 'warn', done: 'ok', stopped: undefined, failed: 'bad' };

const LEAD_TONES = { link_given: 'ok', contact_sent: 'ok', contact_asked: 'warn', not_found: 'bad' };

const EVENT_TONES = {
    approved: 'ok', approved_auto: 'ok', cargo_on: 'ok', unblocked: 'ok', post_done: 'ok', lead_link: 'ok', lead_contact: 'ok', group_joined: 'ok', group_on: 'ok',
    rejected: 'bad', blocked: 'bad', post_failed: 'bad', lead_not_found: 'bad', group_left: 'bad',
    requested: 'warn', post_paused: 'warn', post_day_full: 'warn', lead_asked: 'warn', cargo_off: 'warn', cargo_stopped_all: 'warn',
    post_created: 'run', post_now: 'run', round: 'run', relay_post: 'run', cargo_quick: 'run',
    admin_message: 'run', chat_in: 'warn', broadcast: 'run', user_stopped_all: 'warn', user_updated: undefined,
};

const FIRST_FILTER = { requests: 'pending' };

/* The links page: what narrows it (the owner, 12-04: more days, more filters). */
const LINK_FILTERS = { period: '7d', from: '', to: '', who: 'all', kind: '', name: '', post: '', group: '', device: '', visitor: '', step: '' };

/* Whose visits the links page shows (the owner, 12-04): everybody by default, ours, the others. */
const LINK_WHO = ['all', 'ours', 'others'];

const LINK_PERIODS = ['today', 'yesterday', '7d', '30d', 'month', 'last_month', 'all', 'custom'];

/* The tables of the links pages that sort by a press on a column. */
const LINK_SORTED_TABS = ['posts', 'groups', 'links', 'devices'];

/* The table each links page shows. */
const LINK_PAGE_TABS = { links: 'posts', links_groups: 'groups', links_names: 'links', links_time: 'days', links_devices: 'devices' };

/* The filters behind the "Filters" button. */
const LINK_MORE = ['group', 'name', 'kind', 'device'];

/* The links filters kept while going from one links page to another. */
const LINK_STORE = 'dc-sender-links';

function savedLinks() {
    try {
        const saved = JSON.parse(sessionStorage.getItem(LINK_STORE) || 'null');

        return saved && typeof saved === 'object' ? { ...LINK_FILTERS, ...saved } : { ...LINK_FILTERS };
    } catch {
        return { ...LINK_FILTERS };
    }
}

export function senderBotPage(config) {
    const t = config.translations;

    return {
        ...inviteHelpers(t),

        t,
        part: config.part,
        page: config.page,
        endpoints: config.endpoints,

        loading: false,
        loaded: false,
        error: null,
        data: null,
        rows: [],
        rowsLoaded: false,
        filter: FIRST_FILTER[config.part] ?? 'all',
        busy: false,
        timer: null,

        /* The overview's numbers (GET stats). */
        stats: null,

        /* The users and posts lists: the search box, "today only". */
        search: '',
        todayOnly: false,

        /* The user row opened for managing, and what is typed in it. */
        manage: null,
        draft: { note: '', limit_active: '', limit_per_day: '', text: '' },
        broadcastText: '',

        /* One person's posts / history: ?user=ID in the address. */
        person: new URLSearchParams(window.location.search).get('user'),
        extra: {},
        more: false,
        open: null,
        details: {},

        /* The links page: the filters, the table shown, its order. */
        links: config.part === 'links' ? savedLinks() : { ...LINK_FILTERS },
        linkTab: LINK_PAGE_TABS[config.page] ?? 'posts',
        /* The filters behind the "Filters" button shown. */
        linkMore: false,
        /* The groups page: the "add a group" form open. */
        addingGroup: false,
        reloadAfter: false,
        linkSort: { key: 'opens', dir: -1 },
        /* Our addresses being edited (null: closed). */
        ipsDraft: null,

        /* The conversations page: the one open (a person's id), what it holds, the answer typed. */
        chatOpen: null,
        chatFilter: 'all',
        chatOlder: false,
        thread: null,
        chatText: '',

        token: '',
        replacing: false,
        /* The bot's webhook as Telegram has it (settings): null until asked. */
        hook: null,
        hookError: null,
        groupInput: '',

        /* The forms: filled from the first answer and after a save, not by the refreshes. */
        form: {
            chat_id: '', listener_key: '', via_bot: true, new_posts: true,
            max_times: 5, min_interval: 1, max_interval: 1440, max_active: 3, per_day: 100, quiet_from: '', quiet_to: '',
            driver_contacts: true, contact_button: false, watermark: true, channel_url: '', channel_text: '',
            relay_enabled: true, relay_channel: '', relay_test_channel: '', relay_times: 5, relay_interval: 60, relay_quick_times: 4, relay_quick_interval: 60, relay_notify_authors: true,
        },
        formFilled: false,

        init() {
            this.linkMore = this.linkMoreCount() > 0;
            this.load();

            if (this.page === 'settings') {
                this.loadHook();
            }

            this.timer = setInterval(() => {
                if (document.visibilityState === 'visible' && !this.busy) {
                    this.load(true);
                }
            }, REFRESH);
        },

        destroy() {
            clearInterval(this.timer);
        },

        async load(quiet = false) {
            if (this.loading) {
                return;
            }

            this.loading = !quiet;

            if (!quiet) {
                this.error = null;
            }

            try {
                const [data, rows, stats] = await Promise.all([
                    requestJson(this.endpoints.show),
                    this.loadRows(),
                    this.part === 'overview' ? requestJson(this.endpoints.stats) : Promise.resolve(null),
                ]);

                this.data = data;

                if (stats !== null) {
                    this.stats = stats;
                }

                /* The history keeps what "Show more" added while the first page is unchanged. */
                if (rows !== null && !(quiet && (this.part === 'history' || this.part === 'links') && this.rows.length > rows.length)) {
                    this.rows = rows;
                    this.rowsLoaded = true;
                }

                /* Our addresses: the list in the box once it is known. */
                if (this.page === 'ips' && this.ipsDraft === null && this.extra?.our_ips) {
                    this.editIps();
                }

                if (this.open && quiet) {
                    this.loadDetails(this.open, true);
                }

                /* The conversations: the one in the address opens first, the open one follows the refreshes. */
                if (this.part === 'chats' && this.chatOpen === null && this.person) {
                    this.openChat(Number(this.person));
                } else if (this.part === 'chats' && this.chatOpen !== null && quiet) {
                    this.openChat(this.chatOpen, true);
                }

                this.loaded = true;

                if (!this.formFilled) {
                    this.fillForm();
                }

                this.$store.dcSenderBadge?.set(data.counts.pending + (data.counts.unread ?? 0));
            } catch (error) {
                if (!quiet) {
                    this.error = error?.message || t.load_failed;
                }
            } finally {
                this.loading = false;

                if (this.reloadAfter) {
                    this.reloadAfter = false;
                    this.load();
                }
            }
        },

        async loadRows(before = null) {
            const lists = {
                requests: ['users', 'users', 'status'],
                posts: ['posts', 'posts', 'status'],
                groups: ['groups', 'groups', null],
                leads: ['leads', 'leads', 'status'],
                history: ['history', 'events', 'type'],
                links: ['links', 'clicks', null],
                chats: ['chats', 'chats', null],
            };
            const list = lists[this.part];

            if (!list) {
                return null;
            }

            const query = new URLSearchParams();

            if (list[2] && this.filter !== 'all') {
                query.set(list[2], this.filter);
            }

            if (this.person && (this.part === 'posts' || this.part === 'history')) {
                query.set('user', this.person);
            }

            if (this.search.trim() !== '' && (this.part === 'requests' || this.part === 'posts' || this.part === 'chats')) {
                query.set('q', this.search.trim());
            }

            if (this.part === 'links') {
                Object.entries(this.links).forEach(([key, value]) => {
                    if (value !== '' && value !== null && ((key !== 'from' && key !== 'to') || this.links.period === 'custom')) {
                        query.set(key, value);
                    }
                });
            }

            if (this.todayOnly && this.part === 'posts') {
                query.set('today', '1');
            }

            if (before) {
                query.set('before', before);
            }

            const asked = JSON.stringify(this.links);
            const json = await requestJson(this.endpoints[list[0]] + (query.toString() ? `?${query}` : ''));

            /* The links page: an answer to filters changed since is dropped. */
            if (this.part === 'links' && asked !== JSON.stringify(this.links)) {
                return null;
            }

            this.extra = json;
            this.more = !!json.more;

            return json[list[1]] ?? [];
        },

        /* The history: the next page, added below. */
        async loadMore() {
            if (this.busy || !this.rows.length) {
                return;
            }

            this.busy = true;

            try {
                const rows = await this.loadRows(this.rows[this.rows.length - 1].id);

                if (rows !== null) {
                    this.rows = [...this.rows, ...rows];
                }
            } catch (error) {
                notify(error?.message || t.load_failed, false);
            } finally {
                this.busy = false;
            }
        },

        fillForm() {
            const n = this.data.notify;
            const l = this.data.limits;
            const o = this.data.options ?? {};
            const r = this.data.relay ?? {};

            this.form = {
                chat_id: n.chat_id ?? '',
                listener_key: n.listener_key ?? '',
                via_bot: n.via_bot,
                new_posts: n.new_posts ?? true,
                max_times: l.max_times,
                min_interval: l.min_interval,
                max_interval: l.max_interval,
                max_active: l.max_active ?? 3,
                per_day: l.per_day ?? 100,
                quiet_from: l.quiet_from ?? '',
                quiet_to: l.quiet_to ?? '',
                driver_contacts: o.driver_contacts ?? true,
                contact_button: o.contact_button ?? false,
                watermark: o.watermark ?? true,
                channel_url: o.channel_url ?? '',
                channel_text: o.channel_text ?? '',
                relay_enabled: r.enabled ?? true,
                relay_channel: r.channel ?? '',
                relay_test_channel: r.test_channel ?? '',
                relay_times: r.times ?? 5,
                relay_interval: r.interval ?? 60,
                relay_quick_times: r.quick_times ?? 4,
                relay_quick_interval: r.quick_interval ?? 60,
                relay_notify_authors: r.notify_authors ?? true,
            };
            this.formFilled = true;
        },

        /* The search box (x-driver-check.search): as you type, and the cross. */
        applyFilters() {
            this.rowsLoaded = false;
            this.load();
        },

        clearSearch() {
            this.search = '';
            this.applyFilters();
        },

        toggleToday() {
            this.todayOnly = !this.todayOnly;
            this.applyFilters();
        },

        setFilter(value) {
            if (this.filter === value) {
                return;
            }

            this.filter = value;
            this.rowsLoaded = false;
            this.load();
        },

        get bot() {
            return this.data?.bot ?? { connected: false };
        },

        get counts() {
            return this.data?.counts ?? {};
        },

        get botLink() {
            return this.bot.username ? `https://t.me/${this.bot.username}` : '';
        },

        /* Running, not answering, off, no token. */
        state() {
            if (!this.bot.connected) {
                return { tone: 'bg-gray-300 dark:bg-gray-600', text: t.state.none, key: 'none' };
            }

            if (!this.bot.enabled) {
                return { tone: 'bg-gray-400', text: t.state.off, key: 'off' };
            }

            if (this.bot.alive) {
                return { tone: 'bg-success-500', text: t.state.on.replace(':time', this.time(this.bot.polled_at)), key: 'on' };
            }

            return {
                tone: 'bg-warning-500',
                text: this.bot.polled_at ? t.state.stale.replace(':time', this.time(this.bot.polled_at)) : t.state.waiting,
                key: 'stale',
            };
        },

        /* The filter tiles of the requests and posts pages. */
        tiles() {
            const c = this.counts;

            if (this.part === 'requests') {
                return [
                    { value: 'pending', label: t.users.filters.pending, total: c.pending, warn: c.pending > 0 },
                    { value: 'approved', label: t.users.filters.approved, total: c.approved },
                    { value: 'rejected', label: t.users.filters.rejected, total: c.rejected },
                    { value: 'blocked', label: t.users.filters.blocked, total: c.blocked },
                    { value: 'all', label: t.users.filters.all, total: (c.pending ?? 0) + (c.approved ?? 0) + (c.rejected ?? 0) + (c.blocked ?? 0) + (c.new ?? 0) },
                ];
            }

            if (this.part === 'leads') {
                const l = this.extra?.counts ?? {};
                const all = Object.values(l).reduce((sum, n) => sum + Number(n || 0), 0);

                return [
                    { value: 'all', label: t.leads.filters.all, total: all },
                    { value: 'link_given', label: t.leads.filters.link_given, total: l.link_given },
                    { value: 'contact_asked', label: t.leads.filters.contact_asked, total: l.contact_asked, warn: l.contact_asked > 0 },
                    { value: 'contact_sent', label: t.leads.filters.contact_sent, total: l.contact_sent },
                    { value: 'not_found', label: t.leads.filters.not_found, total: l.not_found },
                ];
            }

            return [
                { value: 'all', label: t.posts.filters.all, total: c.posts_all },
                { value: 'active', label: t.posts.filters.active, total: c.posts_active },
                { value: 'paused', label: t.posts.filters.paused, total: c.posts_paused },
                { value: 'done', label: t.posts.filters.done, total: c.posts_done },
                { value: 'stopped', label: t.posts.filters.stopped, total: c.posts_stopped },
                { value: 'failed', label: t.posts.filters.failed, total: c.posts_failed, warn: c.posts_failed > 0 },
            ];
        },

        userTone(user) {
            return USER_TONES[user.status];
        },

        userName(user) {
            return user.name || (user.username ? `@${user.username}` : String(user.telegram_user_id));
        },

        userSub(user) {
            return [user.username ? `@${user.username}` : null, `ID ${user.telegram_user_id}`].filter(Boolean).join(' · ');
        },

        language(code) {
            return code === 'uz' ? "O'zbekcha" : code === 'ru' ? 'Русский' : '—';
        },

        /* What the listener did with the request. */
        noticeLine(user) {
            if (user.notified_at) {
                return { tone: 'ok', text: t.users.notice.sent.replace(':time', this.time(user.notified_at)) };
            }

            if (user.notify_error) {
                return { tone: 'bad', text: t.users.notice.failed, title: user.notify_error };
            }

            return user.status === 'pending' ? { tone: 'warn', text: t.users.notice.waiting } : null;
        },

        postTone(post) {
            return POST_TONES[post.status];
        },

        postStatus(post) {
            if (post.copies_deleted_at) {
                return `${t.posts.status[post.status === 'stopped' ? (post.stopped_by === 'admin' ? 'stopped_admin' : 'stopped_user') : post.status] ?? post.status} · ${t.posts.deleted}`;
            }

            if (post.status === 'stopped') {
                return t.posts.status[post.stopped_by === 'admin' ? 'stopped_admin' : 'stopped_user'];
            }

            return t.posts.status[post.status] ?? post.status;
        },

        preview(post) {
            const text = String(post.text || '').replace(/\s+/g, ' ').trim();

            return text || t.posts.media;
        },

        /* ---------- The conversations ---------- */

        async openChat(id, quiet = false) {
            const first = this.chatOpen !== id;

            if (first) {
                this.chatOpen = id;
                this.thread = null;
                this.chatText = '';
                this.chatFilter = 'all';
            }

            try {
                const json = await requestJson(this.url('chat', id));

                if (this.chatOpen !== id) {
                    return;
                }

                const lastId = (thread) => Math.max(0, ...(thread?.messages ?? []).map((m) => m.id));
                const grew = !this.thread || lastId(json) !== lastId(this.thread);

                /* A refresh keeps the earlier messages already shown with "Показать раньше". */
                if (!first && this.thread) {
                    const oldest = Math.min(...json.messages.map((m) => m.id));
                    const earlier = this.thread.messages.filter((m) => m.id < oldest);

                    if (earlier.length > 0) {
                        json.messages = [...earlier, ...json.messages];
                        json.more = this.thread.more;
                    }
                }

                this.thread = json;

                const row = this.rows.find((c) => c.user?.id === id);

                if (row) {
                    row.unread = 0;
                }

                this.$store.dcSenderBadge?.set((this.data?.counts?.pending ?? 0) + (json.unread ?? 0));

                if (first || grew) {
                    this.$nextTick(() => {
                        const box = this.$refs.chatScroll;

                        if (box) {
                            box.scrollTop = box.scrollHeight;
                        }
                    });
                }

                if (first) {
                    const url = new URL(window.location.href);
                    url.searchParams.set('user', id);
                    window.history.replaceState({}, '', url);
                }
            } catch (error) {
                if (!quiet) {
                    notify(error?.message || t.load_failed, false);
                }
            }
        },

        async sendChat() {
            const text = this.chatText.trim();

            if (this.busy || !this.thread || text === '') {
                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(this.url('chatSend', this.thread.user.id), 'POST', { text });

                this.chatText = '';
                notify(json.message, true);
            } catch (error) {
                notify(error?.message || t.load_failed, false);
            } finally {
                this.busy = false;
                await this.openChat(this.thread.user.id, true);
                this.load(true);
            }
        },

        /* The messages before the ones shown. */
        async loadOlder() {
            if (!this.thread || this.chatOlder || !this.thread.messages.length) {
                return;
            }

            const id = this.thread.user.id;
            const box = this.$refs.chatScroll;
            const from = box ? box.scrollHeight - box.scrollTop : 0;
            this.chatOlder = true;

            try {
                const before = Math.min(...this.thread.messages.map((m) => m.id));
                const json = await requestJson(this.url('chat', id) + '?before=' + before);

                if (this.chatOpen !== id || !this.thread) {
                    return;
                }

                this.thread.messages = [...json.messages, ...this.thread.messages];
                this.thread.more = json.more;

                /* Stay at the same message, the earlier ones above it. */
                this.$nextTick(() => {
                    if (box) {
                        box.scrollTop = box.scrollHeight - from;
                    }
                });
            } catch (error) {
                notify(error?.message || t.load_failed, false);
            } finally {
                this.chatOlder = false;
            }
        },

        /* The whole dialog, or only what was written to the admin and the admin's answers. */
        chatMessages() {
            const all = this.thread?.messages ?? [];

            return this.chatFilter === 'admin'
                ? all.filter((m) => (m.direction === 'in' && m.to_admin) || (m.direction === 'out' && m.via !== 'auto'))
                : all;
        },

        /* Who a message is of: person (wrote), press (a button), bot (its own answer), admin. */
        chatWho(message) {
            if (message.direction === 'in') {
                return message.kind === 'button' ? 'press' : 'person';
            }

            return message.via === 'auto' ? 'bot' : 'admin';
        },

        /* One line of a conversation in the list: "Вы: ..." for the admin's, "Бот: ..." for the bot's. */
        chatPreview(message) {
            if (!message) {
                return '';
            }

            const who = this.chatWho(message);

            if (who === 'press') {
                return `${t.chats.pressed}: ${message.text || '…'}`;
            }

            const body = message.text || t.chats.kinds[message.kind] || message.kind;

            return { admin: `${t.chats.you}: ${body}`, bot: `${t.chats.bot}: ${body}` }[who] ?? body;
        },

        chatKind(kind) {
            return kind === 'text' ? '' : (t.chats.kinds[kind] ?? kind);
        },

        chatMeta(message) {
            return [this.time(message.at), message.via && message.via !== 'auto' ? t.chats.via[message.via] : null].filter(Boolean).join(' · ');
        },

        /* ---------- The link visits ---------- */

        /* The period chips: today, yesterday, 7 / 30 days, this / last month, all, own dates. */
        linkPeriods() {
            return LINK_PERIODS.map((value) => ({ value, label: t.links.periods[value] }));
        },

        setLinkPeriod(value) {
            if (value === 'custom' && !this.links.from) {
                const day = (offset) => {
                    const d = new Date();
                    d.setDate(d.getDate() - offset);

                    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
                };

                this.links.from = day(6);
                this.links.to = day(0);
            }

            this.setLinkFilter('period', value);
        },

        setLinkFilter(key, value) {
            if (String(this.links[key] ?? '') === String(value ?? '')) {
                return;
            }

            this.links[key] = value === null || value === undefined ? '' : String(value);
            this.applyLinks();
        },

        /* A row of a links table: its visits, person by person, on the "People" page. */
        drill(key, value) {
            this.links[key] = value === null || value === undefined ? '' : String(value);
            this.openPeople();
        },

        drillDay(day) {
            this.links.from = day;
            this.links.to = day;
            this.links.period = 'custom';
            this.openPeople();
        },

        openPeople() {
            this.applyLinks();

            if (this.page !== 'links_people') {
                window.location.href = this.endpoints.linksPeople;
            }
        },

        /* How many of the filters behind the "Filters" button are chosen. */
        linkMoreCount() {
            return LINK_MORE.filter((key) => this.links[key] !== '' && this.links[key] !== null && this.links[key] !== undefined).length;
        },

        setLinkStep(value) {
            this.setLinkFilter('step', value === 'all' ? '' : value);
        },

        setLinkWho(value) {
            this.setLinkFilter('who', value);
        },

        linkWho() {
            return LINK_WHO.map((value) => ({ value, label: t.links.ours.who[value] }));
        },

        /* "Hidden: 12 visits of ours (3 people)" on the others' page. */
        oursHidden() {
            const tt = this.extra?.totals;

            return tt && tt.ours_hidden > 0
                ? t.links.ours.hidden.replace(':n', this.number(tt.ours_hidden)).replace(':p', this.number(tt.ours_hidden_people))
                : '';
        },

        /* Just "ours" / "not ours" (the owner, 12-04: no "logged in to the panel: ..." after it). */
        markLabel(mark) {
            if (!mark) {
                return '';
            }

            return mark.ours ? t.links.ours.tag : t.links.ours.not_ours;
        },

        editIps() {
            this.ipsDraft = (this.extra?.our_ips ?? []).join(', ');
        },

        addMyIp() {
            const ip = this.extra?.my_ip;
            const list = (this.ipsDraft ?? '').split(/[\s,;]+/).filter(Boolean);

            if (ip && !list.includes(ip)) {
                this.ipsDraft = [...list, ip].join(', ');
            }
        },

        async saveIps() {
            const saved = await this.act(this.endpoints.linkIps, 'PATCH', { ips: this.ipsDraft ?? '' });

            if (saved) {
                this.editIps();
            }
        },

        linkSteps() {
            return ['all', 'open', 'go', 'auto'].map((value) => ({ value, label: t.links.step_filters[value] }));
        },

        applyLinks() {
            this.rowsLoaded = false;

            try {
                sessionStorage.setItem(LINK_STORE, JSON.stringify(this.links));
            } catch {
                /* No storage: the filters live on this page alone. */
            }

            /* A filter changed while the page loads: once more when it is done. */
            if (this.loading) {
                this.reloadAfter = true;

                return;
            }

            this.load();
        },

        resetLinks() {
            this.links = { ...LINK_FILTERS, period: this.links.period, from: this.links.from, to: this.links.to, who: this.links.who };
            this.applyLinks();
        },

        /* The chips of the filters chosen (but the period and the step): a press drops one. */
        linkActive() {
            const l = this.links;
            const f = t.links.filters;
            const chips = [];
            const post = this.extra?.labels?.post;
            const group = (this.extra?.options?.groups ?? []).find((g) => String(g.id) === String(l.group));

            if (l.post) chips.push({ key: 'post', label: `${f.post}: ${post ? this.postLabel(post) : `#${l.post}`}` });
            if (l.group) chips.push({ key: 'group', label: `${f.group}: ${group ? group.title : `#${l.group}`}` });
            if (l.name) chips.push({ key: 'name', label: `${f.link}: @${l.name}` });
            if (l.kind) chips.push({ key: 'kind', label: `${f.kind}: ${this.linkKind(l.kind)}` });
            if (l.device) chips.push({ key: 'device', label: `${f.device}: ${t.links.devices[l.device] ?? l.device}` });
            if (l.visitor) chips.push({ key: 'visitor', label: `${f.person}: ${l.visitor.slice(0, 6)}` });

            return chips;
        },

        linkSorted(list) {
            if (!Array.isArray(list) || !LINK_SORTED_TABS.includes(this.linkTab)) {
                return list ?? [];
            }

            const { key, dir } = this.linkSort;
            const value = (row) => (key === 'last_at' ? (row.last_at ?? '') : (Number(row[key]) || 0));

            return [...list].sort((a, b) => (value(a) < value(b) ? -dir : value(a) > value(b) ? dir : 0));
        },

        sortLinks(key) {
            this.linkSort = this.linkSort.key === key ? { key, dir: -this.linkSort.dir } : { key, dir: -1 };
        },

        linkSortMark(key) {
            return this.linkSort.key === key ? (this.linkSort.dir < 0 ? '↓' : '↑') : '';
        },

        /* "40% · кнопкой 3 · сами 12" under "Went on to Telegram". */
        goneNote(row) {
            return t.links.notes.gone
                .replace(':p', this.linkShare(row))
                .replace(':b', this.number(row.goes ?? 0))
                .replace(':a', this.number(row.autos ?? 0));
        },

        /* "01.12.2026 — 04.12.2026": the days the page shows. */
        rangeLabel() {
            const d = (day) => (day ? `${day.slice(8, 10)}.${day.slice(5, 7)}.${day.slice(0, 4)}` : '');
            const { from, to } = this.extra ?? {};

            return from === to ? d(from) : `${d(from)} — ${d(to)}`;
        },

        hourLabel(hour) {
            return `${String(hour).padStart(2, '0')}:00–${String(hour).padStart(2, '0')}:59`;
        },

        postLabel(post) {
            return `#${post.id}${post.ref ? ` · ${post.ref}` : ''}${post.author ? ` · ${post.author}` : ''}`;
        },

        linkKind(kind) {
            return t.links.kinds[kind] ?? kind;
        },

        /* Of those who opened, the share that went on to Telegram, by the button or by itself: "30%". */
        linkShare(row) {
            return row.opens > 0 ? `${Math.min(100, Math.round((((row.goes ?? 0) + (row.autos ?? 0)) / row.opens) * 100))}%` : '—';
        },

        /* The history filter chips. */
        historyFilters() {
            return ['all', 'requests', 'posts', 'drivers', 'groups', 'admin'].map((value) => ({ value, label: t.history.filters[value] }));
        },

        personTitle() {
            const name = this.extra?.person;

            if (!this.person || !name) {
                return null;
            }

            return (this.part === 'history' ? t.history.person : t.posts.person).replace(':name', name);
        },

        resetPerson() {
            const url = new URL(window.location.href);
            url.searchParams.delete('user');
            window.history.replaceState({}, '', url);
            this.person = null;
            this.rowsLoaded = false;
            this.load();
        },

        personUrl(base, user) {
            return `${base}?user=${user.id}`;
        },

        eventText(event) {
            const template = t.history.types[event.type] ?? event.type;
            const data = { ...(event.data || {}), title: event.group ?? event.data?.title ?? '' };

            return template.replace(/:([a-z_]+)/g, (match, key) => (data[key] !== undefined && data[key] !== null ? String(data[key]) : '—'));
        },

        eventTone(event) {
            if (event.type === 'round' && event.data && Number(event.data.ok) < Number(event.data.groups)) {
                return 'warn';
            }

            return EVENT_TONES[event.type];
        },

        actorName(event) {
            return t.history.actor[event.actor] ?? event.actor;
        },

        leadTone(lead) {
            return LEAD_TONES[lead.status];
        },

        leadStatus(lead) {
            if (lead.status === 'contact_asked' && lead.error === 'cancelled') {
                return t.leads.cancelled;
            }

            return t.leads.status[lead.status] ?? lead.status;
        },

        driverLink(driver) {
            return driver.username ? `https://t.me/${driver.username}` : null;
        },

        /* A post row opened: its rounds, history and drivers. */
        toggleDetails(post) {
            if (this.open === post.id) {
                this.open = null;

                return;
            }

            this.open = post.id;
            this.loadDetails(post.id);
        },

        async loadDetails(id, quiet = false) {
            try {
                this.details = { ...this.details, [id]: await requestJson(this.url('postShow', id)) };
            } catch (error) {
                if (!quiet) {
                    notify(error?.message || t.load_failed, false);
                }
            }
        },

        groupsOf(post) {
            return post.groups === null || post.groups === undefined ? t.posts.detail.groups_all : post.groups.join(', ');
        },

        postAction(post, action) {
            if (action === 'delete' && !window.confirm(t.confirm.delete.replace(':id', post.id).replace(':count', post.deletable))) {
                return;
            }

            this.act(this.url('postAction', post.id).replace('__ACTION__', action));
        },

        progress(post) {
            return this.percent(post.sent_times, post.times);
        },

        interval(minutes) {
            if (!minutes) {
                return '—';
            }

            const h = Math.floor(minutes / 60);
            const m = minutes % 60;

            if (h === 0) {
                return t.minutes.replace(':m', m);
            }

            return m === 0 ? t.hours.replace(':h', h) : t.hours_minutes.replace(':h', h).replace(':m', m);
        },

        groupTone(group) {
            if (!group.bot_in) {
                return 'bad';
            }

            return group.bot_status === 'administrator' || group.bot_status === 'creator' ? 'ok' : undefined;
        },

        groupState(group) {
            return t.groups.bot_status[group.bot_status] ?? t.groups.bot_status.unknown;
        },

        groupLink(group) {
            return group.username ? `https://t.me/${group.username}` : null;
        },

        testLine() {
            const test = this.data?.notify?.test ?? {};

            if (!test.requested_at) {
                return null;
            }

            if (test.sent_at) {
                return { tone: 'ok', text: t.notify.test_sent.replace(':time', this.time(test.sent_at)) };
            }

            if (test.error) {
                return { tone: 'bad', text: t.notify.test_failed.replace(':error', test.error) };
            }

            return { tone: 'run', text: t.notify.test_waiting };
        },

        lastNoticeLine() {
            const last = this.data?.notify?.last;

            if (!last) {
                return { tone: undefined, text: t.notify.last_none };
            }

            if (last.error) {
                return { tone: 'bad', text: t.notify.last_failed.replace(':time', this.time(last.requested_at)).replace(':error', last.error) };
            }

            return { tone: 'ok', text: t.notify.last_sent.replace(':time', this.time(last.at)) };
        },

        async act(url, method = 'POST', body = null, after = null) {
            if (this.busy) {
                return false;
            }

            this.busy = true;

            try {
                const json = await requestJson(url, method, body);
                notify(json.message);
                after?.();
                this.busy = false;
                await this.load(true);

                return true;
            } catch (error) {
                notify(error?.message || t.load_failed, false);

                return false;
            } finally {
                this.busy = false;
            }
        },

        url(name, id) {
            return this.endpoints[name].replace('__ID__', id);
        },

        async connect() {
            await this.act(this.endpoints.connect, 'PUT', { token: this.token.trim() }, () => {
                this.token = '';
                this.replacing = false;
            });
            this.loadHook();
        },

        async loadHook() {
            try {
                const json = await requestJson(this.endpoints.hook);
                this.hook = json.webhook;
                this.hookError = json.error ?? null;
            } catch (error) {
                this.hookError = error?.message || t.load_failed;
            }
        },

        /* What the webhook line says: working / elsewhere / not set. */
        hookState() {
            if (!this.hook) {
                return null;
            }

            if (this.hook.ours) {
                return { tone: 'bg-success-500', text: t.bot.webhook_ok };
            }

            return this.hook.url
                ? { tone: 'bg-warning-500', text: t.bot.webhook_other.replace(':url', this.hook.url) }
                : { tone: 'bg-error-500', text: t.bot.webhook_none };
        },

        async setHook() {
            await this.act(this.endpoints.hookSet, 'POST');
            this.loadHook();
        },

        disconnect() {
            if (window.confirm(t.confirm.disconnect)) {
                this.act(this.endpoints.disconnect, 'DELETE');
            }
        },

        toggle() {
            this.act(this.endpoints.update, 'PATCH', { enabled: !this.bot.enabled });
        },

        saveNotify() {
            this.act(this.endpoints.notify, 'PATCH', {
                chat_id: String(this.form.chat_id || '').trim() || null,
                listener_key: this.form.listener_key || null,
                via_bot: !!this.form.via_bot,
                new_posts: !!this.form.new_posts,
            }, () => { this.formFilled = false; });
        },

        saveOptions() {
            this.act(this.endpoints.options, 'PATCH', {
                driver_contacts: !!this.form.driver_contacts,
                contact_button: !!this.form.contact_button,
                watermark: !!this.form.watermark,
                channel_url: String(this.form.channel_url || '').trim() || null,
                channel_text: String(this.form.channel_text || '').trim() || null,
            }, () => { this.formFilled = false; });
        },

        saveRelay() {
            this.act(this.endpoints.relay, 'PATCH', {
                enabled: !!this.form.relay_enabled,
                channel: String(this.form.relay_channel || '').trim() || null,
                /* Empty: no test channel ('' clears it, unlike null). */
                test_channel: String(this.form.relay_test_channel || '').trim(),
                times: Math.max(1, Math.min(20, Number(this.form.relay_times) || 1)),
                interval: Math.max(1, Math.min(1440, Number(this.form.relay_interval) || 60)),
                quick_times: Math.max(1, Math.min(20, Number(this.form.relay_quick_times) || 4)),
                quick_interval: Math.max(1, Math.min(1440, Number(this.form.relay_quick_interval) || 60)),
                notify_authors: !!this.form.relay_notify_authors,
            }, () => { this.formFilled = false; });
        },

        testNotify() {
            this.act(this.endpoints.notifyTest);
        },

        saveLimits() {
            this.act(this.endpoints.limits, 'PATCH', {
                max_times: Number(this.form.max_times),
                min_interval: Number(this.form.min_interval),
                max_interval: Number(this.form.max_interval),
                max_active: Number(this.form.max_active),
                per_day: Number(this.form.per_day),
                quiet_from: String(this.form.quiet_from || '').trim() || null,
                quiet_to: String(this.form.quiet_to || '').trim() || null,
            }, () => { this.formFilled = false; });
        },

        decide(user, verdict) {
            if ((verdict === 'block' || verdict === 'reject') && !window.confirm(t.confirm[verdict].replace(':name', this.userName(user)))) {
                return;
            }

            this.act(this.url('decide', user.id), 'POST', { verdict });
        },

        renotify(user) {
            this.act(this.url('renotify', user.id));
        },

        addGroup() {
            this.act(this.endpoints.groupsStore, 'POST', { chat: this.groupInput.trim() }, () => { this.groupInput = ''; });
        },

        checkGroups() {
            this.act(this.endpoints.groupsCheck);
        },

        toggleGroup(group) {
            this.act(this.url('groupsUpdate', group.id), 'PATCH', { is_active: !group.is_active });
        },

        setLink(group) {
            const link = window.prompt(t.groups.link_prompt, group.invite_link || '');

            if (link === null) {
                return;
            }

            this.act(this.url('groupsUpdate', group.id), 'PATCH', { invite_link: link.trim() || null });
        },

        removeGroup(group) {
            if (window.confirm(t.confirm.remove_group.replace(':group', group.title))) {
                this.act(this.url('groupsDestroy', group.id), 'DELETE');
            }
        },

        stopPost(post) {
            if (window.confirm(t.confirm.stop.replace(':id', post.id))) {
                this.act(this.url('postStop', post.id));
            }
        },

        /* ---------- The users: one opened for managing ---------- */

        toggleManage(user) {
            if (this.manage === user.id) {
                this.manage = null;

                return;
            }

            this.manage = user.id;
            this.draft = {
                note: user.note ?? '',
                limit_active: user.limit_active ?? '',
                limit_per_day: user.limit_per_day ?? '',
                text: '',
            };
        },

        limitsLine(user) {
            const own = user.limit_active || user.limit_per_day;
            const line = t.users.limits_line.replace(':active', user.limits.max_active).replace(':day', user.limits.per_day);

            return own ? `${line} · ${t.users.limits_own}` : line;
        },

        limitsHint() {
            const l = this.extra?.limits ?? this.data?.limits ?? {};

            return t.users.limits_hint.replace(':active', l.max_active ?? '—').replace(':day', l.per_day ?? '—');
        },

        saveUser(user) {
            const number = (value) => (String(value ?? '').trim() === '' ? null : Number(value));

            this.act(this.url('usersUpdate', user.id), 'PATCH', {
                note: String(this.draft.note || '').trim() || null,
                limit_active: number(this.draft.limit_active),
                limit_per_day: number(this.draft.limit_per_day),
            });
        },

        stopUser(user) {
            if (window.confirm(t.confirm.stop_user.replace(':name', this.userName(user)))) {
                this.act(this.url('usersStop', user.id));
            }
        },

        async messageUser(user) {
            const text = String(this.draft.text || '').trim();

            if (text !== '' && await this.act(this.url('usersMessage', user.id), 'POST', { text })) {
                this.draft.text = '';
            }
        },

        async broadcast() {
            const text = this.broadcastText.trim();

            if (text === '' || !window.confirm(t.confirm.broadcast.replace(':count', this.counts.approved ?? 0))) {
                return;
            }

            if (await this.act(this.endpoints.usersBroadcast, 'POST', { text })) {
                this.broadcastText = '';
            }
        },

        /* ---------- The overview ---------- */

        /* "01.12 вт" from "2026-12-01". */
        dayLabel(day) {
            const weekday = t.overview.weekdays?.[new Date(`${day}T12:00:00`).getDay()] ?? '';

            return `${day.slice(8, 10)}.${day.slice(5, 7)} ${weekday}`;
        },

        /* The widest value of a column, for the bars. */
        most(rows, key) {
            return Math.max(1, ...(rows ?? []).map((row) => Number(row[key]) || 0));
        },

        bar(value, max) {
            return `${Math.round(((Number(value) || 0) / Math.max(1, max)) * 100)}%`;
        },

        /* "вчера: 12" under a reading of today. */
        then(key) {
            const p = this.stats?.periods ?? {};

            return `${t.overview.yesterday.replace(':n', this.number(p.yesterday?.[key] ?? 0))} · ${t.overview.week.replace(':n', this.number(p.week?.[key] ?? 0))}`;
        },

        groupHealth(group) {
            if (!group.is_active) {
                return { tone: undefined, text: t.overview.groups.off };
            }

            return group.trouble ? { tone: 'bad', text: t.overview.groups.trouble } : { tone: 'ok', text: t.overview.groups.ok };
        },

        copyLink() {
            navigator.clipboard?.writeText(this.botLink).then(() => notify(t.copied));
        },
    };
}

/**
 * The menu badge: one poller for every place it is drawn (the left menu
 * and the phone drawer), a toast when the number grows.
 */
export function senderBadgeStore() {
    return {
        pending: 0,
        started: false,
        url: null,
        toast: '',

        start(url, initial, toast) {
            if (this.started) {
                return;
            }

            this.started = true;
            this.url = url;
            this.toast = toast;
            this.pending = Number(initial) || 0;

            setInterval(() => {
                if (document.visibilityState === 'visible') {
                    this.poll();
                }
            }, BADGE_REFRESH);
        },

        set(value) {
            const next = Number(value) || 0;

            if (next > this.pending && this.started && this.toast) {
                notify(this.toast.replace(':count', next));
            }

            this.pending = next;
        },

        async poll() {
            try {
                this.set((await requestJson(this.url)).pending);
            } catch {
                /* The badge stays as it was. */
            }
        },
    };
}
