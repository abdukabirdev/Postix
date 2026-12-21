<?php

declare(strict_types=1);

namespace App\Http\Controllers\View;

use App\Application\Telegram\Payments\BotCards;
use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\PaymeSubscribeError;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The card page (the owner, 12-19): the bot's "add a card" button opens
 * GET /pay/card?bot=&user=&l= (signed by us, for a week - BotCards::url):
 * the card, Payme's SMS code, done; or the kept card and "remove". The
 * page talks to the three POSTs below, each signed the same way. The card
 * number goes on to Payme (PaymeSubscribe) and is never kept or logged.
 */
final class BotCardController extends Controller
{
    public function __construct(
        private readonly BotCards $cards,
        private readonly BotPayments $payments,
    ) {}

    public function show(Request $request): Response
    {
        [$bot, $userId, $locale] = $this->who($request);
        $card = $this->cards->card($bot, $userId);
        $until = $this->payments->subscription($bot, $userId)?->paid_until;
        $expires = now()->addHours(2);
        $signed = fn (string $name): string => URL::temporarySignedRoute($name, $expires, ['bot' => $bot, 'user' => $userId, 'l' => $locale]);

        return response()->view('pages.bot-card', [
            'locale' => $locale,
            'bot' => $bot,
            'ready' => $this->cards->ready() && $this->payments->ready($bot),
            'card' => $card === null ? null : ['number' => $card->number, 'expire' => $card->expire],
            'until' => $until?->isFuture() ? $until->format('d.m.Y') : null,
            'price' => $this->payments->price($bot, $locale),
            'botLink' => $this->botLink($bot),
            'urls' => [
                'start' => $signed('telegram.card.start'),
                'confirm' => $signed('telegram.card.confirm'),
                'remove' => $signed('telegram.card.remove'),
            ],
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /** The card -> Payme sends its SMS code. */
    public function start(Request $request): JsonResponse
    {
        [$bot, $userId] = $this->who($request);
        $number = preg_replace('/\D/', '', (string) $request->input('number')) ?? '';
        $expire = preg_replace('/\D/', '', (string) $request->input('expire')) ?? '';

        if (strlen($number) !== 16 || strlen($expire) !== 4) {
            return response()->json(['ok' => false, 'error' => 'card']);
        }

        if (! $this->payments->target($bot)->canPay($userId)) {
            return response()->json(['ok' => false, 'error' => 'closed']);
        }

        try {
            $sent = $this->cards->start($number, $expire);
        } catch (PaymeSubscribeError $e) {
            return $this->refused($e);
        }

        return response()->json(['ok' => true, ...$sent]);
    }

    /** The SMS code -> the card kept, the month taken when due. */
    public function confirm(Request $request): JsonResponse
    {
        [$bot, $userId] = $this->who($request);
        $token = (string) $request->input('token');
        $code = preg_replace('/\D/', '', (string) $request->input('code')) ?? '';

        if ($token === '' || strlen($token) > 2000 || $code === '') {
            return response()->json(['ok' => false, 'error' => 'code']);
        }

        try {
            $done = $this->cards->confirm($bot, $userId, $token, $code);
        } catch (PaymeSubscribeError $e) {
            return $this->refused($e);
        }

        return response()->json(['ok' => true, ...$done]);
    }

    public function remove(Request $request): JsonResponse
    {
        [$bot, $userId] = $this->who($request);
        $this->cards->remove($bot, $userId);

        return response()->json(['ok' => true]);
    }

    /** Back to the bot's chat. */
    private function botLink(string $bot): ?string
    {
        $settings = $bot === BotPaymentSettings::SENDER ? app(SenderBotSettings::class) : app(SecurityBotSettings::class);
        $username = $settings->current()['bot']['username'] ?? null;

        return is_string($username) && $username !== '' ? 'https://t.me/' . $username : null;
    }

    /** @return array{0: string, 1: int, 2: string} */
    private function who(Request $request): array
    {
        $bot = (string) $request->query('bot');
        $userId = (int) $request->query('user');
        $locale = $request->query('l') === 'uz' ? 'uz' : 'ru';

        abort_unless(in_array($bot, BotPaymentSettings::BOTS, true) && $userId > 0, 404);

        return [$bot, $userId, $locale];
    }

    private function refused(PaymeSubscribeError $e): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => match ($e->paymeCode) {
                0 => 'payme',
                -1 => 'recurrent',
                default => 'said',
            },
            'message' => $e->paymeCode === 0 ? null : $e->getMessage(),
        ]);
    }
}
