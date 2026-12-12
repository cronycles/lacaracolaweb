<?php

declare(strict_types=1);

namespace App\Services\Payments;

use DateTimeImmutable;

final readonly class NormalizedPaymentEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $providerEventId,
        public string $type,
        public PaymentStatus $status,
        public ?int $offerId,
        public ?int $attemptId,
        public ?string $checkoutSessionId,
        public ?string $paymentId,
        public ?int $amountCents,
        public ?string $currency,
        public bool $livemode,
        public ?string $accountId,
        public ?DateTimeImmutable $occurredAt,
        public array $payload,
    ) {}
}
