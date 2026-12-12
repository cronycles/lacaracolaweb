<?php

declare(strict_types=1);

namespace App\Services\Payments;

use DateTimeImmutable;

final readonly class GatewayPaymentSnapshot
{
    public function __construct(
        public string $provider,
        public ?string $accountId,
        public bool $livemode,
        public int $offerId,
        public int $attemptId,
        public string $sessionId,
        public ?string $paymentId,
        public int $amountCents,
        public string $currency,
        public PaymentStatus $status,
        public ?DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $paidAt,
    ) {}
}
