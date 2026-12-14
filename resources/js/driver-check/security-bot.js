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
|   profiles    the profiles the bot is added to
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

/* Which stages a page loads, in their order. */
const PAGE_STAGES = {
    connection: ['bot', 'hook'],
    profiles: ['bot', 'profiles'],
    inbox: ['bot', 'inbox', 'profiles'],
    control: ['bot'],
};

export function securityBotPage(config) {
    const t = config.translations;

    return {
        ...stages({ bot: 'loadBot', hook: 'loadHook', profiles: 'loadProfiles', inbox: 'loadInbox' }),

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

            if (this.page === 'inbox') {
                this.timers.push(everyVisible(LIVE, () => this.loadNew()));
                this.$watch('search', () => this.loadStage('inbox'));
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

        toggle() {
            this.act(this.endpoints.update, 'PATCH', { enabled: !this.bot.enabled });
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
            const tones = { pending: 'warn', operator: 'ok', allowed: 'ok', admin: 'ok', denied: 'bad' };

            return {
                tone: tones[row.access] ?? '',
                text: t.profiles.access_states[row.access] ?? row.access,
                title: row.request_error ? t.profiles.request_error.replace(':reason', row.request_error) : this.time(row.access_at ?? row.requested_at),
            };
        },

        /* What the owner changed for themselves in the bot (/settings). */
        profileNotes(row) {
            return [
                row.prefs?.paused ? t.profiles.paused : null,
                row.muted > 0 ? t.profiles.muted.replace(':n', this.number(row.muted)) : null,
            ].filter(Boolean).join(' · ');
        },

        async setAccess(row, allow) {
            const done = await this.act(this.endpoints.access.replace('__ID__', row.id), 'POST', { allow });

            if (done) {
                this.loadStage('profiles');
            }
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
