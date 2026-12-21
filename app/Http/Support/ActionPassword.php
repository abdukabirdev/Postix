<?php

declare(strict_types=1);

namespace App\Http\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A dangerous action in the panel is confirmed by the password of whoever
 * is logged in (the owner, 12-19, after Zanjeer Security was switched off
 * by one stray click): a bot turned off, a bot's token taken off or
 * replaced, a bot's payment switched off or its price changed, the
 * deleted-message notices turned off.
 *
 * The page asks for it by itself: the answer 423 {password_required}
 * makes requestJson (monitoring.js) show the password window and send the
 * same request again with "password". 5 wrong ones in 10 minutes - wait.
 * Each confirmed action is logged with who did it.
 */
final class ActionPassword
{
    public const FIELD = 'password';

    private const TRIES = 5;

    private const DECAY_SECONDS = 600;

    /**
     * @param string               $action  what is confirmed, for the log (security_bot.off, sender_bot.token, ...)
     * @param array<string, mixed> $context more for the log
     *
     * @throws HttpResponseException 423 - no password or a wrong one; 429 - too many wrong ones
     */
    public static function confirm(Request $request, string $action, array $context = []): void
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            throw new HttpResponseException(response()->json(['message' => __('driver_check.password.needed')], 401));
        }

        $password = $request->input(self::FIELD);

        if (! is_string($password) || $password === '') {
            throw self::ask(__('driver_check.password.needed'));
        }

        $key = 'action-password:' . $user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            throw new HttpResponseException(response()->json([
                'message' => __('driver_check.password.too_many', ['minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60))]),
            ], 429));
        }

        $hash = (string) $user->getAuthPassword();

        if ($hash === '' || ! Hash::check($password, $hash)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            Log::warning('Panel action: wrong password', ['action' => $action, 'user' => $user->getAuthIdentifier()]);

            throw self::ask(__('driver_check.password.wrong'), wrong: true);
        }

        RateLimiter::clear($key);

        Log::info('Panel action confirmed by password', [
            'action' => $action,
            'user' => $user->getAuthIdentifier(),
            'name' => $user instanceof Model ? $user->getAttribute('name') : null,
            ...$context,
        ]);
    }

    private static function ask(string $message, bool $wrong = false): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'message' => $message,
            'password_required' => true,
            'wrong' => $wrong,
        ], 423));
    }
}
