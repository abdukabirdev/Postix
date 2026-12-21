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

const USER_TONES = { pending: 'warn', approved: 'ok', rejected: 'bad', blocked: 'bad', expired: 'warn', new: undefined };

const POST_TONES = { active: 'run', paused: 'warn', done: 'ok', stopped: undefined, failed: 'bad' };

const LEAD_TONES = { link_given: 'ok', contact_sent: 'ok', contact_asked: 'warn', not_found: 'bad' };

const EVENT_TONES = {
    approved: 'ok', approved_auto: 'ok', cargo_on: 'ok', unblocked: 'ok', post_done: 'ok', lead_link: 'ok', lead_contact: 'ok', group_joined: 'ok', group_on: 'ok',
    rejected: 'bad', blocked: 'bad', post_failed: 'bad', lead_not_found: 'bad', group_left: 'bad',
    requested: 'warn', post_paused: 'warn', post_day_full: 'warn', lead_asked: 'warn', cargo_off: 'warn', cargo_stopped_all: 'warn',
    post_created: 'run', post_now: 'run', round: 'run', relay_post: 'run', cargo_quick: 'run', cargo_crm_off: 'warn',
    admin_message: 'run', chat_in: 'warn', broadcast: 'run', user_stopped_all: 'warn', user_updated: undefined,
    paid: 'ok', expired: 'warn', refunded: 'warn',
};

const FIRST_FILTER = { requests: 'pending' };

/* The rows of a long list drawn at first, and added by "show more". */
const PAGE_ROWS = 25;

/* The conversations page: a person's colour by their id. */
/* The voice and audio of the dialog play through one player. */
let chatPlayer = null;

const CHAT_CARD = 'dc-sender-chat-card';

const CHAT_DRAFTS = 'dc-sender-chat-drafts';

/* The open dialog asks for new messages this often; the list, when the tab is hidden, this often. */
const CHAT_POLL = 3000;

const CHAT_HIDDEN_POLL = 20000;

/* The card on the right: as the admin left it; on a wide screen open at first. */
function savedCard() {
    const saved = window.localStorage?.getItem(CHAT_CARD);

    return saved === null || saved === undefined ? window.innerWidth >= 1400 : saved === '1';
}

function chatDrafts() {
    try {
        return JSON.parse(window.localStorage?.getItem(CHAT_DRAFTS) || '{}') || {};
    } catch (_) {
        return {};
    }
}

/* A short "ding" made on the spot (no sound file). */
function chatDing() {
    try {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        const ctx = new Ctx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(880, ctx.currentTime);
        osc.frequency.exponentialRampToValueAtTime(1320, ctx.currentTime + 0.08);
        gain.gain.setValueAtTime(0.0001, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.18, ctx.currentTime + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.35);
        osc.connect(gain).connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.4);
        osc.onended = () => ctx.close();
    } catch (_) {
        /* No sound: nothing lost. */
    }
}

/* A voice's bars: the same for the same message (seeded by its id). */
function chatBars(id, count = 36) {
    let seed = (Number(id) || 1) * 9301 + 49297;
    const bars = [];

    for (let i = 0; i < count; i++) {
        seed = (seed * 9301 + 49297) % 233280;
        bars.push(25 + Math.round((seed / 233280) * 75));
    }

    return bars;
}

const CHAT_COLORS = [
    'bg-brand-100 text-brand-700 dark:bg-brand-500/20 dark:text-brand-300',
    'bg-success-100 text-success-700 dark:bg-success-500/20 dark:text-success-300',
    'bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-300',
    'bg-error-100 text-error-700 dark:bg-error-500/20 dark:text-error-300',
    'bg-blue-light-100 text-blue-light-700 dark:bg-blue-light-500/20 dark:text-blue-light-300',
    'bg-orange-100 text-orange-700 dark:bg-orange-500/20 dark:text-orange-300',
];

/* The links page: what narrows it (the owner, 12-04: more days, more filters). */
const LINK_FILTERS = { period: '7d', from: '', to: '', who: 'all', kind: '', name: '', post: '', group: '', device: '', visitor: '', step: '' };

/* Whose visits the links page shows (the owner, 12-04): everybody by default, ours, the others. */
const LINK_WHO = ['all', 'ours', 'others'];

const LINK_PERIODS = ['today', 'yesterday', '7d', '30d', 'month', 'last_month', 'all', 'custom'];

/* The tables of the links pages that sort by a press on a column. */
const LINK_SORTED_TABS = ['posts', 'groups', 'links', 'devices'];

/* The table each links page shows. */
/* The links page's tables, one tab each (the owner, 12-16: one page, was five); ?tab= opens one. */
const LINK_TABS = ['posts', 'groups', 'links', 'days', 'devices'];

