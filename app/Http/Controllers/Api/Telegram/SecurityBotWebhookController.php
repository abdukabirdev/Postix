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
 * The profile bot's updates (Zanjeer Security):
 * Telegram -> https://postixai.uz/api/telegram/security-bot/webhook, with the
 * webhook's secret (SecurityBotService::SECRET) in
 * X-Telegram-Bot-Api-Secret-Token. The panel sets it when a token is
 * connected (SecurityBotService::setWebhook).
 *
 * The same secret as X-Postix-Secret is taken too: that is how izicrm.uz
 * (TelegramPostixSenderBotController::zanjeerSecurityWebhook) forwarded the
 * updates before 12-16, and how it still does until the webhook is set again.
 */
final class SecurityBotWebhookController extends Controller
{
    public function handle(Request $request, SecurityBotService $bot, SecurityBotSettings $settings, SecurityBotHandler $handler): JsonResponse
    {
        if (! self::trusted($request)) {
            Log::warning('Security bot webhook: wrong secret', ['ip' => $request->ip()]);

            return response()->json(['ok' => false], 403);
        }

        $update = $request->json()->all();

        /* The address check (SecurityBotService::ping): it reached us from outside; nothing is kept. */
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
            /* Telegram may send one update again: the unique update_id keeps it once. */
            $row = $bot->handleUpdate($update);

            /* Kept before, or a profile not let in (yet): their chats are not ours to keep. */
            if ($row === null) {
                return response()->json(['ok' => true, 'skipped' => true]);
            }

            /* What the owner is told goes after the answer: Telegram holds the next updates while it waits. */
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

    /** Telegram's own header, or izicrm's. */
    private static function trusted(Request $request): bool
    {
        foreach (['X-Telegram-Bot-Api-Secret-Token', 'X-Postix-Secret'] as $header) {
            if (hash_equals(SecurityBotService::SECRET, (string) $request->header($header))) {
                return true;
            }
        }

        return false;
    }
}
