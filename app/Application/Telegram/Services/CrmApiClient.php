<?php

declare(strict_types=1);

namespace App\Application\Telegram\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The CRM's own API (config/services.php "crm"): POST /v1/login with the
 * email and password from .env, then bearer requests.
 *
 * The token is logged in anew every day (the owner, 12-10: "daily
 * login"). A CRM that drops it earlier answers 401: the cached token is
 * forgotten, a new one is logged in once and the request is repeated.
 */
final class CrmApiClient
{
    private const TOKEN_KEY = 'crm_api_token';

    private const TOKEN_TTL_DAYS = 1;

    /*
     * Asked from inside the listener: a slow CRM must not hold it up.
     */
    private const TIMEOUT_SECONDS = 5;

    /**
     * GET /v1/queries?include=operations,sales,payments.currency&search=…
     *
     * @return array<string, mixed> the decoded body
     */
    public function searchQueries(string $search): array
    {
        $response = $this->get('v1/queries', [
            'include' => 'operations,sales,payments.currency',
            'search' => $search,
        ]);

        return (array) $response->json();
    }

    /**
     * The request with this number (custom_id, e.g. EGS22552):
     * GET /v1/queries?sort=-id&filter[custom_id]=… The filter may match
     * a part of the number, so only the very same number is taken.
     *
     * @return array<string, mixed>|null null when the CRM has no such request
     */
    public function findQuery(string $customId): ?array
    {
        $body = (array) $this->get('v1/queries', [
            'sort' => '-id',
            'filter[custom_id]' => $customId,
        ], log: false)->json();

        $rows = $body['data']['data'] ?? $body['data'] ?? [];
        $wanted = mb_strtoupper(trim($customId));

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && mb_strtoupper(trim((string) ($row['custom_id'] ?? ''))) === $wanted) {
                return $row;
            }
        }

        return null;
    }

    public function configured(): bool
    {
        return $this->baseUrl() !== ''
            && (string) config('services.crm.email') !== ''
            && (string) config('services.crm.password') !== '';
    }

    /**
     * A fresh login with the .env login, for the developer's check
     * (/api/telegram/report/crm-login): what the CRM answered. Never the
     * password or the token; the bot's cached token is left as it is.
     *
     * @return array<string, mixed>
     */
    public function checkLogin(): array
    {
        $email = (string) config('services.crm.email');
        $password = (string) config('services.crm.password');
        $result = [
            'checked_at' => now()->toIso8601String(),
            'configured' => $this->configured(),
            'url' => $this->baseUrl() . '/v1/login',
            'email' => self::mask($email),
            /* A password cut or padded by .env (a # or a space in it) shows here. */
            'password_length' => mb_strlen($password),
            'password_has_edge_spaces' => $password !== trim($password),
            'config_cached' => app()->configurationIsCached(),
            'token_cached' => Cache::has(self::TOKEN_KEY),
            'ok' => false,
            'status' => null,
            'message' => null,
            'token_given' => false,
            'ms' => null,
            'error' => null,
        ];

        if (! $result['configured']) {
            $result['error'] = 'CRM_API_URL, CRM_API_EMAIL or CRM_API_PASSWORD is empty';

            return $result;
        }

        $started = microtime(true);

        try {
            $response = $this->loginRequest();
        } catch (Throwable $e) {
            $result['ms'] = (int) round((microtime(true) - $started) * 1000);
            $result['error'] = mb_substr($e->getMessage(), 0, 300);

            return $result;
        }

        $message = $response->json('message');
        $token = $this->tokenOf($response);

        Log::info('CRM login check', ['status' => $response->status()]);

        return [
            ...$result,
            'ok' => $response->successful() && $token !== null,
            'status' => $response->status(),
            'message' => is_string($message) ? mb_substr($message, 0, 300) : null,
            /* Not JSON (an HTML error page): its start. */
            'body_start' => $response->json() === null ? mb_substr($response->body(), 0, 300) : null,
            'token_given' => $token !== null,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param bool $log every request and answer in the log (the sender bot
     *        asks often: only a failure is written for it)
     */
    private function get(string $path, array $query, bool $log = true): Response
    {
        if ($log) {
            Log::info('Sales turn: CRM request', [
                'url' => $this->baseUrl() . '/' . $path,
                'query' => $query,
                'token_cached' => Cache::has(self::TOKEN_KEY),
            ]);
        }

        $response = $this->request()->get($path, $query);

        if ($response->status() === 401) {
            Log::info('CRM API answered 401, logging in again', ['path' => $path]);

            Cache::forget(self::TOKEN_KEY);

            $response = $this->request()->get($path, $query);
        }

        if ($log || $response->failed()) {
            Log::info('Sales turn: CRM response', [
                'url' => (string) $response->effectiveUri(),
                'status' => $response->status(),
                'body_start' => mb_substr($response->body(), 0, 500),
            ]);
        }

        if ($response->failed()) {
            throw new RuntimeException("CRM API {$path} failed with status {$response->status()}");
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->withToken($this->token());
    }

    private function token(): string
    {
        return Cache::remember(
            self::TOKEN_KEY,
            now()->addDays(self::TOKEN_TTL_DAYS),
            fn (): string => $this->login(),
        );
    }

    private function login(): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('CRM API is not configured: CRM_API_URL, CRM_API_EMAIL, CRM_API_PASSWORD');
        }

        $response = $this->loginRequest();

        Log::info('Sales turn: CRM login', ['status' => $response->status()]);

        if ($response->failed()) {
            /* What the CRM says ("Invalid credentials"): seen in the report without a server login. */
            $said = $response->json('message');
            $said = is_string($said) && $said !== '' ? ': ' . mb_substr($said, 0, 200) : '';

            throw new RuntimeException("CRM API login failed with status {$response->status()}{$said}");
        }

        return $this->tokenOf($response)
            ?? throw new RuntimeException('CRM API login answered without a token');
    }

    private function loginRequest(): Response
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post('v1/login', [
                'email' => (string) config('services.crm.email'),
                'password' => (string) config('services.crm.password'),
            ]);
    }

    /**
     * Wherever the CRM puts it: {"token"}, {"access_token"} or the same
     * under "data".
     */
    private function tokenOf(Response $response): ?string
    {
        foreach (['token', 'access_token', 'data.token', 'data.access_token'] as $key) {
            $token = $response->json($key);

            if (is_string($token) && $token !== '') {
                return $token;
            }
        }

        return null;
    }

    /** bot@example.com -> bo***@example.com */
    private static function mask(string $email): string
    {
        if ($email === '') {
            return '';
        }

        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2) . '***' . ($domain !== '' ? '@' . $domain : '');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.crm.api_url'), '/');
    }
}
