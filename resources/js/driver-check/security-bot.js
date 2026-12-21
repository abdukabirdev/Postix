/*
|--------------------------------------------------------------------------
| The profile bot (Zanjeer Security)
|--------------------------------------------------------------------------
|
| A bot people add to their own Telegram profile (Telegram Business ->
| Chatbots); Telegram then sends it every message of that profile's
| private chats. One component for its three pages and its card on the
| control desk:
|
|   connection  the token, the switch, the business mode, the webhook
|   users       every employee of the base: uses the bot or not
|   profiles    the profiles the bot is added to
|   chats       every profile's chats as a messenger, the deleted ones kept
|   inbox       every update that came, newest first, live
|   control     the card on Monitoring > Пульт (the bot and its switch only)
|
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { everyVisible, stages } from './stages';
import { formatDate, formatNumber, formatRelative, EM_DASH } from './format';

const REFRESH = 15000;
const LIVE = 5000;

const CHAT_COLORS = [
    'bg-brand-100 text-brand-700 dark:bg-brand-500/20 dark:text-brand-300',
    'bg-success-100 text-success-700 dark:bg-success-500/20 dark:text-success-300',
    'bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-300',
    'bg-blue-light-100 text-blue-light-700 dark:bg-blue-light-500/20 dark:text-blue-light-300',
    'bg-orange-100 text-orange-700 dark:bg-orange-500/20 dark:text-orange-300',
    'bg-gray-200 text-gray-700 dark:bg-white/[0.08] dark:text-gray-300',
];

/* Which stages a page loads, in their order. */
const PAGE_STAGES = {
    connection: ['bot', 'hook'],
    users: ['bot', 'users'],
    profiles: ['bot', 'profiles'],
    chats: ['bot', 'chats', 'profiles'],
    inbox: ['bot', 'inbox', 'profiles'],
    control: ['bot'],
};

