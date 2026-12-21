/*
|--------------------------------------------------------------------------
| The bots' coupons («Купоны», 12-21)
|--------------------------------------------------------------------------
|
| One page in each bot's section (`bot`: sender / security). A code gives
| so much of the subscription, to so many people, till a date; typed in the
| bot under the price or opened by its link. Made, switched on and off, who
| took it. The data: /api/telegram/bot-coupons (BotCouponController).
|
| 12-21 later: quick picks under the fields, a code made here at random,
| the coupon shown as a ticket while it is typed.
|
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { stages } from './stages';
import { formatDate, formatNumber, EM_DASH } from './format';

const UNITS = { minutes: 1, hours: 60, days: 1440 };

const STATE_TONES = { ok: 'ok', off: '', expired: 'warn', used_up: 'warn' };

/* As BotCoupons::ALPHABET: no 0/O, 1/I that people mix up. */
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

const pad = (n) => String(n).padStart(2, '0');

export function botCouponsPage(config) {
    const t = config.translations;

    return {
        ...stages({ main: 'loadMain' }),

        t,
        bot: config.bot,
        endpoints: config.endpoints,

        coupons: [],
        username: null,
        busy: false,

        form: { code: '', amount: 7, unit: 'days', max_uses: '', valid_until: '', note: '' },

        openId: null,
        uses: [],

        quickGives: [
            { amount: 1, unit: 'days', label: `1 ${t.units.days}` },
            { amount: 7, unit: 'days', label: `7 ${t.units.days}` },
            { amount: 30, unit: 'days', label: `30 ${t.units.days}` },
            { amount: 90, unit: 'days', label: `90 ${t.units.days}` },
        ],

        quickUntil: [
            { days: 0, label: t.forever },
            { days: 7, label: t.quick_until.week },
            { days: 30, label: t.quick_until.month },
        ],

        init() {
            this.loadStage('main');
        },

        destroy() {
            this.stopStages();
        },

        async loadMain() {
            const json = await requestJson(`${this.endpoints.index}?bot=${this.bot}`);
            this.coupons = json.coupons ?? [];
            this.username = json.username ?? null;
        },

        minutes() {
            return Math.round((Number(this.form.amount) || 0) * (UNITS[this.form.unit] ?? 0));
        },

        givesIs(pick) {
            return Number(this.form.amount) === pick.amount && this.form.unit === pick.unit;
        },

        /* The end of the day N days from now; 0 - no end. */
        setUntil(days) {
            if (!days) {
                this.form.valid_until = '';

                return;
            }

            const d = new Date();
            d.setDate(d.getDate() + days);
            this.form.valid_until = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T23:59`;
        },

        untilIs(days) {
            if (!days) {
                return this.form.valid_until === '';
            }

            const d = new Date();
            d.setDate(d.getDate() + days);

            return this.form.valid_until.startsWith(`${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`);
        },

        generate() {
            const bytes = new Uint32Array(8);
            crypto.getRandomValues(bytes);
            this.form.code = Array.from(bytes, (b) => ALPHABET[b % ALPHABET.length]).join('');
        },

        day(value) {
            const d = new Date(value);

            return Number.isNaN(d.getTime()) ? EM_DASH : `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.${d.getFullYear()}`;
        },

        usedPercent(coupon) {
            if (coupon.max_uses === null) {
                return coupon.used > 0 ? 100 : 0;
            }

            return Math.min(100, Math.round((coupon.used / Math.max(1, coupon.max_uses)) * 100));
        },

        async create() {
            if (this.busy) {
                return;
            }

            const minutes = this.minutes();

            if (minutes < 1) {
                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(this.endpoints.store, 'POST', {
                    bot: this.bot,
                    code: this.form.code.trim() || null,
                    minutes,
                    max_uses: this.form.max_uses === '' || this.form.max_uses === null ? null : Number(this.form.max_uses),
                    valid_until: this.form.valid_until || null,
                    note: this.form.note.trim() || null,
                });
                notify(json.message);
                this.form.code = '';
                this.form.note = '';
                await this.loadStage('main');
            } catch (error) {
                notify(error?.message || 'Error', false);
            } finally {
                this.busy = false;
            }
        },

        async toggle(coupon, event = null) {
            if (this.busy) {
                if (event) {
                    event.target.checked = coupon.is_active;
                }

                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(`${this.endpoints.update.replace('__ID__', coupon.id)}`, 'PATCH', { bot: this.bot, is_active: !coupon.is_active });
                notify(json.message);
                Object.assign(coupon, json.coupon);
            } catch (error) {
                notify(error?.message || 'Error', false);

                if (event) {
                    event.target.checked = coupon.is_active;
                }
            } finally {
                this.busy = false;
            }
        },

        async openUses(coupon) {
            if (this.openId === coupon.id) {
                this.openId = null;

                return;
            }

            this.openId = coupon.id;
            this.uses = [];

            try {
                const json = await requestJson(`${this.endpoints.show.replace('__ID__', coupon.id)}?bot=${this.bot}`);

                if (this.openId === coupon.id) {
                    this.uses = json.uses ?? [];
                }
            } catch (error) {
                notify(error?.message || 'Error', false);
            }
        },

        state(coupon) {
            return coupon.refusal ?? 'ok';
        },

        stateTone(coupon) {
            return STATE_TONES[this.state(coupon)] ?? '';
        },

        usedLine(coupon) {
            return `${formatNumber(coupon.used)} / ${coupon.max_uses === null ? t.unlimited : formatNumber(coupon.max_uses)}`;
        },

        duration(minutes) {
            const m = Math.max(0, Number(minutes) || 0);
            const u = t.units;

            if (m >= 1440 && m % 1440 === 0) {
                return `${m / 1440} ${u.days}`;
            }

            if (m >= 60 && m % 60 === 0) {
                return `${m / 60} ${u.hours}`;
            }

            return `${m} ${u.minutes}`;
        },

        person(row) {
            return row.name || (row.username ? `@${row.username}` : `ID ${row.user_id}`);
        },

        time(value) {
            return value ? formatDate(value) : EM_DASH;
        },

        async copy(value) {
            try {
                await navigator.clipboard.writeText(String(value ?? ''));
                notify(t.copied);
            } catch (_) {
                notify(String(value ?? ''));
            }
        },
    };
}
