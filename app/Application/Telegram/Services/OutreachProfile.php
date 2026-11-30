<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The name and username of an outreach account, set by its listener when the
 * developer asks (POST /api/telegram/outreach/accounts/{id}/profile): only
 * the process that holds the session can change them.
 *
 * $telegram is the account's API (the listener's handler itself).
 */
final class OutreachProfile
{
    /**
     * @param array{first_name?: string|null, last_name?: string|null, username?: string|null} $profile
     */
    public function ask(int $accountId, array $profile): void
    {
        Cache::forever($this->key($accountId), ['wanted' => $profile, 'done' => false, 'result' => null, 'asked_at' => now()->toDateTimeString()]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function state(int $accountId): ?array
    {
        $state = Cache::get($this->key($accountId));

        return is_array($state) ? $state : null;
    }

    public function tick(object $telegram, int $accountId): void
    {
        $state = Cache::get($this->key($accountId));

        if (! is_array($state) || ! empty($state['done'])) {
            return;
        }

        $wanted = (array) ($state['wanted'] ?? []);
        $result = [];

        if (isset($wanted['first_name']) || isset($wanted['last_name'])) {
            try {
                $telegram->account->updateProfile(array_filter([
                    'first_name' => $wanted['first_name'] ?? null,
                    'last_name' => $wanted['last_name'] ?? '',
                ], static fn ($v): bool => $v !== null));
                $result['name'] = 'ok';
            } catch (Throwable $e) {
                $result['name'] = $e->getMessage();
            }
        }

        if (isset($wanted['username'])) {
            try {
                $telegram->account->updateUsername(['username' => (string) $wanted['username']]);
                $result['username'] = 'ok';
            } catch (Throwable $e) {
                $result['username'] = $e->getMessage();
            }
        }

        Log::info('Outreach: profile set', ['account_id' => $accountId, 'result' => $result]);

        Cache::forever($this->key($accountId), ['done' => true, 'done_at' => now()->toDateTimeString(), 'result' => $result] + $state);
    }

    private function key(int $accountId): string
    {
        return "outreach:profile:{$accountId}";
    }
}
