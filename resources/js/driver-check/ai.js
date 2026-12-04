/*
|--------------------------------------------------------------------------
| Claude in the flows (Driver Check > AI)
|--------------------------------------------------------------------------
|
| Three pages, one component:
|   overview  the modes of each area (off / shadow / live), whether the AI
|             may work now and why not, the money and the cap, a test of
|             the driver-name prompt on any names
|   journal   every call: what was asked, what Claude answered, used or not
|   prompts   every prompt, editable, with "back to the default", and the
|             whole prompt of each area as Claude receives it
|   voices    what Shohruh sent by hand: his voices to listen to and write
|             down, and the ones added by hand (a link and the words)
|
*/

import { requestJson } from './monitoring';

const REFRESH = 20000;

function notify(message, success = true) {
    window.dispatchEvent(new CustomEvent('toast', { detail: { message, success } }));
}

/* Every text comes from lang/{locale}/driver_check.php "ai"; ":name" is filled in here. */
function fill(text, values = {}) {
    return Object.entries(values).reduce((out, [key, value]) => out.replaceAll(':' + key, value ?? ''), text ?? '');
}

export function aiPage(config) {
    const t = config.translations;

    return {
        part: config.part,
        endpoints: config.endpoints,
        t,
        locale: config.locale || 'ru',

        areas: Object.fromEntries(Object.entries(t.areas).map(([key, area]) => [key, { ...area, ready: true }])),
        promptInfo: t.prompt_info,
        modeLabels: t.modes,

        loading: false,
        error: null,
        state: null,
        busy: false,
        cap: '',
        capFilled: false,
        timer: null,

        calls: [],
        callsLoaded: false,
        more: false,
        open: null,
        filter: { area: '', status: '' },

        prompts: {},
        promptAreas: {},
        drafts: {},
        showDefault: {},
        whole: null,

        voiceTabs: Object.entries(t.voices.tabs).map(([key, title]) => ({ key, title })),
        voices: [],
        voicesLoaded: false,
        voicesMore: false,
        voiceCounts: {},
        voiceDrafts: {},
        voiceFilter: { show: 'todo', person: '', side: '' },
        backfill: null,
        people: [],
        manualOpen: false,
        manual: { operation_user_id: '', link: '', transcript: '', sent_at: '' },

        test: { expected: '', first_name: '', last_name: '', username: '' },
        testing: false,
        testResult: null,

        init() {
            this.load();

            if (this.part === 'journal') {
                this.loadCalls();
            }

            if (this.part === 'prompts') {
                this.loadPrompts();
            }

            if (this.part === 'voices') {
                this.loadVoices();
            }

            this.timer = setInterval(() => {
                if (document.hidden) {
                    return;
                }

                this.load();

                if (this.part === 'journal' && this.open === null) {
                    this.loadCalls();
                }

                if (this.part === 'voices' && this.backfillRunning()) {
                    this.refreshBackfill();
                }
            }, REFRESH);
        },

        destroy() {
            clearInterval(this.timer);
        },

        async load() {
            this.loading = true;

            try {
                this.state = (await requestJson(this.endpoints.show)).data;
                this.error = null;

                if (!this.capFilled) {
                    this.cap = this.state.monthly_cap;
                    this.capFilled = true;
                }
            } catch (e) {
                this.error = e.message;
            } finally {
                this.loading = false;
            }
        },

        blockerText() {
            if (!this.state || !this.state.blocker) {
                return null;
            }

            let text = t.blockers[this.state.blocker] ?? this.state.blocker;

            if (this.state.blocker === 'paused' && this.state.paused) {
                text += fill(t.state.reason, { reason: this.state.paused.reason || '—' });

                if (this.state.paused.until) {
                    text += fill(t.state.retry_at, { time: this.time(this.state.paused.until) });
                }
            }

            return text;
        },

        async setMode(area, mode) {
            if (this.busy || !this.state || this.state.modes[area] === mode) {
                return;
            }

            this.busy = true;

            try {
                this.state = (await requestJson(this.endpoints.update, 'PATCH', { modes: { [area]: mode } })).data;
                notify(t.toast.saved);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async saveCap() {
            this.busy = true;

            try {
                this.state = (await requestJson(this.endpoints.update, 'PATCH', { monthly_cap: Number(this.cap) || 0 })).data;
                this.cap = this.state.monthly_cap;
                notify(t.toast.cap_saved);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async resume() {
            this.busy = true;

            try {
                this.state = (await requestJson(this.endpoints.resume, 'POST')).data;
                notify(t.toast.resumed);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async runTest() {
            if (!this.test.expected.trim()) {
                notify(t.toast.need_expected, false);

                return;
            }

            this.testing = true;
            this.testResult = null;

            try {
                this.testResult = (await requestJson(this.endpoints.testDriver, 'POST', this.test)).data;
                this.load();
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.testing = false;
            }
        },

        /* ---------- journal ---------- */

        callsUrl(before = null) {
            const params = new URLSearchParams();

            if (this.filter.area) params.set('area', this.filter.area);
            if (this.filter.status) params.set('status', this.filter.status);
            if (before) params.set('before', before);
            params.set('limit', 50);

            return this.endpoints.calls + '?' + params.toString();
        },

        async loadCalls() {
            try {
                const rows = (await requestJson(this.callsUrl())).data;
                this.calls = rows;
                this.more = rows.length === 50;
                this.callsLoaded = true;
            } catch (e) {
                this.error = e.message;
            }
        },

        async loadMore() {
            const last = this.calls[this.calls.length - 1];

            if (!last) {
                return;
            }

            const rows = (await requestJson(this.callsUrl(last.id))).data;
            this.calls = this.calls.concat(rows);
            this.more = rows.length === 50;
        },

        setFilter(key, value) {
            this.filter[key] = value;
            this.open = null;
            this.loadCalls();
        },

        areaTitle(area) {
            if (area === 'test') return t.area_test;
            if (area === 'profile') return t.area_profile;

            return this.areas[area]?.title ?? area;
        },

        answerText(call) {
            const a = call.answer;

            if (!a) {
                return call.error || '—';
            }

            if (a.verdict) {
                return (a.verdict === 'match' ? t.match : t.mismatch) + (a.reason ? ' — ' + a.reason : '');
            }

            if (a.text) {
                return (a.action ? a.action + ': ' : '') + a.text;
            }

            if (a.action) {
                return a.action + (a.emoji ? ' ' + a.emoji : '');
            }

            return JSON.stringify(a);
        },

        statusTone(call) {
            return { ok: 'ok', failed: 'bad', refused: 'warn' }[call.status];
        },

        /* ---------- prompts ---------- */

        async loadPrompts() {
            try {
                this.applyPrompts((await requestJson(this.endpoints.prompts)).data);
            } catch (e) {
                this.error = e.message;
            }
        },

        applyPrompts(data) {
            this.prompts = data.items;
            this.promptAreas = data.areas;

            for (const [key, item] of Object.entries(data.items)) {
                this.drafts[key] = item.text;
            }
        },

        changed(key) {
            return this.prompts[key] && this.drafts[key] !== this.prompts[key].text;
        },

        async savePrompt(key) {
            this.busy = true;

            try {
                this.applyPrompts((await requestJson(this.endpoints.promptSave.replace('__KEY__', key), 'PUT', { text: this.drafts[key] })).data);
                notify(t.prompts.saved);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async resetPrompt(key) {
            if (!window.confirm(t.prompts.confirm_reset)) {
                return;
            }

            this.busy = true;

            try {
                this.applyPrompts((await requestJson(this.endpoints.promptReset.replace('__KEY__', key), 'DELETE')).data);
                notify(t.prompts.reset_done);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        wholePrompt(area) {
            const spec = this.promptAreas[area];

            if (!spec) {
                return '';
            }

            const parts = spec.system.map((key) => '=== ' + (this.promptInfo[key]?.title ?? key) + ' ===\n' + (this.prompts[key]?.text ?? ''));

            let text = t.prompts.system_header + '\n\n' + parts.join('\n\n');

            text += '\n\n\n' + t.prompts.user_header + '\n\n' + (spec.user || t.prompts.user_default);

            return text;
        },

        /* ---------- Shohruh's voices ---------- */

        voicesUrl(before = null) {
            const params = new URLSearchParams();

            params.set('show', this.voiceFilter.show);
            if (this.voiceFilter.person) params.set('person', this.voiceFilter.person);
            if (this.voiceFilter.side) params.set('side', this.voiceFilter.side);
            if (before) params.set('before', before);

            return this.endpoints.voices + '?' + params.toString();
        },

        async loadVoices(more = false) {
            const last = more ? this.voices[this.voices.length - 1] : null;

            try {
                const json = await requestJson(this.voicesUrl(last ? last.id : null));

                for (const row of json.data) {
                    this.voiceDrafts[row.id] = { transcript: row.transcript || '', link: row.link || '' };
                }

                this.voices = more ? this.voices.concat(json.data) : json.data;
                this.voicesMore = json.more;
                this.voiceCounts = json.counts;
                this.backfill = json.backfill;
                this.people = json.people;
                this.voicesLoaded = true;
            } catch (e) {
                this.error = e.message;
            }
        },

        setVoiceFilter(key, value) {
            this.voiceFilter[key] = value;
            this.loadVoices();
        },

        isSpoken(row) {
            return row.kind === 'voice' || row.kind === 'video_note' || row.kind === 'video';
        },

        kindLabel(row) {
            const label = t.voices.kinds[row.kind] ?? row.kind;

            return row.seconds ? label + ' · ' + fill(t.voices.seconds, { count: row.seconds }) : label;
        },

        voiceChanged(row) {
            const draft = this.voiceDrafts[row.id];

            return draft && (draft.transcript.trim() !== (row.transcript || '') || draft.link.trim() !== (row.link || ''));
        },

        async saveVoice(row) {
            if (this.busy || !this.voiceChanged(row)) {
                return;
            }

            this.busy = true;

            try {
                const draft = this.voiceDrafts[row.id];
                const saved = (await requestJson(this.endpoints.voice.replace('__ID__', row.id), 'PATCH', {
                    transcript: draft.transcript,
                    link: draft.link,
                })).data;

                Object.assign(row, saved);
                this.voiceDrafts[row.id] = { transcript: saved.transcript || '', link: saved.link || '' };
                notify(t.toast.saved);

                /* In "not written yet" a written one leaves the list. */
                if (this.voiceFilter.show === 'todo' && saved.transcript) {
                    this.voices = this.voices.filter((item) => item.id !== row.id);
                    this.voiceCounts.todo = Math.max(0, (this.voiceCounts.todo ?? 1) - 1);
                }
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async deleteVoice(row) {
            if (!window.confirm(t.voices.confirm_delete)) {
                return;
            }

            this.busy = true;

            try {
                await requestJson(this.endpoints.voice.replace('__ID__', row.id), 'DELETE');
                notify(t.toast.deleted);
                this.loadVoices();
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        backfillRunning() {
            return !!(this.backfill && !this.backfill.done);
        },

        /* The search's progress and the counts, without touching what is being typed. */
        async refreshBackfill() {
            try {
                const json = await requestJson(this.voicesUrl());
                const wasRunning = this.backfillRunning();

                this.backfill = json.backfill;
                this.voiceCounts = json.counts;

                if (wasRunning && this.backfill && this.backfill.done) {
                    notify(fill(t.toast.search_done, { count: this.backfill.kept }));
                }
            } catch (e) {
                /* the next tick tries again */
            }
        },

        async startBackfill(days) {
            this.busy = true;

            try {
                this.backfill = (await requestJson(this.endpoints.backfill, 'POST', { days })).data;
                notify(t.toast.search_started);
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        async addVoice() {
            if (!this.manual.transcript.trim()) {
                notify(t.toast.need_transcript, false);

                return;
            }

            this.busy = true;

            try {
                await requestJson(this.endpoints.voices, 'POST', {
                    operation_user_id: this.manual.operation_user_id ? Number(this.manual.operation_user_id) : null,
                    link: this.manual.link || null,
                    transcript: this.manual.transcript,
                    sent_at: this.manual.sent_at || null,
                });
                notify(t.toast.added);
                this.manual = { operation_user_id: '', link: '', transcript: '', sent_at: '' };
                this.loadVoices();
            } catch (e) {
                notify(e.message, false);
            } finally {
                this.busy = false;
            }
        },

        /* ---------- helpers ---------- */

        fill,

        availableText() {
            return this.state ? fill(t.state.available, { model: this.state.model, effort: this.state.effort }) : '';
        },

        backfillText() {
            const b = this.backfill;

            return b ? fill(t.voices.backfill_progress, { days: b.days, done: b.people_done, total: b.people_total, found: b.found, kept: b.kept, already: b.already }) : '';
        },

        money(value) {
            const n = Number(value || 0);

            return '$' + (n < 0.01 && n > 0 ? n.toFixed(4) : n.toFixed(2));
        },

        time(iso) {
            if (!iso) {
                return '—';
            }

            const d = new Date(iso);

            return d.toLocaleString(this.locale, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
        },

        todayOf(area) {
            return this.state?.today?.[area] ?? { total: 0, ok: 0, failed: 0, refused: 0, used: 0 };
        },
    };
}
