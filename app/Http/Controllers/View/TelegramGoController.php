<?php

declare(strict_types=1);

namespace App\Http\Controllers\View;

use App\Application\Telegram\Services\SenderBotLinks;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /t/{name}: the page the sender bot's buttons open - who it is (a
 * channel, the post's author, our bot) and a button that opens Telegram.
 * Public, no login. Only t.me/<name> is ever opened from it.
 */
final class TelegramGoController extends Controller
{
    public function __invoke(Request $request, string $name): Response
    {
        $kind = (string) $request->query('k', 'a');
        $kind = in_array($kind, SenderBotLinks::KINDS, true) ? $kind : 'a';

        /* "?start=" with nothing (the bot's own button) comes as null after the empty-string middleware. */
        $start = $request->query->has('start') ? (string) $request->query('start', '') : null;
        $start =is_string($start) && preg_match('~^' . SenderBotLinks::START . '$~', $start) ? $start : null;

        return response()
            ->view('pages.telegram-go', [
                'name' => $name,
                'kind' => $kind,
                'url' => SenderBotLinks::telegram($name, $start),
            ])
            ->header('X-Robots-Tag', 'noindex');
    }
}
