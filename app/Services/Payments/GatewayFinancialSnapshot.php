<?php

declare(strict_types=1);

namespace App\Services\Payments;

use DateTimeImmutable;

final readonly class GatewayFinancialSnapshot
{
    /**
     * @param  list<array{
     *     id: string,
     *     status: string,
     *     amount_cents: int,
     *     currency: string,
     *     reason: ?string,
     *     occurred_at: int
     * }>  $refunds
     * @param  list<array{
     *     id: string,
     *     status: string,
     *     amount_cents: int,
     *     currency: string,
     *     reason: ?string,
     *     opened_at: int,
     *     closed_at: ?int
     * }>  $disputes
     */
    public function __construct(
        public string $provider,
        public ?string $accountId,
        public bool $livemode,
        public int $attemptId,
        public string $paymentId,
        public string $chargeId,
        public int $grossAmountCents,
        public string $currency,
        public DateTimeImmutable $paidAt,
        public ?int $feeCents,
        public ?int $netCents,
        public array $refunds,
        public array $disputes,
    ) {}
}
