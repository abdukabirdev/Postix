/*
|--------------------------------------------------------------------------
| A mailing of a bot to its people («Рассылка всем», 12-21)
|--------------------------------------------------------------------------
|
| One page in each bot's section (`bot`: sender / security). The message
| (the text, a photo / video / file, a link button), whom it goes to (all,
| the subscribed, the ones waiting to pay, the free ones, the ones picked),
| a test to the bot's admin, then started (the password: it goes to all at
| once). The list: how far each went; pause, go on, stop, delete from all
| (48 hours). The data: /api/telegram/bot-broadcasts (BotBroadcastController);
| the minute commands send (BotBroadcasts).
|
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { everyVisible, stages } from './stages';
import { formatDate, formatNumber, EM_DASH } from './format';

const REFRESH = 5000;

const TEXT_MAX = 4096;

const CAPTION_MAX = 1024;

const STATUS_TONES = { draft: '', sending: 'run', paused: 'warn', done: 'ok', cancelled: '', deleting: 'run', deleted: '' };

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

export function botBroadcastPage(config) {
    const t = config.translations;

    const empty = () => ({ id: null, text: '', audience: 'all', button_text: '', button_url: '', media_kind: null, media_name: null });

    return {
        ...stages({ main: 'loadMain' }),

        t,
        bot: config.bot,
        endpoints: config.endpoints,

        broadcasts: [],
        audiences: {},
        people: [],
        admin: null,
        busy: false,
        timers: [],

        draft: empty(),
        file: null,
        dropFile: false,
        chosen: {},
        pickSearch: '',

        init() {
            this.loadStage('main');
            this.timers.push(everyVisible(REFRESH, () => {
                if (!this.busy && this.broadcasts.some((one) => ['sending', 'deleting'].includes(one.status))) {
                    this.loadStage('main');
                }
            }));
        },

        destroy() {
            this.timers.forEach((stop) => stop());
            this.timers = [];
            this.stopStages();
        },

        async loadMain() {
            const json = await requestJson(`${this.endpoints.index}?bot=${this.bot}`);
            this.broadcasts = json.broadcasts ?? [];
            this.audiences = json.audiences ?? {};
            this.people = json.people ?? [];
            this.admin = json.admin ?? null;
        },

        /* ---------------- the message ---------------- */

        textMax() {
            return this.draft.media_kind || this.file ? CAPTION_MAX : TEXT_MAX;
        },

        textCount() {
            return t.chars.replace(':count', formatNumber(this.draft.text.length)).replace(':max', formatNumber(this.textMax()));
        },

        pickFile(event) {
            this.file = event.target.files?.[0] ?? null;
            this.dropFile = false;
        },

        removeFile() {
            this.file = null;
            this.dropFile = !!this.draft.media_kind;
            this.draft.media_kind = null;
            this.draft.media_name = null;

            if (this.$refs.file) {
                this.$refs.file.value = '';
            }
        },

        fresh() {
            this.draft = empty();
            this.file = null;
            this.dropFile = false;
            this.chosen = {};

            if (this.$refs.file) {
                this.$refs.file.value = '';
            }
        },

        edit(one) {
            this.draft = {
                id: one.id,
                text: one.text ?? '',
                audience: one.audience,
                button_text: one.button_text ?? '',
                button_url: one.button_url ?? '',
                media_kind: one.media_kind,
                media_name: one.media_name,
            };
            this.file = null;
            this.dropFile = false;
            this.$el.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
        },

        /* The draft saved (made the first time), then its file. @return the draft's id */
        async save(quiet = false) {
            const body = {
                bot: this.bot,
                text: this.draft.text,
                audience: this.draft.audience,
                button_text: this.draft.button_text || null,
                button_url: this.draft.button_url || null,
            };

            const json = this.draft.id === null
                ? await requestJson(this.endpoints.store, 'POST', body)
                : await requestJson(this.endpoints.update.replace('__ID__', this.draft.id), 'PATCH', body);

            this.draft.id = json.broadcast.id;

            if (this.file || this.dropFile) {
                const form = new FormData();
                form.append('bot', this.bot);

                if (this.file) {
                    form.append('file', this.file, this.file.name);
                }

                const response = await fetch(this.endpoints.media.replace('__ID__', this.draft.id), {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() },
                    credentials: 'same-origin',
                    body: form,
                });
                const answer = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(response.status === 413 ? 'File too big' : (Object.values(answer.errors || {}).flat()[0] || answer.message || `HTTP ${response.status}`));
                }

                this.draft.media_kind = answer.broadcast.media_kind;
                this.draft.media_name = answer.broadcast.media_name;
                this.file = null;
                this.dropFile = false;

                if (this.$refs.file) {
                    this.$refs.file.value = '';
                }
            }

            if (!quiet) {
                notify(json.message);
            }

            return this.draft.id;
        },

        async run(work) {
            if (this.busy) {
                return;
            }

            this.busy = true;

            try {
                await work();
            } catch (error) {
                notify(error?.message || 'Error', false);
            } finally {
                this.busy = false;
                this.loadStage('main');
            }
        },

        saveDraft() {
            this.run(() => this.save());
        },

        test() {
            this.run(async () => {
                const id = await this.save(true);
                const json = await requestJson(this.endpoints.test.replace('__ID__', id), 'POST', { bot: this.bot });
                notify(json.message);
            });
        },

        start() {
            const count = this.draft.audience === 'chosen' ? this.chosenIds.length : (this.audiences[this.draft.audience] ?? 0);

            if (!window.confirm(t.confirm.start.replace(':count', formatNumber(count)))) {
                return;
            }

            this.run(async () => {
                const id = await this.save(true);
                const json = await requestJson(this.endpoints.start.replace('__ID__', id), 'POST', {
                    bot: this.bot,
                    chosen: this.draft.audience === 'chosen' ? this.chosenIds : null,
                });
                notify(json.message);
                this.fresh();
            });
        },

        /* ---------------- the audience ---------------- */

        audienceList() {
            return ['all', 'paying', 'waiting', 'free', 'chosen'].map((value) => ({
                value,
                label: t.audiences[value],
                count: value === 'chosen' ? this.chosenIds.length : (this.audiences[value] ?? 0),
            }));
        },

        get chosenIds() {
            return Object.keys(this.chosen).filter((id) => this.chosen[id]).map(Number);
        },

        get pickable() {
            const query = this.pickSearch.trim().toLowerCase().replace(/^@/, '');

            return this.people.filter((row) => query === ''
                || String(row.id).includes(query)
                || (row.name ?? '').toLowerCase().includes(query)
                || (row.username ?? '').toLowerCase().includes(query)).slice(0, 300);
        },

        /* ---------------- the mailings ---------------- */

        act(one, action) {
            const confirms = { cancel: t.confirm.cancel, take_back: t.confirm.take_back, delete: t.confirm.delete };

            if (confirms[action] && !window.confirm(confirms[action])) {
                return;
            }

            this.run(async () => {
                const id = one.id;
                const json = action === 'take_back'
                    ? await requestJson(this.endpoints.takeBack.replace('__ID__', id), 'POST', { bot: this.bot })
                    : action === 'delete'
                        ? await requestJson(`${this.endpoints.destroy.replace('__ID__', id)}?bot=${this.bot}`, 'DELETE')
                        : await requestJson(this.endpoints.state.replace('__ID__', id), 'POST', { bot: this.bot, action });

                notify(json.message);

                if (action === 'delete' && this.draft.id === id) {
                    this.fresh();
                }
            });
        },

        progress(one) {
            return one.total > 0 ? Math.min(100, Math.round(((one.sent + one.failed + one.blocked) / one.total) * 100)) : 0;
        },

        statusTone(one) {
            return STATUS_TONES[one.status] ?? '';
        },

        line(one) {
            const parts = [t.progress.replace(':sent', formatNumber(one.sent)).replace(':total', formatNumber(one.total))];

            if (one.failed) {
                parts.push(t.failed.replace(':count', formatNumber(one.failed)));
            }

            if (one.blocked) {
                parts.push(t.blocked.replace(':count', formatNumber(one.blocked)));
            }

            if (one.removed) {
                parts.push(t.removed.replace(':count', formatNumber(one.removed)));
            }

            return parts.join(' · ');
        },

        preview(one) {
            const text = (one.text ?? '').replace(/<[^>]+>/g, '');
            const media = one.media_kind ? `[${t.media[one.media_kind]}] ` : '';

            return media + (text.length > 140 ? text.slice(0, 140) + '…' : text);
        },

        person(row) {
            return row.name || (row.username ? `@${row.username}` : `ID ${row.id}`);
        },

        time(value) {
            return value ? formatDate(value) : EM_DASH;
        },

        number(value) {
            return formatNumber(value ?? 0);
        },
    };
}
