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
| 12-21 later ("настройка, а внизу как будет выглядеть в стиле Telegram"):
| the text with its formatting buttons, the file, link buttons in rows
| with their colours; under it the message drawn as Telegram shows it -
| the file, the words (no "null" when there are none), the buttons.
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

/* As the server (BotBroadcastController / TelegramBotBroadcast). */
const ROW_MAX = 8;
const ROWS_MAX = 10;

/* The tags Telegram's HTML knows: the preview draws only these. */
const TAGS = {
    b: 'b', strong: 'b', i: 'i', em: 'i', u: 'u', ins: 'u', s: 's', strike: 's', del: 's',
    code: 'code', pre: 'pre', blockquote: 'blockquote', a: 'a', 'tg-spoiler': 'tg-spoiler',
};

const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

/* Telegram HTML -> safe HTML for the preview: known tags rebuilt, the rest as text. */
function telegramHtml(source) {
    const doc = new DOMParser().parseFromString(`<body>${source}</body>`, 'text/html');

    const walk = (node) => Array.from(node.childNodes).map((child) => {
        if (child.nodeType === Node.TEXT_NODE) {
            return escapeHtml(child.textContent).replace(/\n/g, '<br>');
        }

        if (child.nodeType !== Node.ELEMENT_NODE) {
            return '';
        }

        const name = child.nodeName.toLowerCase();
        const inner = walk(child);

        if (name === 'span' && child.classList.contains('tg-spoiler')) {
            return `<span class="tg-spoiler">${inner}</span>`;
        }

        const tag = TAGS[name];

        if (!tag) {
            return inner;
        }

        if (tag === 'tg-spoiler') {
            return `<span class="tg-spoiler">${inner}</span>`;
        }

        if (tag === 'a') {
            const href = child.getAttribute('href') ?? '';

            return /^(https?:|tg:)/i.test(href)
                ? `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer">${inner}</a>`
                : inner;
        }

        return `<${tag}>${inner}</${tag}>`;
    }).join('');

    return walk(doc.body);
}

const bytes = (size) => {
    if (!size) {
        return '';
    }

    return size >= 1048576 ? `${(size / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(size / 1024))} KB`;
};

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

