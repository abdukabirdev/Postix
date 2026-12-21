/*
|--------------------------------------------------------------------------
| The bots' payment (Click, Payme)
|--------------------------------------------------------------------------
|
| One page in the sender bot's section and one in the profile bot's
| (`bot`: sender / security), the same component:
|
|   state          does this bot ask for money now, and why not
|   price          the price, the term (months to the same day or days),
|                  the reminder; the switch
|   methods        Click and Payme shown in the bot or not, each on its own
|                  (only while the payment is on; off with the password)
|   cashiers       this bot's own Click (CLICK_SENDER_* ...; empty - the shared
|                  CLICK_*) and Payme, one for both bots: set in .env on the
|                  server, only shown here (a key by its last four characters)
|   receipt        Payme's receipt line (optional), saved here
|   subscriptions  who has paid until when
|   orders         the payments and the tries, by status
|   export         the Excel workbook of a period (BotPaymentsExport)
|
| The data comes from /api/telegram/bot-payments (BotPaymentController).
|
*/

import { requestJson } from './monitoring';
import { notify } from './group-invites-shared';
import { everyVisible, stages } from './stages';
import { formatDate, formatNumber, EM_DASH } from './format';

const REFRESH = 30000;

/* The ways to pay, as the switches show them: the providers' own colours. */
const METHODS = [
    { key: 'use_click', name: 'Click', letter: 'C', color: '#0a7cff' },
    { key: 'use_payme', name: 'Payme', letter: 'P', color: '#18bfc4' },
];

/* The order's tones, as the tags show them. */
const ORDER_TONES = { paid: 'ok', open: 'run', refunded: 'warn', cancelled: '' };