function firstLinkTab() {
    const asked = new URLSearchParams(window.location.search).get('tab');

    return LINK_TABS.includes(asked) ? asked : 'posts';
}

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

        /* How many rows of a long list are drawn (12-18: the posts page ran to 120 rows); more on a press. */
        shown: PAGE_ROWS,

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
        linkTab: firstLinkTab(),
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
        /* The list: everyone or only the unread ones. */
        chatList: 'all',
        /* Long messages opened in full: id => true. */
        chatExpanded: {},
        /* Scrolled up from the end; something new came below meanwhile. */
        chatAway: false,
        chatNew: false,
        /* The answers on their way, shown at once (Telegram's clock). */
        chatSending: [],
        /* The answer quotes this message / changes this one of the admin. */
        chatReply: null,
        chatEditing: null,
        /* Files picked, pasted or dropped: { file, url, name, size, image }. */
        chatFiles: [],
        chatDrag: false,
        /* The photo viewer: { items: [{ url, kind, name, download }], index } or null. */
        chatViewer: null,
        /* The person's card on the right (remembered), the note typed in it. */
        chatCard: savedCard(),
        chatNote: null,
        /* Search in the open dialog. */
        chatSearch: null,
        /* The voice or audio playing: { id, playing, at, length, speed }. */
        chatAudio: { id: null, playing: false, at: 0, length: 0, speed: 1 },
        /* The "Unread" line: the first message not seen when the dialog was opened. */
        chatUnreadFrom: null,
        /* A message to light up after a jump to it. */
        chatLit: null,
        chatTimer: null,
        chatPolling: false,
        chatListAt: 0,
        /* Files Telegram did not give (an earlier bot's): id => true. */
        chatBroken: {},
        /* The unread total last seen: more = a sound and "(N)" in the tab. */
        chatHeard: null,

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

            if (this.part === 'chats') {
                this.chatStart();
            }
        },

        destroy() {
            clearInterval(this.timer);
            clearInterval(this.chatTimer);
            chatPlayer?.pause();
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

                    if (this.part === 'chats') {
                        this.chatHear();
                    }
                }

                /* Our addresses: the list in the box once it is known. */
                if (this.page === 'links_people' && this.ipsDraft === null && this.extra?.our_ips) {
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
            this.shown = PAGE_ROWS;
            this.load();
        },

        /* The overview's days that had anything at all (12-18: a table of zeros said nothing). */
        busyDays() {
            return (this.stats?.days ?? []).filter((day) => day.posts || day.copies || day.failed || day.leads);
        },

        /* "Show more": the next rows of a long list. */
        more() {
            this.shown += PAGE_ROWS;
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
            this.shown = PAGE_ROWS;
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
                    { value: 'expired', label: t.users.filters.expired, total: c.expired },
                    { value: 'all', label: t.users.filters.all, total: (c.pending ?? 0) + (c.approved ?? 0) + (c.rejected ?? 0) + (c.blocked ?? 0) + (c.expired ?? 0) + (c.new ?? 0) },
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

        /* The open dialog asks for new messages every few seconds; a hidden tab only watches the list. */
        chatStart() {
            this.chatTimer = setInterval(() => {
                if (document.visibilityState === 'visible') {
                    this.chatPoll();
                } else if (Date.now() - (this.chatListAt || 0) >= CHAT_HIDDEN_POLL) {
                    this.chatListAt = Date.now();
                    this.loadRows().then((rows) => {
                        if (rows !== null) {
                            this.rows = rows;
                            this.chatHear();
                        }
                    }).catch(() => {});
                }
            }, CHAT_POLL);

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    this.chatTitle(0);
                }
            });

            window.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    if (this.chatViewer) {
                        this.chatViewer = null;
                    } else if (this.chatSearch !== null) {
                        this.chatSearch = null;
                    } else if (this.chatEditing || this.chatReply) {
                        this.chatCancel();
                    }
                } else if (this.chatViewer && (event.key === 'ArrowRight' || event.key === 'ArrowLeft')) {
                    this.chatView(event.key === 'ArrowRight' ? 1 : -1);
                }
            });
        },

        /* New messages of the open dialog (only the ones after the last shown). */
        async chatPoll() {
            if (!this.thread || this.chatPolling || this.chatSending.length) {
                return;
            }

            const id = this.thread.user.id;
            const after = Math.max(0, ...this.thread.messages.map((m) => m.id));
            this.chatPolling = true;

            try {
                const json = await requestJson(this.url('chat', id) + '?after=' + after);

                if (!this.thread || this.thread.user.id !== id || !json.messages.length) {
                    return;
                }

                const known = new Set(this.thread.messages.map((m) => m.id));
                const fresh = json.messages.filter((m) => !known.has(m.id));

                if (!fresh.length) {
                    return;
                }

                this.thread.messages = [...this.thread.messages, ...fresh];
                this.thread.user = json.user;
                this.$store.dcSenderBadge?.set((this.data?.counts?.pending ?? 0) + (json.unread ?? 0));
                this.chatArrived(fresh.some((m) => m.direction === 'in'));
            } catch (_) {
                /* The next try comes in a few seconds. */
            } finally {
                this.chatPolling = false;
            }
        },

        /* Something new came into the open dialog: down to it, or "new below" while reading above. */
        chatArrived(fromPerson) {
            if (!this.chatAway) {
                this.$nextTick(() => this.chatToBottom());
            } else {
                this.chatNew = true;
            }

            if (fromPerson && document.visibilityState !== 'visible') {
                chatDing();
            }
        },

        /* The list came: more unread than before = a sound, and "(N)" in the tab while it is hidden. */
        chatHear() {
            const total = this.chatUnread();

            if (this.chatHeard !== null && total > this.chatHeard) {
                chatDing();

                if (document.visibilityState !== 'visible') {
                    this.chatTitle(total);
                }
            }

            this.chatHeard = total;
        },

        chatTitle(count) {
            const base = document.title.replace(/^\(\d+\)\s/, '');
            document.title = count > 0 ? `(${count}) ${base}` : base;
        },

        async openChat(id, quiet = false) {
            const first = this.chatOpen !== id;

            if (first) {
                this.chatSaveDraft();
                this.chatOpen = id;
                this.thread = null;
                this.chatFilter = 'all';
                this.chatExpanded = {};
                this.chatAway = false;
                this.chatNew = false;
                this.chatReply = null;
                this.chatEditing = null;
                this.chatFiles = [];
                this.chatSearch = null;
                this.chatNote = null;
                this.chatUnreadFrom = null;
                this.chatText = chatDrafts()[id] ?? '';
                this.$nextTick(() => this.chatGrow(this.chatEl('input')));
            }

            try {
                const json = await requestJson(this.url('chat', id));

                if (this.chatOpen !== id) {
                    return;
                }

                const lastId = (thread) => Math.max(0, ...(thread?.messages ?? []).map((m) => m.id));
                const grew = !this.thread || lastId(json) !== lastId(this.thread);

                /* A refresh keeps the earlier messages already shown above. */
                if (!first && this.thread) {
                    const oldest = Math.min(...json.messages.map((m) => m.id));
                    const earlier = this.thread.messages.filter((m) => m.id < oldest);

                    if (earlier.length > 0) {
                        json.messages = [...earlier, ...json.messages];
                        json.more = this.thread.more;
                    }

                    json.card = json.card ?? this.thread.card;
                }

                if (first) {
                    this.chatUnreadFrom = json.first_unread ?? null;
                }

                this.thread = json;

                if (this.chatNote === null) {
                    this.chatNote = json.card?.note ?? '';
                }

                const row = this.rows.find((c) => c.user?.id === id);

                if (row) {
                    row.unread = 0;
                    this.chatHeard = this.chatUnread();
                }

                this.$store.dcSenderBadge?.set((this.data?.counts?.pending ?? 0) + (json.unread ?? 0));

                if (first) {
                    this.$nextTick(() => this.chatLand(id));

                    const url = new URL(window.location.href);
                    url.searchParams.set('user', id);
                    window.history.replaceState({}, '', url);
                } else if (grew) {
                    this.chatArrived(false);
                }
            } catch (error) {
                if (!quiet) {
                    notify(error?.message || t.load_failed, false);
                }
            }
        },

        /* The answer: text, files, a quote - or the change of the admin's own text. */
        async sendChat() {
            if (this.chatEditing) {
                return this.saveEdit();
            }

            const text = this.chatText.trim();
            const files = this.chatFiles;
            const reply = this.chatReply;

            if (!this.thread || (text === '' && !files.length) || this.chatSending.length) {
                return;
            }

            const id = this.thread.user.id;
            const before = Math.max(0, ...this.thread.messages.map((m) => m.id));
            const now = new Date().toISOString();
            const replyShown = reply ? { id: reply.id, direction: reply.direction, via: reply.via, kind: reply.kind, text: reply.text } : null;

            /* Shown at once, with the clock; the real ones replace them. */
            this.chatSending = files.length
                ? files.map((f, i) => ({
                    id: 'sending-' + i, direction: 'out', via: 'panel', at: now, sending: true,
                    kind: f.image ? 'photo' : 'document', text: i === 0 ? text || null : null,
                    local: f.url, media: { name: f.name, size: f.size }, reply: i === 0 ? replyShown : null,
                }))
                : [{ id: 'sending-0', direction: 'out', via: 'panel', kind: 'text', text, at: now, sending: true, reply: replyShown }];

            this.chatText = '';
            this.chatFiles = [];
            this.chatReply = null;
            this.chatSaveDraft();
            this.$nextTick(() => {
                this.chatGrow(this.chatEl('input'));
                this.chatToBottom();
            });

            const form = new FormData();

            if (text !== '') {
                form.append('text', text);
            }

            if (reply?.chat_message_id) {
                form.append('reply_to', reply.chat_message_id);
            }

            files.forEach((f) => form.append('files[]', f.file, f.name));

            let failed = null;

            try {
                const response = await fetch(this.url('chatSend', id), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                    },
                    credentials: 'same-origin',
                    body: form,
                });
                const json = await response.json().catch(() => ({}));

                if (!response.ok) {
                    /* 413: the web server took less than the files weigh. */
                    failed = response.status === 413 ? t.chats.too_large_server : (json.message || `HTTP ${response.status}`);
                }
            } catch (error) {
                failed = error?.message || t.load_failed;
            }

            this.chatSending = [];
            await this.openChat(id, true);

            /* Telegram refused it: it stays in the dialog with the reason. Not even kept: all back in the box. */
            const kept = (this.thread?.messages ?? []).some((m) => m.id > before && m.direction === 'out' && m.via === 'panel');

            if (failed && !kept) {
                this.chatText = text;
                this.chatFiles = files;
                this.chatReply = reply;
                notify(failed, false);
            } else {
                files.forEach((f) => URL.revokeObjectURL(f.url));
            }

            this.$nextTick(() => this.chatToBottom());
            this.load(true);
        },

        /* The admin's own text into the box to change it (↑ in an empty box: the last one). */
        startEdit(message) {
            if (!message?.can_edit) {
                return;
            }

            this.chatReply = null;
            this.chatEditing = message;
            this.chatText = message.text || '';
            this.$nextTick(() => {
                this.chatGrow(this.chatEl('input'));
                this.chatEl('input')?.focus();
            });
        },

        async saveEdit() {
            const message = this.chatEditing;
            const text = this.chatText.trim();

            if (!message || text === '' || this.busy) {
                return;
            }

            if (text === (message.text || '')) {
                this.chatCancel();

                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(this.url('chatMessage', message.id), 'PATCH', { text });
                const row = this.thread?.messages.find((m) => m.id === message.id);

                if (row && json.row) {
                    Object.assign(row, json.row);
                }

                this.chatCancel();
            } catch (error) {
                notify(error?.message || t.load_failed, false);
            } finally {
                this.busy = false;
            }
        },

        async deleteMessage(message) {
            if (!message?.can_delete || !window.confirm(t.chats.confirm_delete)) {
                return;
            }

            try {
                const json = await requestJson(this.url('chatMessage', message.id), 'DELETE');
                const row = this.thread?.messages.find((m) => m.id === message.id);

                if (row) {
                    Object.assign(row, { deleted: true, can_edit: false, can_delete: false });
                }

                notify(json.message, true);
            } catch (error) {
                notify(error?.message || t.load_failed, false);
            }
        },

        startReply(message) {
            if (!message?.chat_message_id) {
                return;
            }

            this.chatEditing = null;
            this.chatReply = message;
            this.$nextTick(() => this.chatEl('input')?.focus());
        },

        chatCancel() {
            if (this.chatEditing) {
                this.chatText = chatDrafts()[this.chatOpen] ?? '';
            }

            this.chatEditing = null;
            this.chatReply = null;
            this.$nextTick(() => this.chatGrow(this.chatEl('input')));
        },

        copyText(message) {
            navigator.clipboard?.writeText(message.text || '').then(() => notify(t.chats.copied_text, true)).catch(() => {});
        },

        /* ---- Files: picked, pasted, dropped ---- */

        chatAdd(list) {
            const room = 10 - this.chatFiles.length;
            const files = Array.from(list || []).slice(0, Math.max(0, room));

            for (const file of files) {
                if (file.size > 50 * 1024 * 1024) {
                    notify(t.chats.too_big.replace(':name', file.name), false);
                    continue;
                }

                this.chatFiles.push({
                    file,
                    name: file.name || 'file',
                    size: file.size,
                    image: /^image\/(jpeg|png|webp)$/.test(file.type),
                    url: URL.createObjectURL(file),
                });
            }

            if (list && list.length > files.length) {
                notify(t.chats.ten_files, false);
            }

            this.$nextTick(() => this.chatEl('input')?.focus());
        },

        chatRemoveFile(index) {
            const [gone] = this.chatFiles.splice(index, 1);

            if (gone) {
                URL.revokeObjectURL(gone.url);
            }
        },

        chatPaste(event) {
            const files = Array.from(event.clipboardData?.files || []);

            if (files.length) {
                event.preventDefault();
                this.chatAdd(files);
            }
        },

        chatDrop(event) {
            this.chatDrag = false;

            if (event.dataTransfer?.files?.length) {
                this.chatAdd(event.dataTransfer.files);
            }
        },

        /* ---- Drafts: what was typed stays with the person ---- */

        chatSaveDraft() {
            if (this.chatOpen === null || this.chatEditing) {
                return;
            }

            const drafts = chatDrafts();
            const text = (this.chatText || '').trim();

            if (text) {
                drafts[this.chatOpen] = this.chatText;
            } else {
                delete drafts[this.chatOpen];
            }

            try {
                window.localStorage?.setItem(CHAT_DRAFTS, JSON.stringify(drafts));
            } catch (_) {
                /* A full storage: the draft is only lost. */
            }
        },

        chatDraftOf(userId) {
            return this.chatOpen === userId ? '' : (chatDrafts()[userId] ?? '');
        },

        /* ---- Scrolling ---- */

        /* Back to the list (small screens), the address without ?user=. */
        closeChat() {
            this.chatSaveDraft();
            this.chatOpen = null;
            this.thread = null;

            const url = new URL(window.location.href);
            url.searchParams.delete('user');
            window.history.replaceState({}, '', url);
        },

        /*
         * A dialog just opened: at the first unread one, else at the end. The
         * messages are drawn a moment later than the data comes: tried again
         * until they are there.
         */
        chatLand(id, tries = 15) {
            const box = this.chatEl('scroll');
            const line = this.chatUnreadFrom ? box?.querySelector('[data-unread-line]') : null;
            const drawn = box && box.querySelector('[data-message]') && (!this.chatUnreadFrom || line);

            if (this.chatOpen !== id) {
                return;
            }

            if (!drawn) {
                if (tries > 0) {
                    setTimeout(() => this.chatLand(id, tries - 1), 80);
                }

                return;
            }

            if (line) {
                box.scrollTop = Math.max(0, line.offsetTop - box.offsetTop - 12);
                this.chatScrolled(box);
            } else {
                this.chatToBottom();
            }
        },

        /* The dialog's own elements (refs inside x-if templates are not seen from the methods). */
        chatEl(name) {
            return document.querySelector(`[data-chat="${name}"]`);
        },

        chatToBottom() {
            const box = this.chatEl('scroll');

            if (box) {
                box.scrollTop = box.scrollHeight;
            }

            this.chatAway = false;
            this.chatNew = false;
        },

        /* Near the top: the earlier ones come by themselves; far from the end: the "down" button. */
        chatScrolled(box) {
            if (!box) {
                return;
            }

            this.chatAway = box.scrollHeight - box.scrollTop - box.clientHeight > 160;

            if (!this.chatAway) {
                this.chatNew = false;
            }

            if (box.scrollTop < 120 && this.thread?.more && !this.chatOlder && this.chatFilter === 'all' && this.chatSearch === null) {
                this.loadOlder();
            }
        },

        /* To a quoted message: scrolled to and lit up a moment. */
        chatJump(id) {
            const el = id ? this.chatEl('scroll')?.querySelector(`[data-message="${id}"]`) : null;

            if (!el) {
                notify(t.chats.not_loaded, false);

                return;
            }

            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            this.chatLit = id;
            setTimeout(() => {
                if (this.chatLit === id) {
                    this.chatLit = null;
                }
            }, 1600);
        },

        /* The answer box grows with its text, up to about 8 lines. */
        chatGrow(el) {
            if (!el) {
                return;
            }

            el.style.height = 'auto';
            el.style.height = Math.min(el.scrollHeight, 200) + 'px';
        },

        chatKey(event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !window.matchMedia('(pointer: coarse)').matches) {
                event.preventDefault();
                this.sendChat();
            } else if (event.key === 'ArrowUp' && this.chatText === '' && !this.chatEditing) {
                const last = [...(this.thread?.messages ?? [])].reverse().find((m) => m.can_edit);

                if (last) {
                    event.preventDefault();
                    this.startEdit(last);
                }
            }
        },

        /* The messages before the ones shown. */
        async loadOlder() {
            if (!this.thread || this.chatOlder || !this.thread.messages.length) {
                return;
            }

            const id = this.thread.user.id;
            const box = this.chatEl('scroll');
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

        /* ---- What is shown ---- */

        /* The whole dialog, only what was written to the admin and the admin's answers, or what the search finds. */
        chatMessages() {
            const all = this.thread?.messages ?? [];
            const query = (this.chatSearch ?? '').trim().toLowerCase();

            if (query) {
                return all.filter((m) => (m.text || '').toLowerCase().includes(query) || (m.media?.name || '').toLowerCase().includes(query));
            }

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

        /* Who wrote it, above a run of messages. */
        chatAuthor(message) {
            const who = this.chatWho(message);

            if (who === 'bot') {
                return '🤖 ' + t.chats.bot;
            }

            if (who === 'admin') {
                return message.admin || (message.via === 'bot' ? t.chats.admin_in_bot : t.chats.you);
            }

            return this.thread?.user?.name ?? '';
        },

        /* One line of a conversation in the list: "Вы: ..." for the admin's, "Бот: ..." for the bot's, the draft first. */
        chatPreview(message, userId = null) {
            const draft = userId !== null ? this.chatDraftOf(userId) : '';

            if (draft) {
                return { draft: true, text: draft.replace(/\s+/g, ' ') };
            }

            if (!message) {
                return { text: '' };
            }

            const who = this.chatWho(message);

            if (who === 'press') {
                return { text: `${t.chats.pressed}: ${message.text || '…'}` };
            }

            const kind = message.kind !== 'text' ? (t.chats.kinds[message.kind] ?? message.kind) + (message.text ? ' ' : '') : '';
            const body = (message.error ? '⚠ ' : '') + kind + (message.text || '');
            const prefix = { admin: `${t.chats.you}: `, bot: `${t.chats.bot}: ` }[who] ?? '';

            return { text: prefix + body };
        },

        chatKind(kind) {
            return kind === 'text' ? '' : (t.chats.kinds[kind] ?? kind);
        },

        /* The list on the left: everyone, or the ones with unread messages. */
        chatRows() {
            return this.chatList === 'unread' ? this.rows.filter((c) => c.unread > 0) : this.rows;
        },

        chatUnread() {
            return this.rows.reduce((sum, c) => sum + (c.unread || 0), 0);
        },

        /*
         * The dialog as Telegram shows it: a day line where the day changes,
         * the "Unread" line, the sender's name only on the first of a run.
         */
        chatItems() {
            const list = [...this.chatMessages(), ...this.chatSending];
            const items = [];
            let day = null;
            let prev = null;

            for (const message of list) {
                const date = new Date(message.at);
                const key = date.toDateString();

                if (key !== day) {
                    items.push({ key: 'day-' + key, day: this.chatDay(date) });
                    day = key;
                    prev = null;
                }

                if (this.chatUnreadFrom && message.id === this.chatUnreadFrom && this.chatSearch === null) {
                    items.push({ key: 'unread', unread: true });
                    prev = null;
                }

                const who = this.chatWho(message);
                const author = who === 'admin' ? (message.admin || message.via) : who;
                const first = !prev || prev.author !== author || date - prev.date > 10 * 60 * 1000;

                items.push({ key: 'm-' + message.id, message, who, first });
                prev = { author, date };
            }

            return items;
        },

        chatDay(date) {
            const today = new Date();
            const yesterday = new Date();
            yesterday.setDate(today.getDate() - 1);

            if (date.toDateString() === today.toDateString()) {
                return t.chats.today;
            }

            if (date.toDateString() === yesterday.toDateString()) {
                return t.chats.yesterday;
            }

            /* The months from the panel's own words: a browser may not know Uzbek ("M12 1"). */
            const text = t.chats.date_format.replace(':d', date.getDate()).replace(':m', t.chats.months[date.getMonth()]);

            return date.getFullYear() !== today.getFullYear() ? `${text} ${date.getFullYear()}` : text;
        },

        chatClock(at) {
            if (!at) {
                return '';
            }

            const date = new Date(at);

            return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
        },

        /* In the list: the time today, "Вчера", else the date. */
        chatWhen(at) {
            if (!at) {
                return '';
            }

            const date = new Date(at);
            const day = this.chatDay(date);

            return day === t.chats.today
                ? this.chatClock(at)
                : (day === t.chats.yesterday ? day : `${String(date.getDate()).padStart(2, '0')}.${String(date.getMonth() + 1).padStart(2, '0')}`);
        },

        /* "5 мин назад", "вчера в 16:09", "3 декабря". */
        chatAgo(at) {
            if (!at) {
                return '—';
            }

            const date = new Date(at);
            const minutes = Math.round((Date.now() - date) / 60000);

            if (minutes < 1) {
                return t.chats.just_now;
            }

            if (minutes < 60) {
                return t.chats.minutes_ago.replace(':n', minutes);
            }

            const day = this.chatDay(date);

            return day === t.chats.today || day === t.chats.yesterday
                ? `${day.toLowerCase()} ${this.chatClock(at)}`
                : day;
        },

        chatInitials(name) {
            const words = String(name || '').replace(/[^\p{L}\p{N}\s]/gu, '').trim().split(/\s+/).filter(Boolean);

            return words.length ? words.slice(0, 2).map((w) => w[0]).join('').toUpperCase() : '?';
        },

        chatColor(id) {
            return CHAT_COLORS[Math.abs(Number(id) || 0) % CHAT_COLORS.length];
        },

        /* Telegram's "Bad Request: chat not found" said the way the admin understands it. */
        chatError(error) {
            const text = String(error || '');
            const bot = this.bot?.username ? '@' + this.bot.username : t.chats.bot;

            if (/chat not found/i.test(text)) {
                return t.chats.errors.not_started.replace(':bot', bot);
            }

            if (/blocked by the user/i.test(text)) {
                return t.chats.errors.blocked;
            }

            if (/deactivated/i.test(text)) {
                return t.chats.errors.deactivated;
            }

            return text;
        },

        /* The admin's last word did not reach the person: why, above the answer box. */
        chatCantWrite() {
            const last = [...(this.thread?.messages ?? [])].reverse().find((m) => m.direction === 'out' && m.via !== 'auto' && !m.deleted);

            return last?.error ? this.chatError(last.error) : null;
        },

        chatLong(message) {
            const text = String(message.text || '');

            return text.length > 600 || text.split('\n').length > 12;
        },

        /* The text with its search word lit, safe to put as HTML. */
        chatMark(text) {
            const safe = String(text || '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const linked = safe.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer" class="underline underline-offset-2">$1</a>');
            const query = (this.chatSearch ?? '').trim();

            if (!query) {
                return linked;
            }

            const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            return linked.replace(new RegExp(`(${escaped})(?![^<]*>)`, 'gi'), '<mark class="rounded bg-warning-200 px-0.5 text-gray-900">$1</mark>');
        },

        /* A quoted message in one line. */
        chatQuote(reply) {
            if (!reply) {
                return { who: '', text: '' };
            }

            if (!reply.id) {
                return { who: '', text: t.chats.quote_gone };
            }

            const who = this.chatWho(reply);
            const name = { person: this.thread?.user?.name, press: this.thread?.user?.name, bot: t.chats.bot, admin: t.chats.you }[who];

            return { who: name ?? '', text: (reply.kind !== 'text' ? (t.chats.kinds[reply.kind] ?? reply.kind) + ' ' : '') + (reply.text || '') };
        },

        /* ---- Files in the dialog ---- */

        chatSrc(message) {
            return message.local || message.file;
        },

        chatDownload(message) {
            return message.file ? message.file + '?download=1' : message.local;
        },

        /* A photo's box: its own proportions, at most 320 wide and 360 high. */
        chatBox(message) {
            const w = Number(message.media?.width) || 0;
            const h = Number(message.media?.height) || 0;

            if (!w || !h) {
                return 'width: 260px; min-height: 120px';
            }

            const scale = Math.min(1, 320 / w, 360 / h);

            return `width: ${Math.max(120, Math.round(w * scale))}px; aspect-ratio: ${w} / ${h}`;
        },

        chatSize(bytes) {
            const n = Number(bytes) || 0;

            if (n >= 1024 * 1024) {
                return (n / 1024 / 1024).toFixed(1) + ' MB';
            }

            return n >= 1024 ? Math.round(n / 1024) + ' KB' : (n ? n + ' B' : '');
        },

        /* The file's extension, coloured by its family. */
        chatExt(message) {
            const name = message.media?.name || '';
            const ext = (name.includes('.') ? name.split('.').pop() : (message.media?.mime || '').split('/').pop() || message.kind).slice(0, 4).toUpperCase();
            const tone = /PDF/.test(ext) ? 'bg-error-500' : /XLS|CSV/.test(ext) ? 'bg-success-500' : /DOC|TXT|RTF/.test(ext) ? 'bg-blue-light-500' : /ZIP|RAR|7Z/.test(ext) ? 'bg-warning-500' : 'bg-gray-500';

            return { ext: ext || 'FILE', tone };
        },

        chatDuration(seconds) {
            const s = Math.max(0, Math.round(Number(seconds) || 0));

            return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
        },

        chatBars(message) {
            return chatBars(message.id);
        },

        /* Play / pause a voice or audio; one at a time. */
        chatPlay(message) {
            if (!chatPlayer) {
                chatPlayer = new Audio();
                chatPlayer.addEventListener('timeupdate', () => {
                    this.chatAudio.at = chatPlayer.currentTime;
                    this.chatAudio.length = Number.isFinite(chatPlayer.duration) ? chatPlayer.duration : this.chatAudio.length;
                });
                chatPlayer.addEventListener('ended', () => {
                    this.chatAudio.playing = false;
                    this.chatAudio.at = 0;
                });
                chatPlayer.addEventListener('pause', () => {
                    this.chatAudio.playing = false;
                });
                chatPlayer.addEventListener('play', () => {
                    this.chatAudio.playing = true;
                });
                chatPlayer.addEventListener('error', () => {
                    this.chatAudio.playing = false;
                    notify(t.chats.file_gone, false);
                });
            }

            if (this.chatAudio.id === message.id) {
                chatPlayer.paused ? chatPlayer.play() : chatPlayer.pause();

                return;
            }

            chatPlayer.pause();
            chatPlayer.src = this.chatSrc(message);
            chatPlayer.playbackRate = this.chatAudio.speed;
            this.chatAudio = { ...this.chatAudio, id: message.id, at: 0, length: Number(message.media?.duration) || 0 };
            chatPlayer.play().catch(() => {});
        },

        chatSeek(message, event) {
            if (this.chatAudio.id !== message.id || !chatPlayer) {
                this.chatPlay(message);

                return;
            }

            const box = event.currentTarget.getBoundingClientRect();
            const share = Math.min(1, Math.max(0, (event.clientX - box.left) / box.width));
            const length = this.chatAudio.length || Number(message.media?.duration) || 0;

            if (length) {
                chatPlayer.currentTime = share * length;
            }
        },

        chatSpeed() {
            const speeds = [1, 1.5, 2];
            this.chatAudio.speed = speeds[(speeds.indexOf(this.chatAudio.speed) + 1) % speeds.length];

            if (chatPlayer) {
                chatPlayer.playbackRate = this.chatAudio.speed;
            }
        },

        /* How much of this one is played, 0..1. */
        chatPlayed(message) {
            if (this.chatAudio.id !== message.id) {
                return 0;
            }

            const length = this.chatAudio.length || Number(message.media?.duration) || 0;

            return length ? this.chatAudio.at / length : 0;
        },

        /* The photo viewer: every photo of the dialog shown, ← → to go through them. */
        chatOpenViewer(message) {
            const byId = new Map();

            for (const m of [...(this.thread?.card?.media ?? []), ...(this.thread?.messages ?? [])]) {
                if (m.kind === 'photo' && m.file && !m.deleted && !this.chatBroken[m.id]) {
                    byId.set(m.id, m);
                }
            }

            const photos = [...byId.values()].sort((a, b) => a.id - b.id);
            const items = photos.map((m) => ({ id: m.id, url: m.file, download: m.file + '?download=1', text: m.text, at: m.at }));
            const index = Math.max(0, items.findIndex((i) => i.id === message.id));

            if (!items.length) {
                items.push({ id: message.id, url: this.chatSrc(message), download: this.chatDownload(message), text: message.text, at: message.at });
            }

            this.chatViewer = { items, index };
        },

        chatView(step) {
            if (!this.chatViewer) {
                return;
            }

            const n = this.chatViewer.items.length;
            this.chatViewer.index = (this.chatViewer.index + step + n) % n;
        },

        /* ---- The person's card ---- */

        toggleCard() {
            this.chatCard = !this.chatCard;
            window.localStorage?.setItem(CHAT_CARD, this.chatCard ? '1' : '0');
        },

        async saveNote() {
            if (!this.thread || this.chatNote === null || this.chatNote === (this.thread.card?.note ?? '')) {
                return;
            }

            await this.act(this.url('usersUpdate', this.thread.user.id), 'PATCH', { note: this.chatNote.trim() || null }, () => {
                if (this.thread?.card) {
                    this.thread.card.note = this.chatNote.trim() || null;
                }
            });
        },

        /* What may be done with the person now: let in, turn away, block, unblock. */
        chatVerdicts() {
            const status = this.thread?.user?.status;

            if (status === 'approved') {
                return ['block'];
            }

            if (status === 'blocked') {
                return ['unblock'];
            }

            return status === 'rejected' ? ['approve'] : ['approve', 'reject'];
        },

        chatCopyId() {
            navigator.clipboard?.writeText(String(this.thread?.user.telegram_user_id ?? ''))
                .then(() => notify(t.chats.copied, true))
                .catch(() => {});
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

        linkTabs() {
            return LINK_TABS.map((value) => ({ value, label: value === 'days' ? t.links.tabs.time : t.links.tabs[value] }));
        },

        /* A tab shown, kept in the address so a reload opens it again. */
        setLinkTab(value) {
            this.linkTab = value;

            const url = new URL(window.location.href);

            if (value === 'posts') {
                url.searchParams.delete('tab');
            } else {
                url.searchParams.set('tab', value);
            }

            window.history.replaceState(null, '', url);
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

        /* Off asks for the password: closed or wrong - the switch goes back. */
        toggle(event = null) {
            const box = event?.target ?? null;

            this.act(this.endpoints.update, 'PATCH', { enabled: !this.bot.enabled }).then((done) => {
                if (!done && box) {
                    box.checked = this.bot.enabled;
                }
            });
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
