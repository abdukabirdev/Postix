<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\SecurityBot\SecurityBotHandler;
use App\Application\Telegram\SecurityBot\SecurityBotService;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The profile bot's updates (Zanjeer Security). The webhook points at
 * izicrm.uz (our server does not get Telegram's webhooks); its
 * TelegramPostixSenderBotController::zanjeerSecurityWebhook forwards every
 * update here with X-Postix-Secret:
 * Telegram -> https://izicrm.uz/api/telegram/postix-zanjeer-security -> here.
 * The panel sets it when a token is connected (SecurityBotService::setWebhook).
 */
final class SecurityBotWebhookController extends Controller
{
    /** The same secret sits in the izicrm controller. */
    private const SECRET = 'HeA0T1fbwkshVp795JrpdLIdUZSlnQDp6NDscJ0mOjs';

    public function handle(Request $request, SecurityBotService $bot, SecurityBotSettings $settings, SecurityBotHandler $handler): JsonResponse
    {
        if (! hash_equals(self::SECRET, (string) $request->header('X-Postix-Secret'))) {
            Log::warning('Security bot webhook: wrong secret', ['ip' => $request->ip()]);

            return response()->json(['ok' => false], 403);
        }

        $update = $request->json()->all();

        /* The chain check (SecurityBotService::ping): it came back through izicrm; nothing is kept. */
        if (is_string($update['postix_ping'] ?? null)) {
            $settings->notePing(mb_substr($update['postix_ping'], 0, 64));

            return response()->json(['ok' => true, 'ping' => true]);
        }

        if (! isset($update['update_id'])) {
            return response()->json(['ok' => false, 'error' => 'no update_id'], 422);
        }

        /* Off or not connected in the panel: taken and left, or Telegram keeps sending it. */
        if (! $settings->enabled()) {
            return response()->json(['ok' => true, 'skipped' => 'disabled']);
        }

        try {
            /* Telegram and izicrm may send one update again: the unique update_id keeps it once. */
            $row = $bot->handleUpdate($update);

            /* Kept before, or a profile not let in (yet): their chats are not ours to keep. */
            if ($row === null) {
                return response()->json(['ok' => true, 'skipped' => true]);
            }

            /* What the owner is told goes after the answer: izicrm waits 10 s at most, and Telegram holds the next updates meanwhile. */
            $done = false;

            /* Once: a long-lived app (tests, Octane) runs every callback ever registered at each end. */
            app()->terminating(static function () use ($handler, $row, &$done): void {
                if ($done) {
                    return;
                }

                $done = true;
                @set_time_limit(120);
                $handler->handle($row);
            });
        } catch (Throwable $e) {
            /* Still 200: on an error Telegram would send this update again and again, holding back the next ones. */
            Log::error('Security bot webhook: update failed', [
                'update_id' => $update['update_id'],
                'error' => $e->getMessage(),
            ]);

            $settings->setState(['error' => mb_substr($e->getMessage(), 0, 300), 'error_at' => now()->toIso8601String()]);

            return response()->json(['ok' => true, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return response()->json(['ok' => true]);
    }
}
