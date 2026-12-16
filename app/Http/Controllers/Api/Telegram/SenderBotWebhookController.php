<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Services\SenderBotService;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The sender bot's updates: Telegram -> https://postixai.uz/api/telegram/sender-bot/webhook,
 * with the webhook's secret (SenderBotService::SECRET) in
 * X-Telegram-Bot-Api-Secret-Token. The panel sets it when a token is
 * connected (SenderBotService::setWebhook).
 *
 * The same secret as X-Postix-Secret is taken too: that is how izicrm.uz
 * forwarded the updates before 12-16, while the site's certificate was
 * dead, and how it still does until the webhook is set again.
 */
final class SenderBotWebhookController extends Controller
{
    /** One update is handled once (Telegram may send it again), seconds. */
    private const SEEN_FOR = 86400;

    public function handle(Request $request, SenderBotService $bot, SenderBotSettings $settings): JsonResponse
    {
        if (! self::trusted($request)) {
            Log::warning('Sender bot webhook: wrong secret', ['ip' => $request->ip()]);

            return response()->json(['ok' => false], 403);
        }

        $update = $request->json()->all();

        if (! isset($update['update_id'])) {
            return response()->json(['ok' => false, 'error' => 'no update_id'], 422);
        }

        /* Off or not connected in the panel: taken and left, or Telegram keeps sending it. */
        if (! $settings->enabled()) {
            return response()->json(['ok' => true, 'skipped' => 'disabled']);
        }

        if (! Cache::add('sender_bot:update:' . $update['update_id'], true, self::SEEN_FOR)) {
            return response()->json(['ok' => true, 'skipped' => 'duplicate']);
        }

        try {
            $bot->handleUpdate($update);
        } catch (Throwable $e) {
            /* Still 200: on an error Telegram would send this update again and again, holding back the next ones. */
            Log::error('Sender bot webhook: update failed', [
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
            if (hash_equals(SenderBotService::SECRET, (string) $request->header($header))) {
                return true;
            }
        }

        return false;
    }
}
