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
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { stages } from './stages';
import { formatDate, formatNumber, EM_DASH } from './format';

const UNITS = { minutes: 1, hours: 60, days: 1440 };

const STATE_TONES = { ok: 'ok', off: '', expired: 'warn', used_up: 'warn' };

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

        async create() {
            if (this.busy) {
                return;
            }

            const minutes = Math.round((Number(this.form.amount) || 0) * UNITS[this.form.unit]);

            if (minutes < 1) {
                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(this.endpoints.store, 'POST', {
                    bot: this.bot,
                    code: this.form.code.trim() || null,
                    minutes,
                    max_uses: this.form.max_uses === '' ? null : Number(this.form.max_uses),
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

        async toggle(coupon) {
            if (this.busy) {
                return;
            }

            this.busy = true;

            try {
                const json = await requestJson(`${this.endpoints.update.replace('__ID__', coupon.id)}`, 'PATCH', { bot: this.bot, is_active: !coupon.is_active });
                notify(json.message);
                Object.assign(coupon, json.coupon);
            } catch (error) {
                notify(error?.message || 'Error', false);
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
