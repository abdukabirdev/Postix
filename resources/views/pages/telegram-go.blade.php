@php
    /* [heading uz, heading ru, button uz, button ru, line uz, line ru] */
    $texts = [
        'a' => ["E'lon egasi", 'Автор объявления', "E'lon egasiga yozish", 'Написать автору', "Yuk bo'yicha to'g'ridan-to'g'ri Telegram orqali yozing", 'Напишите по грузу прямо в Telegram'],
        'p' => ["E'lon egasi", 'Автор объявления', "E'lon egasiga yozish", 'Написать автору', "Yuk bo'yicha to'g'ridan-to'g'ri Telegram orqali yozing", 'Напишите по грузу прямо в Telegram'],
        'c' => ['Boshqa yuklar', 'Другие грузы', 'Kanalni ochish', 'Открыть канал', "Har kuni yangi yuklar - kanalga a'zo bo'ling", 'Новые грузы каждый день - подпишитесь на канал'],
        'b' => ["E'lon berish", 'Разместить объявление', 'Botni ochish', 'Открыть бота', "E'loningizni guruhlarga bot orqali joylang", 'Разместите своё объявление в группах через бота'],
    ][$kind];

    /* A colour of its own for each name, like Telegram's letter avatars. */
    $palettes = [['#ff885e', '#ff516a'], ['#ffcd6a', '#ffa85c'], ['#82b1ff', '#665fff'], ['#a0de7e', '#54cb68'], ['#53edd6', '#28c9b7'], ['#72d5fd', '#2a9ef1'], ['#e0a2f3', '#d669ed']];
    $palette = $palettes[crc32(strtolower($name)) % count($palettes)];
    $icon = $kind === 'c' ? 'channel' : ($kind === 'b' ? 'bot' : 'person');