export function securityBotPage(config) {
    const t = config.translations;

    return {
        ...stages({ bot: 'loadBot', hook: 'loadHook', profiles: 'loadProfiles', inbox: 'loadInbox', chats: 'loadChats', users: 'loadUsers' }),

        t,
        page: config.page ?? 'control',
        endpoints: config.endpoints,

        data: null,
        loaded: false,
        loading: false,
        busy: false,

        token: '',
        replacing: false,
        /* The notices' switches: filled from the first answer, then only by the page. */
        options: { deleted: true, own: false },
        optionsFilled: false,
        hook: null,
        hookError: null,

        profiles: [],

        rows: [],
        filter: 'all',
        connection: '',
        search: '',
        limit: 100,
        /* The row opened under the list: its id, and the payloads asked for. */
        opened: null,
        payloads: {},

        /* Every employee and the bot for each; the filter is a number above the table. */
        users: [],
        usersCounts: {},
        usersFilter: 'all',
        usersSearch: '',

        /* The messenger: the chats, the one open (profile id : chat id), its messages. */
        chats: [],
        chatsFilter: 'all',
        chatsProfile: '',
        chatsSearch: '',
        openKey: null,
        thread: null,
        threadFilter: 'all',
        threadOlder: false,
        threadAway: false,

        timers: [],

        init() {
            const only = PAGE_STAGES[this.page] ?? PAGE_STAGES.control;

            /* "Incoming →" on the profiles page opens this page on one profile. */
            if (this.page === 'inbox') {
                this.connection = new URLSearchParams(window.location.search).get('connection') ?? '';
            }

            this.loading = true;
            this.loadStages(only).finally(() => {
                this.loading = false;
            });

            this.timers.push(everyVisible(REFRESH, () => {
                if (!this.busy) {
                    this.loadStage('bot');
                }
            }));

            if (this.page === 'profiles') {
                this.timers.push(everyVisible(REFRESH, () => this.loadStage('profiles')));
            }

            if (this.page === 'users') {
                this.timers.push(everyVisible(REFRESH * 2, () => this.loadStage('users')));
            }

            if (this.page === 'inbox') {
                this.timers.push(everyVisible(LIVE, () => this.loadNew()));
                this.$watch('search', () => this.loadStage('inbox'));
            }

            if (this.page === 'chats') {
                const asked = new URLSearchParams(window.location.search);
                this.chatsProfile = asked.get('profile') ?? '';

                if (asked.get('chat')) {
                    this.openChat(asked.get('chat'));
                }

                this.timers.push(everyVisible(REFRESH, () => this.refreshChats()));
                this.timers.push(everyVisible(LIVE * 2, () => this.refreshThread()));
                this.$watch('chatsSearch', () => this.loadStage('chats'));
            }
        },

        destroy() {
            this.timers.forEach((stop) => stop());
            this.timers = [];
            this.stopStages();
        },

        /* ---------------------------------------------------------------- the bot */

        async loadBot() {
            this.data = await requestJson(this.endpoints.show);
            this.loaded = true;

            if (!this.optionsFilled && this.data?.options) {
                this.options = { ...this.data.options };
                this.optionsFilled = true;
            }
        },

        async saveOptions() {
            const saved = await this.act(this.endpoints.options, 'PATCH', { ...this.options });

            if (!saved && this.data?.options) {
                this.options = { ...this.data.options };
            }
        },

        get bot() {
            return this.data?.bot ?? { connected: false };
        },

        get counts() {
            return this.data?.counts ?? {};
        },

        /* One line on where the bot stands, with its dot. */
        state() {
            const state = this.data?.state ?? {};

            if (!this.bot.connected) {
                return { tone: 'bg-gray-300 dark:bg-gray-600', text: t.state.none, card: 'off' };
            }

            if (!this.bot.enabled) {
                return { tone: 'bg-gray-400', text: t.state.off, card: 'off' };
            }

            if (!this.bot.business) {
                return { tone: 'bg-warning-500', text: t.state.business_off, card: 'warn' };
            }

            const errorAt = state.error_at ? Date.parse(state.error_at) : 0;
            const updateAt = state.update_at ? Date.parse(state.update_at) : 0;

            if (errorAt > updateAt) {
                return {
                    tone: 'bg-error-500',
                    text: t.state.error.replace(':time', this.time(state.error_at)).replace(':error', state.error ?? ''),
                    card: 'bad',
                };
            }

            if (!updateAt) {
                return { tone: 'bg-warning-500', text: t.state.waiting, card: 'warn' };
            }

            return { tone: 'bg-success-500', text: t.state.on.replace(':time', this.time(state.update_at)), card: 'ok' };
        },

        get botLink() {
            return this.bot.username ? `https://t.me/${this.bot.username}` : '';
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
                await this.loadStage('bot');

                return true;
            } catch (error) {
                notify(error?.message || t.load_failed, false);

                return false;
            } finally {
                this.busy = false;
            }
        },

        async connect() {
            const done = await this.act(this.endpoints.connect, 'PUT', { token: this.token.trim() }, () => {
                this.token = '';
                this.replacing = false;
            });

            if (done) {
                this.loadStage('hook');
            }
        },

        disconnect() {
            if (window.confirm(t.confirm.disconnect)) {
                this.act(this.endpoints.disconnect, 'DELETE').then(() => {
                    this.hook = null;
                });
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

        /* ------------------------------------------------------------ the webhook */

        async loadHook() {
            if (!this.endpoints.hook) {
                return;
            }

            const json = await requestJson(this.endpoints.hook);
            this.hook = json.webhook;
            this.hookError = json.error ?? null;

            /* The bot was asked again: the business mode may be on now. */
            if (this.data?.bot && typeof json.business === 'boolean') {
                this.data.bot.business = json.business;
            }
        },

        /* What the webhook line says: working / without the profiles / elsewhere / not set. */
        hookState() {
            if (!this.hook) {
                return null;
            }

            if (this.hook.ours && this.hook.business) {
                return { tone: 'bg-success-500', text: t.bot.webhook_ok };
            }

            if (this.hook.ours) {
                return { tone: 'bg-warning-500', text: t.bot.webhook_no_business };
            }

            return this.hook.url
                ? { tone: 'bg-warning-500', text: t.bot.webhook_other.replace(':url', this.hook.url) }
                : { tone: 'bg-error-500', text: t.bot.webhook_none };
        },

        async setHook() {
            await this.act(this.endpoints.hookSet, 'POST');
            this.loadStage('hook');
        },

        recheck() {
            this.loadStage('hook');
        },

        /* ----------------------------------------------------------- the profiles */

        async loadProfiles() {
            const json = await requestJson(this.endpoints.profiles);
            this.profiles = json.profiles ?? [];
        },

        rightsLabel(rights) {
            if (!rights || rights.length === 0) {
                return t.profiles.no_rights;
            }

            return rights.map((key) => t.rights[key] ?? key).join(', ');
        },

        /* Whether the bot can write to the owner: the greeting or a notice went, or why not. */
        welcomeState(row) {
            if (row.welcome_error) {
                return { tone: 'bad', text: t.profiles.welcome_error, title: row.welcome_error };
            }

            return row.welcomed_at
                ? { tone: 'ok', text: t.profiles.welcome_ok, title: this.time(row.welcomed_at) }
                : { tone: '', text: t.profiles.welcome_none, title: '' };
        },

        /* Who let the profile in: an operator from the base by itself, the rest by the admin. */
        accessState(row) {
            const tones = { pending: 'warn', operator: 'ok', allowed: 'ok', admin: 'ok', denied: 'bad', banned: 'bad', paid: 'ok', expired: 'warn' };
            const until = row.paid_until && ['paid', 'expired'].includes(row.access)
                ? ' · ' + t.profiles.paid_until.replace(':time', this.time(row.paid_until))
                : '';

            return {
                tone: tones[row.access] ?? '',
                text: (t.profiles.access_states[row.access] ?? row.access) + until,
                title: row.request_error ? t.profiles.request_error.replace(':reason', row.request_error) : this.time(row.access_at ?? row.requested_at),
            };
        },

        /* The bot's terms: accepted (when) or not yet - nothing is kept before. */
        termsState(row) {
            return row.agreed_at
                ? { tone: '', text: t.profiles.terms_ok, title: this.time(row.agreed_at) }
                : { tone: 'warn', text: t.profiles.terms_no, title: '' };
        },

        /* What the owner changed for themselves in the bot (/settings). */
        profileNotes(row) {
            return [
                row.prefs?.paused ? t.profiles.paused : null,
                row.muted > 0 ? t.profiles.muted.replace(':n', this.number(row.muted)) : null,
            ].filter(Boolean).join(' · ');
        },

        /*
         * The person's status by hand (12-19): allowed, waits for the payment,
         * denied, ban - for every profile of theirs. Refused - the list goes back.
         */
        async setStatus(profileId, row, event) {
            const box = event?.target ?? null;
            const done = profileId ? await this.act(this.endpoints.status.replace('__ID__', profileId), 'POST', { status: box?.value }) : false;

            if (!done) {
                if (box) {
                    box.value = row.status ?? '';
                }

                return;
            }

            this.loadStage(this.page === 'users' ? 'users' : 'profiles');
        },

        /* No status by hand: what the bot decided by itself (one of ours, the admin, waits for the answer). */
        statusAuto(row) {
            return t.profiles.status_auto[row.access] ?? t.profiles.status_auto.pending;
        },

        profileHandle(row) {
            return [row.username ? '@' + row.username : null, 'ID ' + row.user_id].filter(Boolean).join(' · ');
        },

        /* ------------------------------------------------------------ the inbox */

        filters() {
            return Object.entries(t.inbox.filters).map(([value, label]) => ({ value, label }));
        },

        setFilter(value) {
            this.filter = value;
            this.opened = null;
            this.loadStage('inbox');
        },

        pickProfile() {
            this.opened = null;
            this.loadStage('inbox');
        },

        inboxQuery(after = 0) {
            const params = new URLSearchParams({ filter: this.filter, limit: String(this.limit) });

            if (this.connection) {
                params.set('connection', this.connection);
            }

            if (this.search.trim() !== '') {
                params.set('search', this.search.trim());
            }

            if (after > 0) {
                params.set('after', String(after));
            }

            return `${this.endpoints.inbox}?${params}`;
        },

        async loadInbox() {
            const json = await requestJson(this.inboxQuery());
            this.rows = json.rows ?? [];
        },

        /* Only what came since the newest row on the screen. */
        async loadNew() {
            if (!this.stages.inbox.loaded || this.stages.inbox.loading) {
                return;
            }

            try {
                const json = await requestJson(this.inboxQuery(this.rows[0]?.id ?? 0));
                const fresh = json.rows ?? [];

                if (fresh.length > 0) {
                    this.rows = [...fresh, ...this.rows].slice(0, Math.max(this.limit, 500));
                }
            } catch (_) {
                /* The next look tries again. */
            }
        },

        typeLabel(row) {
            return t.inbox.types[row.type] ?? row.type;
        },

        typeTone(row) {
            return {
                business_message: 'run',
                edited_business_message: 'warn',
                deleted_business_messages: 'bad',
                business_connection: 'ok',
            }[row.type] ?? '';
        },

        /* A deletion: what became of its notice to the owner. */
        noticeState(row) {
            if (row.type !== 'deleted_business_messages') {
                return null;
            }

            const tones = { sent: 'ok', off: '', own: '', paused: '', muted: '', burst: 'warn', failed: 'bad' };
            const state = row.notice ?? 'waiting';

            return {
                tone: tones[state] ?? 'warn',
                text: t.inbox.notices[state] ?? state,
                error: row.notify_error,
                again: state === 'failed' || (state === 'waiting' && !!row.notify_error),
            };
        },

        async resend(row) {
            const done = await this.act(this.endpoints.notice.replace('__ID__', row.id), 'POST');

            if (done) {
                this.loadStage('inbox');
            }
        },

        /* Small tags of a message: who deleted it, a warning about it, its file kept. */
        rowTags(row) {
            return [
                row.deleted_by ? { tone: row.deleted_by === 'owner' || row.type === 'deleted_business_messages' ? '' : 'bad', text: t.inbox.deleted_by[row.deleted_by] ?? row.deleted_by } : null,
                row.warned ? { tone: row.warned === 'name' || row.warned === 'view_once' ? 'run' : 'warn', text: t.inbox.warned[row.warned] ?? row.warned } : null,
                row.burst_id ? { tone: 'warn', text: t.inbox.burst_tag } : null,
                row.media === 'saved' ? { tone: '', text: t.inbox.media_saved } : null,
            ].filter(Boolean);
        },

        rowText(row) {
            if (row.text) {
                return row.text;
            }

            if (row.kind && row.kind !== 'text') {
                return `[${t.inbox.kinds[row.kind] ?? row.kind}]`;
            }

            return EM_DASH;
        },

        rowWho(row) {
            const chat = row.chat_name || (row.chat_id ? 'ID ' + row.chat_id : null);

            if (row.outgoing === true) {
                return [chat, t.inbox.out].filter(Boolean).join(' · ');
            }

            if (row.outgoing === false) {
                return [chat, t.inbox.in].filter(Boolean).join(' · ');
            }

            return [chat, row.from_name && row.from_name !== row.chat_name ? row.from_name : null].filter(Boolean).join(' · ') || EM_DASH;
        },

        async toggleRow(row) {
            if (this.opened === row.id) {
                this.opened = null;

                return;
            }

            this.opened = row.id;

            if (this.payloads[row.id] === undefined) {
                try {
                    const json = await requestJson(this.endpoints.payload.replace('__ID__', row.id));
                    this.payloads[row.id] = JSON.stringify(json.payload, null, 2);
                } catch (error) {
                    this.payloads[row.id] = error?.message || t.load_failed;
                }
            }
        },

        /* ------------------------------------------------------------ the employees */

        async loadUsers() {
            const json = await requestJson(this.endpoints.users);
            this.users = json.users ?? [];
            this.usersCounts = json.counts ?? {};
        },

        setUsersFilter(value) {
            this.usersFilter = this.usersFilter === value ? 'all' : value;
        },

        /* The employees shown: the filter, then the words; those using it first. */
        usersRows(inBase = true) {
            const words = this.usersSearch.trim().toLowerCase().replace(/^@/, '');
            const order = { using: 0, off: 1, not_using: 2 };

            return this.users
                .filter((row) => row.in_base === inBase)
                .filter((row) => !inBase || this.usersFilter === 'all' || row.group === this.usersFilter)
                .filter((row) => words === '' || `${row.name ?? ''} ${row.username ?? ''} ${row.telegram_id ?? ''}`.toLowerCase().includes(words))
                .sort((a, b) => (order[a.group] - order[b.group]) || String(a.name).localeCompare(String(b.name)));
        },

        userTone(row) {
            return {
                on: 'ok',
                paused: 'warn',
                no_terms: 'warn',
                waiting: 'warn',
                denied: 'bad',
                banned: 'bad',
                off: 'bad',
                started: 'run',
            }[row.state] ?? '';
        },

        /* Since when it is used, when it was removed, when the bot was opened. */
        userWhen(row) {
            const at = { using: row.connected_at, off: row.disconnected_at }[row.group] ?? row.started_at;
            const label = row.group === 'not_using' ? (row.started_at ? 'started' : null) : row.group;

            return at && label ? t.users.when_label[label].replace(':time', this.time(at)) : EM_DASH;
        },

        userChats(row) {
            return `${this.endpoints.chatsPage}?profile=${row.profile_id}`;
        },

        /* ------------------------------------------------------------ the chats */

        chatsQuery() {
            const params = new URLSearchParams({ filter: this.chatsFilter });

            if (this.chatsProfile) {
                params.set('profile', this.chatsProfile);
            }

            if (this.chatsSearch.trim() !== '') {
                params.set('search', this.chatsSearch.trim());
            }

            return `${this.endpoints.chats}?${params}`;
        },

        async loadChats() {
            const json = await requestJson(this.chatsQuery());
            this.chats = json.chats ?? [];
        },

        /* The list again without the skeleton: what came in moves up by itself. */
        async refreshChats() {
            if (!this.stages.chats?.loaded || this.stages.chats.loading) {
                return;
            }

            try {
                const json = await requestJson(this.chatsQuery());
                this.chats = json.chats ?? this.chats;
            } catch (_) {
                /* The next look tries again. */
            }
        },

        setChatsFilter(value) {
            this.chatsFilter = value;
            this.loadStage('chats');
        },

        get openChatRow() {
            return this.chats.find((chat) => chat.key === this.openKey) ?? null;
        },

        async openChat(key) {
            if (this.openKey === key && this.thread) {
                return;
            }

            this.openKey = key;
            this.thread = null;
            this.threadFilter = 'all';
            this.rememberChat();
            await this.loadThread();
        },

        closeChat() {
            this.openKey = null;
            this.thread = null;
            this.rememberChat();
        },

        /* The open chat in the address: a reload or a copied link opens it again. */
        rememberChat() {
            const url = new URL(window.location.href);

            if (this.openKey) {
                url.searchParams.set('chat', this.openKey);
            } else {
                url.searchParams.delete('chat');
            }

            window.history.replaceState(null, '', url);
        },

        threadUrl(before = 0) {
            const [profile, chat] = String(this.openKey).split(':');
            const params = new URLSearchParams({ filter: this.threadFilter });

            if (before > 0) {
                params.set('before', String(before));
            }

            return `${this.endpoints.chat.replace('__P__', profile).replace('__C__', chat)}?${params}`;
        },

        exportUrl() {
            const [profile, chat] = String(this.openKey).split(':');

            return this.endpoints.chatExport.replace('__P__', profile).replace('__C__', chat);
        },

        async loadThread() {
            const key = this.openKey;

            try {
                const json = await requestJson(this.threadUrl());

                if (key === this.openKey) {
                    this.thread = json;
                    this.$nextTick(() => this.threadToBottom());
                }
            } catch (error) {
                /* A chat that is not there (a stale link): closed, not left loading. */
                if (key === this.openKey) {
                    this.closeChat();
                }

                notify(error?.message || t.load_failed, false);
            }
        },

        setThreadFilter(value) {
            this.threadFilter = value;
            this.thread = null;
            this.loadThread();
        },

        /* The latest page again: new messages added, deletions and edits of those shown. */
        async refreshThread() {
            if (!this.thread || this.threadOlder) {
                return;
            }

            const key = this.openKey;

            try {
                const json = await requestJson(this.threadUrl());

                if (key !== this.openKey || !this.thread) {
                    return;
                }

                const before = this.thread.messages.length;
                const byId = new Map(this.thread.messages.map((m) => [m.id, m]));
                (json.messages ?? []).forEach((m) => byId.set(m.id, m));
                this.thread.messages = [...byId.values()].sort((a, b) => (a.at < b.at ? -1 : a.at > b.at ? 1 : a.message_id - b.message_id));

                if (this.thread.messages.length > before && !this.threadAway) {
                    this.$nextTick(() => this.threadToBottom());
                }
            } catch (_) {
                /* The next look tries again. */
            }
        },

        /* Near the top: the earlier ones, the place on the screen kept. */
        async loadOlder() {
            if (!this.thread?.more || this.threadOlder) {
                return;
            }

            this.threadOlder = true;
            const key = this.openKey;
            const box = this.threadBox();
            const height = box?.scrollHeight ?? 0;

            try {
                const json = await requestJson(this.threadUrl(this.thread.oldest));

                if (key === this.openKey && this.thread) {
                    this.thread.messages = [...(json.messages ?? []), ...this.thread.messages];
                    this.thread.more = json.more;
                    this.thread.oldest = json.oldest ?? this.thread.oldest;
                    this.$nextTick(() => {
                        if (box) {
                            box.scrollTop += box.scrollHeight - height;
                        }
                    });
                }
            } catch (_) {
                /* Scrolling up again tries again. */
            } finally {
                this.threadOlder = false;
            }
        },

        threadBox() {
            return document.querySelector('[data-thread="scroll"]');
        },

        threadToBottom() {
            const box = this.threadBox();

            if (box) {
                box.scrollTop = box.scrollHeight;
            }

            this.threadAway = false;
        },

        threadScrolled(box) {
            this.threadAway = box.scrollHeight - box.scrollTop - box.clientHeight > 160;

            if (box.scrollTop < 120) {
                this.loadOlder();
            }
        },

        /* The messages as Telegram shows them: a day line where the day changes, the name on the first of a run. */
        threadItems() {
            const items = [];
            let day = null;
            let prev = null;

            for (const message of this.thread?.messages ?? []) {
                const date = new Date(message.at);
                const key = date.toDateString();

                if (key !== day) {
                    items.push({ key: 'day-' + key, day: this.chatDay(date) });
                    day = key;
                    prev = null;
                }

                const first = !prev || prev.outgoing !== message.outgoing || date - prev.date > 10 * 60 * 1000;
                items.push({ key: 'm-' + message.id, message, first });
                prev = { outgoing: message.outgoing, date };
            }

            return items;
        },

        /* Who wrote it: the employee (the profile) or the other side. */
        author(message) {
            return message.outgoing
                ? (this.thread?.profile?.name || t.chats.employee)
                : (message.from || this.thread?.chat?.name || '');
        },

        replyAuthor(reply) {
            return reply.outgoing ? (this.thread?.profile?.name || t.chats.reply_you) : (reply.name || this.thread?.chat?.name || '');
        },

        kindLabel(kind) {
            return t.inbox.kinds?.[kind] ?? kind ?? '';
        },

        chatPreview(chat) {
            const text = chat.last.text || this.kindLabel(chat.last.kind);
            const who = chat.last.outgoing ? (chat.profile.name || t.chats.employee).split(' ')[0] + ': ' : '';

            return (chat.last.deleted ? '🗑 ' : '') + who + text;
        },

        deletedLine(message) {
            /* Who deleted it, Telegram does not say: either side may delete any message for both. */
            return [t.chats.deleted, this.chatClock(message.deleted_at) + (this.chatDay(new Date(message.deleted_at)) !== this.chatDay(new Date(message.at)) ? ', ' + this.chatDay(new Date(message.deleted_at)).toLowerCase() : '')]
                .filter(Boolean)
                .join(' · ');
        },

        fileState(media) {
            return t.chats.file_states?.[media?.error] ?? t.chats.file_states?.other ?? '';
        },

        /* A photo's box: its own proportions, at most 320 wide and 360 high. */
        photoBox(media) {
            const w = Number(media?.width) || 0;
            const h = Number(media?.height) || 0;

            if (!w || !h) {
                return 'width: 260px; min-height: 120px';
            }

            const scale = Math.min(1, 320 / w, 360 / h);

            return `width: ${Math.max(120, Math.round(w * scale))}px; aspect-ratio: ${w} / ${h}`;
        },

        fileSize(bytes) {
            const n = Number(bytes) || 0;

            if (n >= 1024 * 1024) {
                return (n / 1024 / 1024).toFixed(1) + ' MB';
            }

            return n >= 1024 ? Math.round(n / 1024) + ' KB' : (n ? n + ' B' : '');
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

            /* The months from the panel's own words: a browser may not know Uzbek. */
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

        chatInitials(name) {
            const words = String(name || '').replace(/[^\p{L}\p{N}\s]/gu, '').trim().split(/\s+/).filter(Boolean);

            return words.length ? words.slice(0, 2).map((w) => w[0]).join('').toUpperCase() : '?';
        },

        chatColor(id) {
            return CHAT_COLORS[Math.abs(Number(id) || 0) % CHAT_COLORS.length];
        },

        /* ------------------------------------------------------------- helpers */

        number(value) {
            return formatNumber(value ?? 0);
        },

        time(value) {
            return value ? formatDate(value) : EM_DASH;
        },

        ago(value) {
            return value ? formatRelative(value) : EM_DASH;
        },
    };
}
