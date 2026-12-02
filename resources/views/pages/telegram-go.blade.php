@php
    $texts = [
        'a' => ["E'lon egasi", 'Автор объявления', "E'lon egasiga yozish", 'Написать автору'],
        'p' => ["E'lon egasi", 'Автор объявления', "E'lon egasiga yozish", 'Написать автору'],
        'c' => ['Boshqa yuklar', 'Другие грузы', 'Kanalni ochish', 'Открыть канал'],
        'b' => ["E'lon berish", 'Разместить объявление', 'Botni ochish', 'Открыть бота'],
    ][$kind];
@endphp
<!doctype html>
<html lang="uz">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $texts[0] }} · {{ '@' . $name }}</title>
    <style>
        :root { --bg: #eef3f8; --card: #fff; --ink: #14202b; --muted: #6b7a88; --tg: #2aabee; --tg-dark: #1e96d4; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0f1720; --card: #17212b; --ink: #e9eef3; --muted: #8b9aa8; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px;
               background: var(--bg); color: var(--ink); font: 16px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .card { width: 100%; max-width: 380px; background: var(--card); border-radius: 20px; padding: 32px 24px 24px;
                text-align: center; box-shadow: 0 10px 30px rgba(0, 0, 0, .08); }
        .avatar { width: 88px; height: 88px; margin: 0 auto 16px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
                  background: linear-gradient(135deg, #5fc8f5, var(--tg-dark)); color: #fff; font-size: 40px; font-weight: 700; }
        .kind { margin: 0; font-size: 22px; font-weight: 700; }
        .kind-ru { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
        .name { margin: 14px 0 24px; font-size: 17px; font-weight: 600; color: var(--tg-dark); word-break: break-all; }
        .go { display: block; padding: 15px 16px; border-radius: 14px; background: var(--tg); color: #fff; text-decoration: none;
              font-size: 17px; font-weight: 700; }
        .go:active, .go:hover { background: var(--tg-dark); }
        .go small { display: block; font-size: 13px; font-weight: 500; opacity: .85; }
        .site { margin: 18px 0 0; color: var(--muted); font-size: 12px; }
    </style>
</head>
<body>
    <main class="card">
        <div class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</div>
        <h1 class="kind">{{ $texts[0] }}</h1>
        <p class="kind-ru">{{ $texts[1] }}</p>
        <p class="name">{{ '@' . $name }}</p>
        <a class="go" href="{{ $url }}" rel="nofollow noopener">
            {{ $texts[2] }}
            <small>{{ $texts[3] }} · Telegram</small>
        </a>
        <p class="site">postixai.uz</p>
    </main>
</body>
</html>
