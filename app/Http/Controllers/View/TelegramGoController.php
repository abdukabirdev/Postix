<?php

declare(strict_types=1);

namespace App\Http\Controllers\View;

use App\Application\Telegram\Services\SenderBotLinkClicks;
use App\Application\Telegram\Services\SenderBotLinks;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramLinkClick;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /t/{name}: the page the sender bot's links open - who it is (a
 * channel, the post's author, our bot) and a button that opens Telegram.
 * GET /t/{name}/go: that button - counted, then on to t.me. The page goes
 * there by itself after AUTO_SECONDS (the owner, 12-03), with &auto=1:
 * counted apart, as "went on by itself".
 * Public, no login. Only t.me/<name> is ever opened from it. Both visits
 * are counted (SenderBotLinkClicks) with the post and the group the link
 * was in (&p=&g=).
 */
final class TelegramGoController extends Controller
{
    /** The page opens Telegram by itself after this, seconds. */
    public const AUTO_SECONDS = 2;

    public function __construct(private readonly SenderBotLinkClicks $clicks) {}

    public function __invoke(Request $request, string $name): Response
    {
        [$kind, $start] = self::query($request);

        $this->clicks->record($request, TelegramLinkClick::STEP_OPEN, $name, $kind, $start);

        $go = route('telegram.go.on', ['name' => $name], false) . '?';
        $query = array_filter([
            'k' => $kind,
            'p' => $request->query('p'),
            'g' => $request->query('g'),
        ], static fn ($v) => is_string($v) && $v !== '');

        if ($start !== null) {
            $query['start'] = $start;
        }

        return response()
            ->view('pages.telegram-go', [
                'name' => $name,
                'kind' => $kind,
                'url' => SenderBotLinks::telegram($name, $start),
                'go' => $go . http_build_query($query),
                'auto' => $go . http_build_query([...$query, 'auto' => '1']),
                'seconds' => self::AUTO_SECONDS,
            ])
            ->header('X-Robots-Tag', 'noindex');
    }

    public function on(Request $request, string $name): RedirectResponse
    {
        [$kind, $start] = self::query($request);

        $step = $request->query('auto') === '1' ? TelegramLinkClick::STEP_AUTO : TelegramLinkClick::STEP_GO;
        $this->clicks->record($request, $step, $name, $kind, $start);

        return redirect()->away(SenderBotLinks::telegram($name, $start))->header('X-Robots-Tag', 'noindex');
    }

    /** @return array{0: string, 1: string|null} the kind, the start parameter (null: none) */
    private static function query(Request $request): array
    {
        $kind = (string) $request->query('k', 'a');
        $kind = in_array($kind, SenderBotLinks::KINDS, true) ? $kind : 'a';

        /* "?start=" with nothing (the bot's own button) comes as null after the empty-string middleware. */
        $start = $request->query->has('start') ? (string) $request->query('start', '') : null;
        $start = is_string($start) && preg_match('~^' . SenderBotLinks::START . '$~', $start) ? $start : null;

        return [$kind, $start];
    }
}