export function botBroadcastPage(config) {
    const t = config.translations;

    const empty = () => ({ id: null, text: '', audience: 'all', buttons: [], media_kind: null, media_name: null, file_url: null });

    const copyRows = (rows) => (Array.isArray(rows) ? rows : []).map((row) => row.map((button) => ({
        text: button.text ?? '',
        url: button.url ?? '',
        style: button.style ?? '',
    })));

    return {
        ...stages({ main: 'loadMain' }),

        t,
        bot: config.bot,
        endpoints: config.endpoints,

        broadcasts: [],
        audiences: {},
        people: [],
        me: { name: null, username: null },
        admin: null,
        busy: false,
        timers: [],

        draft: empty(),
        file: null,
        /* The picked file as the browser holds it, for the preview. */
        fileUrl: null,
        dropFile: false,
        clock: '',
        chosen: {},
        pickSearch: '',

        init() {
            const now = new Date();
            this.clock = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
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
            this.dropUrl();
        },

        async loadMain() {
            const json = await requestJson(`${this.endpoints.index}?bot=${this.bot}`);
            this.broadcasts = json.broadcasts ?? [];
            this.audiences = json.audiences ?? {};
            this.people = json.people ?? [];
            this.me = json.me ?? this.me;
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
            this.setFile(event.target.files?.[0] ?? null);
        },

        dropped(event) {
            const file = event.dataTransfer?.files?.[0] ?? null;

            if (file) {
                this.setFile(file);
            }
        },

        setFile(file) {
            this.dropUrl();
            this.file = file;
            this.fileUrl = file ? URL.createObjectURL(file) : null;
            this.dropFile = false;
        },

        dropUrl() {
            if (this.fileUrl) {
                URL.revokeObjectURL(this.fileUrl);
            }

            this.fileUrl = null;
        },

        removeFile() {
            this.dropUrl();
            this.file = null;
            this.dropFile = !!this.draft.media_kind;
            this.draft.media_kind = null;
            this.draft.media_name = null;
            this.draft.file_url = null;

            if (this.$refs.file) {
                this.$refs.file.value = '';
            }
        },

        fresh() {
            this.dropUrl();
            this.draft = empty();
            this.file = null;
            this.dropFile = false;
            this.chosen = {};

            if (this.$refs.file) {
                this.$refs.file.value = '';
            }
        },

        edit(one) {
            this.dropUrl();
            this.draft = {
                id: one.id,
                text: one.text ?? '',
                audience: one.audience,
                buttons: copyRows(one.buttons),
                media_kind: one.media_kind,
                media_name: one.media_name,
                file_url: one.file_url ?? null,
            };
            this.file = null;
            this.dropFile = false;
            this.$el.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
        },

        /* ---------------- the formatting ---------------- */

        /* The chosen words wrapped in a tag; nothing chosen - the tags at the caret. */
        wrap(open, close) {
            const area = this.$refs.text;

            if (!area) {
                return;
            }

            const from = area.selectionStart ?? this.draft.text.length;
            const to = area.selectionEnd ?? from;
            const text = this.draft.text;

            this.draft.text = text.slice(0, from) + open + text.slice(from, to) + close + text.slice(to);
            this.$nextTick(() => {
                area.focus();
                area.setSelectionRange(from + open.length, to + open.length);
            });
        },

        format(kind) {
            const tags = { b: ['<b>', '</b>'], i: ['<i>', '</i>'], u: ['<u>', '</u>'], s: ['<s>', '</s>'], code: ['<code>', '</code>'], spoiler: ['<tg-spoiler>', '</tg-spoiler>'], quote: ['<blockquote>', '</blockquote>'] };

            if (kind === 'link') {
                const url = window.prompt(t.format.link_prompt, 'https://');

                if (url && /^(https?:|tg:)/i.test(url.trim())) {
                    this.wrap(`<a href="${url.trim().replace(/"/g, '&quot;')}">`, '</a>');
                }

                return;
            }

            this.wrap(...tags[kind]);
        },

        /* ---------------- the buttons ---------------- */

        get buttonCount() {
            return this.draft.buttons.reduce((sum, row) => sum + row.length, 0);
        },

        addRow() {
            if (this.draft.buttons.length < ROWS_MAX) {
                this.draft.buttons.push([{ text: '', url: '', style: '' }]);
            }
        },

        /* A button beside the last one of the row. */
        addBeside(r) {
            if (this.draft.buttons[r].length < ROW_MAX) {
                this.draft.buttons[r].push({ text: '', url: '', style: '' });
            }
        },

        removeButton(r, b) {
            this.draft.buttons[r].splice(b, 1);

            if (this.draft.buttons[r].length === 0) {
                this.draft.buttons.splice(r, 1);
            }
        },

        /* A button down to its own row, or up beside the row above. */
        moveRow(r, b, way) {
            const rows = this.draft.buttons;
            const [button] = rows[r].splice(b, 1);

            if (way === 'up' && r > 0 && rows[r - 1].length < ROW_MAX) {
                rows[r - 1].push(button);
            } else {
                rows.splice(r + 1, 0, [button]);
            }

            for (let i = rows.length - 1; i >= 0; i--) {
                if (rows[i].length === 0) {
                    rows.splice(i, 1);
                }
            }
        },

        canRowMax(r) {
            return this.draft.buttons[r].length < ROW_MAX;
        },

        /* The rows as sent: the empty buttons left out. */
        cleanRows() {
            return this.draft.buttons
                .map((row) => row
                    .filter((button) => button.text.trim() !== '' || button.url.trim() !== '')
                    .map((button) => ({ text: button.text.trim(), url: button.url.trim(), style: button.style || null })))
                .filter((row) => row.length > 0);
        },

        /* ---------------- the preview ---------------- */

        get previewKind() {
            if (this.file) {
                const type = this.file.type;

                if (['image/jpeg', 'image/png', 'image/webp'].includes(type) && this.file.size <= 10 * 1024 * 1024) {
                    return 'photo';
                }

                return type === 'video/mp4' ? 'video' : 'document';
            }

            return this.draft.media_kind;
        },

        get previewUrl() {
            return this.fileUrl ?? this.draft.file_url;
        },

        get previewName() {
            return this.file?.name ?? this.draft.media_name ?? '';
        },

        get previewSize() {
            return this.file ? bytes(this.file.size) : '';
        },

        get previewHtml() {
            return telegramHtml(this.draft.text ?? '');
        },

        get previewEmpty() {
            return this.draft.text.trim() === '' && !this.previewKind;
        },

        botName() {
            return this.me.name || (this.me.username ? `@${this.me.username}` : t.preview.bot);
        },

        botLetter() {
            return (this.me.name || this.me.username || 'B').trim().charAt(0).toUpperCase();
        },

        /* The draft saved (made the first time), then its file. @return the draft's id */
        async save(quiet = false) {
            const body = {
                bot: this.bot,
                text: this.draft.text,
                audience: this.draft.audience,
                buttons: this.cleanRows(),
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
                this.draft.file_url = answer.broadcast.file_url ?? null;
                this.dropUrl();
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
