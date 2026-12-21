<?php

declare(strict_types=1);

namespace App\Application\Telegram\Support;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A plain Bot API call for a bot whose token is not in the config (the
 * join-request bot, set in the panel). Throws BotApiError on anything but
 * {ok: true}.
 */
final class BotApi
{
    /** Told of every call that went through: fn (string $method, array $params, mixed $result). */
    private ?\Closure $observer = null;

    /**
     * One curl handler for every call of this process: its connection to
     * api.telegram.org stays open and is used again (keep-alive), as the
     * Telegram Bot SDK's one Guzzle client does, instead of a new TCP and
     * TLS connection for each message. Prod 12-11: hundreds of new
     * connections a minute (copies deleted) and the server started to
     * refuse them ("cURL error 7 ... Connection refused after 0 ms").
     */
    private static ?CurlHandler $handler = null;

    /** Calls that found api.telegram.org out of reach, and calls that went (BotOwedReplies compares them around a piece of work). */
    private static int $unreachable = 0;

    private static int $delivered = 0;

    public static function unreachable(): int
    {
        return self::$unreachable;
    }

    public static function delivered(): int
    {
        return self::$delivered;
    }

    public function __construct(private readonly string $token) {}

    private static function http(): PendingRequest
    {
        return Http::setHandler(self::$handler ??= new CurlHandler());
    }

    /** The same bot, with every successful call told to $observer (it must never break a call). */
    public function observed(\Closure $observer): self
    {
        $api = clone $this;
        $api->observer = $observer;

        return $api;
    }

    /** The same bot, with no one told. */
    public function plain(): self
    {
        $api = clone $this;
        $api->observer = null;

        return $api;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function call(string $method, array $params = [], int $timeout = 15): mixed
    {
        try {
            $response = self::http()->timeout($timeout)
                ->connectTimeout(10)
                ->asJson()
                ->post("https://api.telegram.org/bot{$this->token}/{$method}", $params);
        } catch (ConnectionException $e) {
            self::$unreachable++;

            throw new BotApiError('NETWORK: ' . mb_substr($e->getMessage(), 0, 200), 0, true);
        }

        $result = $this->result($response, $method, $params);
        self::$delivered++;

        return $result;
    }

    /**
     * A call with a file from the disk (sendPhoto, sendDocument ...): the
     * file goes as $field, the arrays among $params as JSON.
     *
     * @param array<string, mixed> $params
     */
    public function upload(string $method, array $params, string $field, string $path, string $name, int $timeout = 120): mixed
    {
        $fields = [];

        foreach ($params as $key => $value) {
            if ($value !== null) {
                $fields[$key] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
            }
        }

        $stream = fopen($path, 'r');

        try {
            $response = self::http()->timeout($timeout)
                ->connectTimeout(10)
                ->attach($field, $stream, $name)
                ->post("https://api.telegram.org/bot{$this->token}/{$method}", $fields);
        } catch (ConnectionException $e) {
            self::$unreachable++;

            throw new BotApiError('NETWORK: ' . mb_substr($e->getMessage(), 0, 200), 0, true);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $result = $this->result($response, $method, $params);
        self::$delivered++;

        return $result;
    }

    /**
     * A file the bot received or sent, saved to $target (Telegram gives a
     * bot files up to 20 MB). A file_id of another bot is refused.
     */
    public function download(string $fileId, string $target, int $timeout = 60): void
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $path = is_array($file) ? ($file['file_path'] ?? null) : null;

        if (! is_string($path) || $path === '') {
            throw new BotApiError('no file_path', 400);
        }

        try {
            $response = self::http()->timeout($timeout)->connectTimeout(10)->sink($target)->get("https://api.telegram.org/file/bot{$this->token}/{$path}");
        } catch (ConnectionException $e) {
            @unlink($target);

            throw new BotApiError('NETWORK: ' . mb_substr($e->getMessage(), 0, 200), 0, true);
        }

        if (! $response->successful()) {
            @unlink($target);

            throw new BotApiError('HTTP ' . $response->status(), $response->status());
        }
    }

    /**
     * Telegram's answer: the result (the observer told), or the error.
     *
     * @param array<string, mixed> $params
     */
    private function result(Response $response, string $method, array $params): mixed
    {
        $json = $response->json();

        if (is_array($json) && ($json['ok'] ?? false) === true) {
            $result = $json['result'] ?? null;

            if ($this->observer !== null) {
                try {
                    ($this->observer)($method, $params, $result);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $result;
        }

        $code = is_array($json) ? (int) ($json['error_code'] ?? $response->status()) : $response->status();
        $description = is_array($json) ? (string) ($json['description'] ?? '') : '';

        throw new BotApiError(
            $description !== '' ? $description : 'HTTP ' . $response->status(),
            $code,
            $code === 429 || $code >= 500 || $code === 0,
            is_array($json) ? (int) ($json['parameters']['retry_after'] ?? 0) : 0,
            is_array($json) && isset($json['parameters']['migrate_to_chat_id']) ? (int) $json['parameters']['migrate_to_chat_id'] : null,
        );
    }
}