@endphp
<!doctype html>
<html lang="uz">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#2aabee">
    <title>{{ $texts[0] }} · {{ '@' . $name }}</title>
    <meta property="og:title" content="{{ $texts[0] }} · {{ '@' . $name }}">
    <meta property="og:description" content="{{ $texts[4] }}">
    <style>
        :root {
            --bg: #e7eef5; --bg2: #d4e4f1; --card: #ffffff; --ink: #0f1b26; --muted: #66788a; --line: #e6ecf1;
            --tg: #2aabee; --tg-dark: #1688cf; --chip: #eef6fc;
        }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0e1621; --bg2: #13202e; --card: #17212b; --ink: #f1f5f9; --muted: #8b9cae; --line: #233140; --chip: #1c2c3b; }
        }
        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0; min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center;
            padding: 24px 16px calc(24px + env(safe-area-inset-bottom));
            color: var(--ink); font: 16px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
            background:
                radial-gradient(1200px 600px at 10% -10%, rgba(42, 171, 238, .22), transparent 60%),
                radial-gradient(900px 500px at 110% 110%, rgba(102, 95, 255, .16), transparent 60%),
                linear-gradient(180deg, var(--bg), var(--bg2));
        }
        .card {
            position: relative; width: 100%; max-width: 400px; background: var(--card); border-radius: 28px; overflow: hidden;
            box-shadow: 0 1px 2px rgba(15, 27, 38, .06), 0 20px 50px -12px rgba(15, 27, 38, .22);
            animation: rise .45s cubic-bezier(.2, .8, .2, 1) both;
        }
        .cover { height: 92px; background: linear-gradient(135deg, var(--tg), #665fff); position: relative; }
        .cover::after {
            content: ""; position: absolute; inset: 0; opacity: .18;
            background-image: radial-gradient(circle at 1px 1px, #fff 1.2px, transparent 0); background-size: 18px 18px;
        }
        .body { padding: 0 24px 24px; text-align: center; }
        .avatar {
            position: relative; width: 104px; height: 104px; margin: -52px auto 14px; border-radius: 50%;
            border: 4px solid var(--card); background: linear-gradient(135deg, {{ $palette[0] }}, {{ $palette[1] }});
            display: flex; align-items: center; justify-content: center; color: #fff; font-size: 42px; font-weight: 700; overflow: hidden;
            box-shadow: 0 6px 18px rgba(15, 27, 38, .18);
        }
        .avatar img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .chip {
            display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; background: var(--chip);
            color: var(--tg-dark); font-size: 12.5px; font-weight: 600;
        }
        @media (prefers-color-scheme: dark) { .chip { color: #6cc4f5; } }
        .chip svg { width: 14px; height: 14px; fill: currentColor; }
        h1 { margin: 10px 0 0; font-size: 24px; line-height: 1.2; font-weight: 750; letter-spacing: -.01em; }
        .ru { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
        .name {
            margin: 14px auto 0; display: inline-flex; align-items: center; gap: 8px; max-width: 100%;
            padding: 8px 14px; border-radius: 12px; border: 1px solid var(--line); font-size: 16px; font-weight: 600; word-break: break-all;
        }
        .name button {
            flex: none; border: 0; background: none; padding: 2px; margin: -2px; color: var(--muted); cursor: pointer; border-radius: 6px;
            display: inline-flex;
        }
        .name button:hover { color: var(--tg-dark); }
        .name svg { width: 16px; height: 16px; fill: currentColor; }
        .line { margin: 16px 0 22px; color: var(--muted); font-size: 14px; }
        .line span { display: block; font-size: 13px; opacity: .85; }
        .go {
            position: relative; overflow: hidden;
            display: flex; align-items: center; justify-content: center; gap: 12px; padding: 15px 18px; border-radius: 16px;
            background: linear-gradient(180deg, #37b5f2, var(--tg-dark)); color: #fff; text-decoration: none; text-align: left;
            box-shadow: 0 10px 24px -8px rgba(22, 136, 207, .65); transition: transform .15s ease, box-shadow .15s ease;
        }
        .go:hover { transform: translateY(-1px); box-shadow: 0 14px 28px -8px rgba(22, 136, 207, .7); }
        .go:active { transform: translateY(1px); }
        .go .bar { position: absolute; left: 0; bottom: 0; height: 4px; width: 100%; background: rgba(255, 255, 255, .55); transform-origin: left; transform: scaleX(0); }
        .go.auto .bar { animation: fill var(--auto) linear forwards; }
        .go svg { flex: none; width: 26px; height: 26px; fill: #fff; }
        .go b { display: block; font-size: 17px; line-height: 1.2; }
        .go small { display: block; font-size: 13px; font-weight: 500; opacity: .85; }
        .safe { margin: 14px 0 0; display: flex; align-items: center; justify-content: center; gap: 6px; color: var(--muted); font-size: 12px; }
        .safe svg { width: 13px; height: 13px; fill: #34c759; }
        .foot { margin-top: 18px; color: var(--muted); font-size: 12px; letter-spacing: .02em; }
        .foot b { color: var(--ink); font-weight: 650; }
        .toast {
            position: fixed; left: 50%; bottom: calc(24px + env(safe-area-inset-bottom)); transform: translate(-50%, 20px); opacity: 0;
            padding: 9px 16px; border-radius: 12px; background: rgba(15, 27, 38, .9); color: #fff; font-size: 14px; pointer-events: none;
            transition: opacity .2s ease, transform .2s ease;
        }
        .toast.on { opacity: 1; transform: translate(-50%, 0); }
        .soon { margin: 12px 0 0; color: var(--muted); font-size: 13px; }
        .soon span { display: block; font-size: 12px; opacity: .85; }
        @keyframes fill { to { transform: scaleX(1); } }
        @keyframes rise { from { opacity: 0; transform: translateY(14px) scale(.98); } to { opacity: 1; transform: none; } }
        @media (prefers-reduced-motion: reduce) { .card { animation: none; } .go { transition: none; } }
    </style>
</head>
<body>
    <main class="card">
        <div class="cover" aria-hidden="true"></div>
        <div class="body">
            <div class="avatar" aria-hidden="true">
                {{ mb_strtoupper(mb_substr($name, 0, 1)) }}
                <img src="https://t.me/i/userpic/320/{{ $name }}.jpg" alt="" referrerpolicy="no-referrer" onerror="this.remove()" onload="if (this.naturalWidth < 2) this.remove()">
            </div>

            <span class="chip">
                @if ($icon === 'channel')
                    <svg viewBox="0 0 24 24"><path d="M3 10v4a1 1 0 0 0 1 1h2l4.3 3.6A1 1 0 0 0 12 18V6a1 1 0 0 0-1.7-.7L6 9H4a1 1 0 0 0-1 1Zm13.5 2A4.5 4.5 0 0 0 14 8v8a4.5 4.5 0 0 0 2.5-4ZM14 3.2v2.1a7 7 0 0 1 0 13.4v2.1a9 9 0 0 0 0-17.6Z"/></svg>
                @elseif ($icon === 'bot')
                    <svg viewBox="0 0 24 24"><path d="M12 2a1 1 0 0 1 1 1v1h4a3 3 0 0 1 3 3v9a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h4V3a1 1 0 0 1 1-1ZM9 10.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Zm6 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3ZM2 11h1v4H2a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1Zm20 0a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-1v-4h1Z"/></svg>
                @else
                    <svg viewBox="0 0 24 24"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-4.4 0-8 2.2-8 5v1a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-1c0-2.8-3.6-5-8-5Z"/></svg>
                @endif
                Telegram
            </span>

            <h1>{{ $texts[0] }}</h1>
            <p class="ru">{{ $texts[1] }}</p>

            <div class="name">
                <span>{{ '@' . $name }}</span>
                <button type="button" id="copy" title="Nusxa olish · Копировать" aria-label="Nusxa olish · Копировать">
                    <svg viewBox="0 0 24 24"><path d="M8 3h9a3 3 0 0 1 3 3v11h-2V6a1 1 0 0 0-1-1H8V3Zm-3 4h9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z"/></svg>
                </button>
            </div>

            <p class="line">{{ $texts[4] }}<span>{{ $texts[5] }}</span></p>

            <a class="go" id="go" href="{{ $go }}" rel="nofollow noopener" style="--auto: {{ $seconds }}s">
                <i class="bar" aria-hidden="true"></i>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21.9 4.6 18.8 19.3c-.2 1-.9 1.3-1.7.8l-4.7-3.5-2.3 2.2c-.3.3-.5.5-1 .5l.3-4.8 8.8-7.9c.4-.3-.1-.5-.6-.2L6.8 13.2 2.2 11.8c-1-.3-1-1 .2-1.5l17.9-6.9c.8-.3 1.6.2 1.6 1.2Z"/></svg>
                <span><b>{{ $texts[2] }}</b><small>{{ $texts[3] }}</small></span>
            </a>

            <p class="soon" id="soon" hidden><b id="left">{{ $seconds }}</b> soniyadan keyin o'zi ochiladi<span>Откроется само через <b id="left-ru">{{ $seconds }}</b> сек</span></p>

            <p class="safe">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5l-8-3Zm-1.2 14.2-3.5-3.5 1.4-1.4 2.1 2.1 4.6-4.6 1.4 1.4-6 6Z"/></svg>
                Telegram'da ochiladi · Откроется в Telegram
            </p>
        </div>
    </main>

    <p class="foot"><b>Postix AI</b> · postixai.uz</p>

    <div class="toast" id="toast" role="status">{{ '@' . $name }} · nusxa olindi</div>

    <script>
        /*
         * Telegram opens by itself after a moment (the owner, 12-03), counted
         * as "auto". A press before that is a press; back on this page from
         * Telegram it does not go again.
         */
        (function () {
            var go = document.getElementById('go');
            var seconds = {{ (int) $seconds }};
            var timers = [];
            var stop = function () { timers.forEach(clearTimeout); timers = []; go.classList.remove('auto'); document.getElementById('soon').hidden = true; };

            go.addEventListener('click', stop);
            window.addEventListener('pageshow', function (e) { if (e.persisted) stop(); });

            document.getElementById('soon').hidden = false;
            go.classList.add('auto');

            for (var i = 1; i < seconds; i++) {
                timers.push(setTimeout(function (left) {
                    document.getElementById('left').textContent = left;
                    document.getElementById('left-ru').textContent = left;
                }, i * 1000, seconds - i));
            }

            timers.push(setTimeout(function () {
                stop();
                window.location.replace(@js($auto));
            }, seconds * 1000));
        })();

        document.getElementById('copy').addEventListener('click', function () {
            var done = function () {
                var toast = document.getElementById('toast');
                toast.classList.add('on');
                setTimeout(function () { toast.classList.remove('on'); }, 1600);
            };
            try {
                navigator.clipboard.writeText(@js('@' . $name)).then(done, function () {});
            } catch (e) {}
        });
    </script>
</body>
</html>
