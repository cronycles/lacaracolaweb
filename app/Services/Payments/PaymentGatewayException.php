<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;
use Throwable;

class PaymentGatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $outcomeUncertain,
        public readonly string $providerCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
