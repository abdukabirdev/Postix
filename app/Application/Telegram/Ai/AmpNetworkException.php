<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * A request that never got an answer: no connection, a timeout. The SDK
 * takes it as a connection error (PSR-18).
 */
final class AmpNetworkException extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        Throwable $previous,
    ) {
        parent::__construct($previous::class . ': ' . $previous->getMessage(), 0, $previous);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
