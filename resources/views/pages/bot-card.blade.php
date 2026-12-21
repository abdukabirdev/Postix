@php
    $t = [
        'ru' => [
            'title' => 'Автооплата подписки',
            'lead' => ':period за :price сум. Деньги спишутся сейчас, а дальше — сами за день до конца подписки. Отвязать карту можно в любой момент здесь же.',
            'lead_paid' => 'Подписка действует до :until. Следующие :price сум спишутся с карты сами за день до конца.',
            'number' => 'Номер карты',
            'expire' => 'Срок (ММ/ГГ)',
            'go' => 'Получить SMS-код',
            'code' => 'Код из SMS',
            'code_sent' => 'Payme отправил код на :phone',
            'confirm' => 'Привязать карту',
            'resend' => 'Отправить код ещё раз',
            'resend_in' => 'Новый код — через :s с',
            'back' => 'Изменить карту',
            'kept' => 'Привязана карта',
            'replace' => 'Привязать другую карту',
            'remove' => 'Отвязать карту',
            'removed' => 'Карта отвязана. Автооплаты больше не будет — продлить подписку можно в боте.',
            'done_paid' => 'Готово! Оплата получена, подписка до :until. Дальше спишем сами за день до конца.',
            'done_kept' => 'Готово! Карта привязана. Подписка до :until — дальше спишем сами за день до конца.',
            'done_failed' => 'Карта привязана, но списать оплату не получилось: :why. Проверьте баланс или оплатите в боте.',
            'to_bot' => 'Вернуться в бот',
            'safe' => 'Данные карты принимает и хранит Payme. У нас карта не хранится.',
            'off' => 'Автооплата сейчас недоступна. Оплатите подписку кнопкой Click или Payme в боте.',
            'err_card' => 'Проверьте номер карты (16 цифр) и срок (ММ/ГГ).',
            'err_code' => 'Введите код из SMS.',
            'err_payme' => 'Payme сейчас не отвечает. Попробуйте через пару минут.',
            'err_recurrent' => 'Эта карта не подходит для автооплаты. Привяжите другую карту (Uzcard или Humo).',
            'err_closed' => 'Оплата для вас закрыта. Напишите администратору бота.',
            'err_net' => 'Нет связи. Проверьте интернет и попробуйте ещё раз.',
            'err_sms_old' => 'Код не пришёл? Нажмите «Изменить карту» и попробуйте ещё раз.',
        ],
        'uz' => [
            'title' => "Obunani avto to'lash",
            'lead' => ":period — :price so'm. Pul hozir yechiladi, keyin har safar obuna tugashidan bir kun oldin o'zi yechiladi. Kartani istalgan payt shu yerda uzish mumkin.",
            'lead_paid' => "Obuna :until gacha. Keyingi :price so'm tugashidan bir kun oldin kartadan o'zi yechiladi.",
            'number' => 'Karta raqami',
            'expire' => 'Muddati (OO/YY)',
            'go' => 'SMS-kod olish',
            'code' => 'SMS-kod',
            'code_sent' => 'Payme kodni :phone raqamiga yubordi',
            'confirm' => 'Kartani ulash',
            'resend' => 'Kodni qayta yuborish',
            'resend_in' => 'Yangi kod — :s soniyadan keyin',
            'back' => "Kartani o'zgartirish",
            'kept' => 'Ulangan karta',
            'replace' => 'Boshqa kartani ulash',
            'remove' => 'Kartani uzish',
            'removed' => "Karta uzildi. Avto to'lov bo'lmaydi — obunani botda uzaytirishingiz mumkin.",
            'done_paid' => "Tayyor! To'lov qabul qilindi, obuna :until gacha. Keyin tugashidan bir kun oldin o'zimiz yechamiz.",
            'done_kept' => "Tayyor! Karta ulandi. Obuna :until gacha — keyin tugashidan bir kun oldin o'zimiz yechamiz.",
            'done_failed' => "Karta ulandi, lekin to'lovni yechib bo'lmadi: :why. Balansni tekshiring yoki botda to'lang.",
            'to_bot' => 'Botga qaytish',
            'safe' => "Karta ma'lumotlarini Payme qabul qiladi va saqlaydi. Bizda karta saqlanmaydi.",
            'off' => "Avto to'lov hozir ishlamayapti. Obunani botdagi Click yoki Payme tugmasi bilan to'lang.",
            'err_card' => "Karta raqami (16 raqam) va muddatini (OO/YY) tekshiring.",
            'err_code' => 'SMS-kodni kiriting.',
            'err_payme' => "Payme hozir javob bermayapti. Bir-ikki daqiqadan keyin urinib ko'ring.",
            'err_recurrent' => "Bu karta avto to'lovga mos emas. Boshqa kartani ulang (Uzcard yoki Humo).",
            'err_closed' => "Siz uchun to'lov yopilgan. Bot administratoriga yozing.",
            'err_net' => "Aloqa yo'q. Internetni tekshirib, qayta urinib ko'ring.",
            'err_sms_old' => "Kod kelmadimi? «Kartani o'zgartirish»ni bosib, qayta urinib ko'ring.",
        ],
    ][$locale];

    $lead = $until !== null && $card !== null
        ? str_replace([':until', ':price'], [$until, $price['price']], $t['lead_paid'])
        : str_replace([':period', ':price'], [$price['period'], $price['price']], $t['lead']);
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#33cccc">
    <title>{{ $t['title'] }}</title>
    <style>
        :root { --bg: #eef3f7; --card: #fff; --ink: #0f1b26; --muted: #66788a; --line: #e1e8ee; --brand: #00b4b4; --brand-dark: #009999; --bad: #d64545; --good: #1f9d55; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0e1621; --card: #17212b; --ink: #f1f5f9; --muted: #8b9cae; --line: #263443; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 20px 16px; background: var(--bg); color: var(--ink); font: 16px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .card { width: 100%; max-width: 400px; background: var(--card); border-radius: 22px; padding: 24px 22px; box-shadow: 0 18px 44px -16px rgba(15, 27, 38, .25); }
        h1 { margin: 0 0 8px; font-size: 21px; }
        p { margin: 0 0 16px; color: var(--muted); }
        label { display: block; margin: 0 0 6px; font-size: 14px; color: var(--muted); }
        input { width: 100%; padding: 13px 14px; margin: 0 0 14px; font: inherit; font-size: 18px; letter-spacing: .04em; color: var(--ink); background: transparent; border: 1.5px solid var(--line); border-radius: 12px; outline: none; }
        input:focus { border-color: var(--brand); }
        .row { display: flex; gap: 12px; }
        button, .btn { display: block; width: 100%; padding: 14px; margin: 0 0 10px; font: inherit; font-weight: 600; text-align: center; text-decoration: none; border: 0; border-radius: 12px; cursor: pointer; color: #fff; background: var(--brand); }
        button:hover, .btn:hover { background: var(--brand-dark); }
        button:disabled { opacity: .55; cursor: default; }
        .ghost { color: var(--ink); background: transparent; border: 1.5px solid var(--line); }
        .ghost:hover { background: var(--line); }
        .danger { color: var(--bad); }
        .msg { margin: 0 0 14px; padding: 11px 13px; border-radius: 12px; font-size: 15px; }
        .msg.bad { color: var(--bad); background: rgba(214, 69, 69, .1); }
        .msg.good { color: var(--good); background: rgba(31, 157, 85, .1); }
        .kept { display: flex; justify-content: space-between; align-items: center; padding: 14px; margin: 0 0 14px; border: 1.5px solid var(--line); border-radius: 12px; font-size: 18px; letter-spacing: .04em; }
        .kept small { color: var(--muted); font-size: 14px; letter-spacing: 0; }
        .safe { margin: 14px 0 0; font-size: 13px; text-align: center; }
        .link { background: none; color: var(--brand); padding: 6px; font-weight: 500; }
        .link:hover { background: none; text-decoration: underline; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
<main class="card">
    <h1>{{ $t['title'] }}</h1>

    @if (! $ready)
        <p>{{ $t['off'] }}</p>
        @if ($botLink !== null)<a class="btn" href="{{ $botLink }}">{{ $t['to_bot'] }}</a>@endif
    @else
        <p id="lead">{{ $lead }}</p>
        <div id="msg" class="msg" hidden></div>

        <section id="s-kept" @if ($card === null) hidden @endif>
            <label>{{ $t['kept'] }}</label>
            <div class="kept"><span>{{ $card['number'] ?? '' }}</span><small>{{ $card['expire'] ?? '' }}</small></div>
            <button type="button" class="ghost" id="replace">{{ $t['replace'] }}</button>
            <button type="button" class="ghost danger" id="remove">{{ $t['remove'] }}</button>
        </section>

        <form id="s-card" @if ($card !== null) hidden @endif autocomplete="on">
            <label for="number">{{ $t['number'] }}</label>
            <input id="number" inputmode="numeric" autocomplete="cc-number" placeholder="8600 0000 0000 0000" maxlength="19">
            <div class="row">
                <div style="flex: 1">
                    <label for="expire">{{ $t['expire'] }}</label>
                    <input id="expire" inputmode="numeric" autocomplete="cc-exp" placeholder="MM/YY" maxlength="5">
                </div>
            </div>
            <button type="submit" id="go">{{ $t['go'] }}</button>
        </form>

        <form id="s-code" hidden autocomplete="off">
            <p id="sent"></p>
            <label for="code">{{ $t['code'] }}</label>
            <input id="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8">
            <button type="submit" id="confirm">{{ $t['confirm'] }}</button>
            <button type="button" class="link" id="resend" disabled></button>
            <button type="button" class="link" id="back">{{ $t['back'] }}</button>
        </form>

        <section id="s-done" hidden>
            @if ($botLink !== null)<a class="btn" href="{{ $botLink }}">{{ $t['to_bot'] }}</a>@endif
        </section>

        <p class="safe">🔒 {{ $t['safe'] }}</p>
    @endif
</main>

@if ($ready)
<script>
(() => {
    const T = @json($t);
    const URLS = @json($urls);
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const $ = (id) => document.getElementById(id);
    const show = (id) => ['s-kept', 's-card', 's-code', 's-done'].forEach((s) => { $(s).hidden = s !== id; });
    const say = (text, good = false) => {
        const box = $('msg');
        box.hidden = !text;
        box.textContent = text || '';
        box.className = 'msg ' + (good ? 'good' : 'bad');
    };
    let token = null;
    let timer = null;

    const post = async (url, body) => {
        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify(body),
            });
            if (res.status === 429) return { ok: false, error: 'payme' };
            if (!res.ok) return { ok: false, error: 'net' };
            return await res.json();
        } catch (e) {
            return { ok: false, error: 'net' };
        }
    };

    const why = (answer) => answer.message || T['err_' + answer.error] || T.err_payme;

    const countdown = (ms) => {
        clearInterval(timer);
        let left = Math.max(1, Math.round(ms / 1000));
        const btn = $('resend');
        btn.disabled = true;
        const tick = () => {
            if (left <= 0) { clearInterval(timer); btn.disabled = false; btn.textContent = T.resend; return; }
            btn.textContent = T.resend_in.replace(':s', left--);
        };
        tick();
        timer = setInterval(tick, 1000);
    };

    $('number').addEventListener('input', (e) => {
        const digits = e.target.value.replace(/\D/g, '').slice(0, 16);
        e.target.value = digits.replace(/(\d{4})(?=\d)/g, '$1 ');
    });
    $('expire').addEventListener('input', (e) => {
        const digits = e.target.value.replace(/\D/g, '').slice(0, 4);
        e.target.value = digits.length > 2 ? digits.slice(0, 2) + '/' + digits.slice(2) : digits;
    });

    const sendCard = async () => {
        const number = $('number').value.replace(/\D/g, '');
        const expire = $('expire').value.replace(/\D/g, '');
        if (number.length !== 16 || expire.length !== 4) { say(T.err_card); return; }
        say('');
        $('go').disabled = true;
        const answer = await post(URLS.start, { number, expire });
        $('go').disabled = false;
        if (!answer.ok) { say(why(answer)); return; }
        token = answer.token;
        $('sent').textContent = T.code_sent.replace(':phone', answer.phone || '');
        $('code').value = '';
        show('s-code');
        $('code').focus();
        countdown(answer.wait || 60000);
    };

    $('s-card').addEventListener('submit', (e) => { e.preventDefault(); sendCard(); });
    $('resend').addEventListener('click', () => { show('s-card'); sendCard(); });
    $('back').addEventListener('click', () => { clearInterval(timer); say(''); show('s-card'); });
    $('replace').addEventListener('click', () => { say(''); show('s-card'); $('number').focus(); });

    $('s-code').addEventListener('submit', async (e) => {
        e.preventDefault();
        const code = $('code').value.replace(/\D/g, '');
        if (!code) { say(T.err_code); return; }
        $('confirm').disabled = true;
        const answer = await post(URLS.confirm, { token, code });
        $('confirm').disabled = false;
        if (!answer.ok) { say(why(answer)); return; }
        clearInterval(timer);
        $('lead').hidden = true;
        if (answer.charged) say(T.done_paid.replace(':until', answer.until || ''), true);
        else if (answer.error) say(T.done_failed.replace(':why', answer.error));
        else say(T.done_kept.replace(':until', answer.until || ''), true);
        show('s-done');
    });

    $('remove').addEventListener('click', async () => {
        $('remove').disabled = true;
        const answer = await post(URLS.remove, {});
        $('remove').disabled = false;
        if (!answer.ok) { say(why(answer)); return; }
        $('lead').hidden = true;
        say(T.removed, true);
        show('s-done');
    });
})();
</script>
@endif
</body>
</html>