/* A date as the date inputs take it: 2026-12-16, local. */
function day(date) {
    const pad = (n) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function botPaymentsPage(config) {
    const t = config.translations;

    return {
        ...stages({ main: 'loadMain', orders: 'loadOrders' }),

        t,
        bot: config.bot,
        endpoints: config.endpoints,

        data: null,
        loaded: false,
        busy: false,
        timers: [],

        /* The forms: filled from the first answer, then only by the page. */
        price: { enabled: false, price: 0, unit: 'month', length: 1, remind_days: 3 },
        fiscal: { code: '', package_code: '', vat: 0 },
        filled: false,

        orders: [],
        status: '',

        /* The Excel workbook's period: this month by default. */
        exportFrom: day(new Date(new Date().getFullYear(), new Date().getMonth(), 1)),
        exportTo: day(new Date()),

        init() {
            this.loadStages(['main', 'orders']);

            this.timers.push(everyVisible(REFRESH, () => {
                if (!this.busy) {
                    this.loadStages(['main', 'orders']);
                }
            }));

            this.$watch('status', () => this.loadStage('orders'));
        },

        destroy() {
            this.timers.forEach((stop) => stop());
            this.timers = [];
            this.stopStages();
        },

        async loadMain() {
            this.data = await requestJson(`${this.endpoints.show}?bot=${this.bot}`);
            this.loaded = true;

            if (!this.filled) {
                this.fill(this.data.settings);
                this.filled = true;
            }
        },

        async loadOrders() {
            const query = new URLSearchParams({ bot: this.bot });

            if (this.status) {
                query.set('status', this.status);
            }

            const json = await requestJson(`${this.endpoints.orders}?${query}`);
            this.orders = json.orders ?? [];
        },

        fill(settings) {
            const mine = settings.bots[this.bot];

            this.price = {
                enabled: mine.enabled,
                price: mine.price,
                unit: mine.unit || 'month',
                length: (mine.unit || 'month') === 'month' ? (mine.months || 1) : mine.days,
                remind_days: settings.remind_days,
            };
            this.fiscal = { ...settings.fiscal };
        },

        get settings() {
            return this.data?.settings ?? null;
        },

        get mine() {
            return this.settings?.bots?.[this.bot] ?? { enabled: false, price: 0, unit: 'month', months: 1, days: 30, ready: false, use_click: true, use_payme: true };
        },

        get numbers() {
            return this.data?.numbers ?? {};
        },

        get subscriptions() {
            return this.data?.subscriptions ?? [];
        },

        /* The line at the top: on and ready, on but missing something, or off. */
        state() {
            if (!this.loaded) {
                return { card: 'off', tone: 'bg-gray-300', title: '…', text: '' };
            }

            const click = this.mine.click ?? {};
            const payme = this.settings.payme ?? {};
            const cashiers = [
                `Click ${this.mine.use_click === false ? t.state.method_off : (click.ready ? '✓' : '✗')}`,
                this.mine.use_payme === false
                    ? `Payme ${t.state.method_off}`
                    : `Payme ${payme.ready ? '✓' : '✗'}${payme.test ? ' (' + t.cash.test_short + ')' : ''}`,
            ].join(' · ');
            const unit = this.mine.unit || 'month';
            const price = t.state.price
                .replace(':price', this.sum(this.mine.price))
                .replace(':term', this.term(unit, unit === 'month' ? this.mine.months : this.mine.days));

            if (this.mine.ready) {
                return { card: 'ok', tone: 'bg-success-500', title: t.state.on, text: `${price} · ${cashiers}` };
            }

            if (this.mine.enabled) {
                const why = this.mine.price > 0 ? t.state.no_cashier : t.state.no_price;

                return { card: 'warn', tone: 'bg-warning-500', title: t.state.not_ready, text: `${why} · ${cashiers}` };
            }

            return { card: 'off', tone: 'bg-gray-400', title: t.state.off, text: t.state.off_line };
        },

        async save(body) {
            if (this.busy) {
                return false;
            }

            this.busy = true;

            try {
                const json = await requestJson(this.endpoints.update, 'PATCH', body);
                notify(json.message);

                if (this.data) {
                    this.data.settings = json.settings;
                }

                this.loadStage('main');

                return true;
            } catch (error) {
                notify(error?.message || t.load_failed, false);

                return false;
            } finally {
                this.busy = false;
            }
        },

        toggle() {
            this.price.enabled = !this.price.enabled;
            this.save({ bots: { [this.bot]: { enabled: this.price.enabled } } }).then((saved) => {
                if (!saved) {
                    this.price.enabled = !this.price.enabled;
                }
            });
        },

        /* The two switches under the price: on - the bot shows the button; can - the payment is on and the cashier filled in. */
        methods() {
            const mine = this.mine;
            const ready = { use_click: Boolean(mine.click?.ready), use_payme: Boolean(mine.payme_ready) };
            const card = this.settings?.subscribe?.ready ? ` ${t.methods.card}` : '';

            return METHODS.map((method) => {
                const on = mine[method.key] !== false && ready[method.key];
                let line = t.methods.off;

                if (!ready[method.key]) {
                    line = t.methods.no_keys;
                } else if (on && !mine.enabled) {
                    line = t.methods.switched_on;
                } else if (on) {
                    line = t.methods.on + (method.key === 'use_payme' ? card : '');
                }

                return { ...method, on, can: Boolean(mine.enabled) && ready[method.key], line };
            });
        },

        /* Saved at once; refused (the last way, the password not given) - the switch goes back. */
        toggleMethod(key, event) {
            const want = event.target.checked;

            this.save({ bots: { [this.bot]: { [key]: want } } }).then((saved) => {
                if (!saved) {
                    event.target.checked = !want;
                }
            });
        },

        savePrice() {
            this.save({
                bots: { [this.bot]: {
                    enabled: this.price.enabled,
                    price: Number(this.price.price) || 0,
                    unit: this.price.unit,
                    ...(this.price.unit === 'month'
                        ? { months: Math.min(12, Math.max(1, Number(this.price.length) || 1)) }
                        : { days: Math.min(366, Math.max(1, Number(this.price.length) || 30)) }),
                } },
                remind_days: Number(this.price.remind_days) || 0,
            });
        },

        saveFiscal() {
            this.save({ fiscal: { ...this.fiscal, vat: Number(this.fiscal.vat) || 0 } });
        },

        /*
         * This bot's two cashiers as .env has them: each line, its value (a
         * key masked). Click: its own lines (CLICK_SENDER_* ...) when filled
         * in, else the shared ones (CLICK_*), marked. Payme: one for both.
         */
        cashiers() {
            const click = this.mine.click ?? {};
            const payme = this.settings?.payme ?? {};
            const sub = this.settings?.subscribe ?? {};
            const bot = String(this.bot).toUpperCase();
            const clickEnv = click.own ? `CLICK_${bot}_` : 'CLICK_';

            return [
                {
                    name: 'Click',
                    ready: click.ready,
                    own: !!click.own,
                    test: false,
                    rows: [
                        { env: `${clickEnv}SERVICE_ID`, value: click.service_id },
                        { env: `${clickEnv}MERCHANT_ID`, value: click.merchant_id },
                        { env: `${clickEnv}MERCHANT_USER_ID`, value: click.merchant_user_id, optional: true },
                        { env: `${clickEnv}SECRET_KEY`, value: click.secret_key },
                    ],
                },
                {
                    name: 'Payme',
                    ready: payme.ready,
                    own: null,
                    test: payme.test,
                    rows: [
                        { env: 'PAYME_MERCHANT_ID', value: payme.merchant_id },
                        { env: 'PAYME_KEY', value: payme.key },
                        { env: 'PAYME_TEST', value: payme.test ? 'true' : 'false' },
                        { env: 'PAYME_TEST_KEY', value: payme.test_key, optional: true },
                    ],
                },
                {
                    /* Payme's Subscribe cashier: the card kept, each month taken by itself (12-19). */
                    name: 'Payme — автооплата (карта)',
                    ready: sub.ready,
                    own: null,
                    test: sub.test,
                    rows: [
                        { env: 'PAYME_SUBSCRIBE_ID', value: sub.id },
                        { env: 'PAYME_SUBSCRIBE_KEY', value: sub.key },
                        { env: 'PAYME_SUBSCRIBE_TEST_KEY', value: sub.test_key, optional: true },
                    ],
                },
            ];
        },

        /* The .env lines of this bot's own Click cashier, for the hint. */
        ownPrefix() {
            return `CLICK_${String(this.bot).toUpperCase()}_*`;
        },

        /* A term in short words: "1 мес.", "30 дн.". */
        term(unit, count) {
            return (t.price.term_short[unit] ?? ':count').replace(':count', count);
        },

        preview() {
            const price = this.number(Number(this.price.price) || 0);

            return t.price.preview
                .replace(':price', price)
                .replace(':term', this.term(this.price.unit, Number(this.price.length) || 1))
                .replace(':remind', Number(this.price.remind_days) || 0);
        },

        orderTone(order) {
            return ORDER_TONES[order.status] ?? '';
        },

        /* Each try of Click or Payme on an order: who and how it ended. */
        triesLine(order) {
            return (order.tries ?? []).map((one) => {
                const state = t.orders.states[one.status] ?? one.status;
                const why = one.reason ? (t.orders.reasons[String(one.reason)] ?? one.reason) : one.error;

                return `${one.provider === 'click' ? 'Click' : 'Payme'}: ${state}${why ? ` (${why})` : ''}`;
            }).join(' · ');
        },

        /* The days a payment gave: 16.12.2026 — 15.01.2027. */
        period(order) {
            if (!order.paid_until) {
                return '';
            }

            const date = (value) => new Date(value).toLocaleDateString('ru-RU');

            return order.paid_from
                ? t.orders.period.replace(':from', date(order.paid_from)).replace(':until', date(order.paid_until))
                : t.orders.until.replace(':time', this.time(order.paid_until));
        },

        /* The workbook of this bot for the period chosen. */
        exportUrl() {
            const query = new URLSearchParams({ bot: this.bot });

            if (this.exportFrom) {
                query.set('from', this.exportFrom);
            }

            if (this.exportTo) {
                query.set('to', this.exportTo);
            }

            return `${this.endpoints.export}?${query}`;
        },

        person(row) {
            return row.name || (row.username ? `@${row.username}` : `ID ${row.user_id}`);
        },

        handle(row) {
            return [row.username ? `@${row.username}` : null, `ID ${row.user_id}`].filter(Boolean).join(' · ');
        },

        sum(value) {
            return `${formatNumber(value ?? 0)} ${t.currency}`;
        },

        number(value) {
            return formatNumber(value ?? 0);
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
