<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use RuntimeException;

/** Payme's Subscribe API said no (its code and words), or could not be reached (code 0). */
final class PaymeSubscribeError extends RuntimeException
{
    public function __construct(public readonly int $paymeCode, string $message)
    {
        parent::__construct($message);
    }
}
