<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as AmpRequest;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The HTTP client the Anthropic SDK sends through: amphp/http-client (the
 * one MadelineProto itself runs on) behind the PSR-18 interface.
 *
 * Inside a Telegram process a call only suspends its own fiber - the
 * process goes on reading updates and running its crons while Claude
 * thinks. Outside a fiber (a CLI command, a web request) it simply waits.
 */
final class AmpPsr18Client implements ClientInterface
{
    private const BODY_LIMIT = 10 * 1024 * 1024;

    private ?HttpClient $client = null;

    public function __construct(
        private readonly float $timeout,
        private readonly float $connectTimeout,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $amp = new AmpRequest((string) $request->getUri(), $request->getMethod(), (string) $request->getBody());

        foreach ($request->getHeaders() as $name => $values) {
            if (in_array(strtolower((string) $name), ['host', 'content-length'], true)) {
                continue;
            }

            $amp->setHeader((string) $name, $values);
        }

        $amp->setTcpConnectTimeout($this->connectTimeout);
        $amp->setTlsHandshakeTimeout($this->connectTimeout);
        $amp->setTransferTimeout($this->timeout);
        $amp->setInactivityTimeout($this->timeout);
        $amp->setBodySizeLimit(self::BODY_LIMIT);

        try {
            $response = ($this->client ??= HttpClientBuilder::buildDefault())->request($amp);
            $body = $response->getBody()->buffer();
        } catch (Throwable $e) {
            throw new AmpNetworkException($request, $e);
        }

        return new Response(
            $response->getStatus(),
            $response->getHeaders(),
            $body,
            $response->getProtocolVersion(),
            $response->getReason(),
        );
    }
}
