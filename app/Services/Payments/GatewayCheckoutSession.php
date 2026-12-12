<?php

declare(strict_types=1);

namespace App\Services\Payments;

use DateTimeImmutable;

final readonly class GatewayCheckoutSession
{
    public function __construct(
        public string $sessionId,
        public ?string $clientSecret,
        public PaymentStatus $status,
        public ?DateTimeImmutable $expiresAt,
        public ?string $paymentId = null,
    ) {}
}
