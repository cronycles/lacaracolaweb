<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Services\Payments\GatewayCheckoutSession;
use App\Services\Payments\GatewayFinancialSnapshot;
use App\Services\Payments\GatewayPaymentSnapshot;
use App\Services\Payments\NormalizedPaymentEvent;
use App\Services\Payments\PaymentStatus;

interface PaymentGatewayInterface
{
    public function providerName(): string;

    public function isLiveMode(): bool;

    public function createCheckout(
        PaymentOffer $offer,
        PaymentAttempt $attempt,
        string $returnUrl,
    ): GatewayCheckoutSession;

    public function retrieveCheckout(PaymentAttempt $attempt): GatewayCheckoutSession;

    public function expireCheckout(PaymentAttempt $attempt): PaymentStatus;

    public function inspectAttempt(
        PaymentAttempt $attempt,
        ?string $sessionId = null,
        ?string $paymentId = null,
        bool $expireOpen = false,
    ): GatewayPaymentSnapshot;

    public function inspectFinancials(PaymentAttempt $attempt, ?string $paymentId = null): GatewayFinancialSnapshot;

    public function verifyNotification(string $payload, string $signature): NormalizedPaymentEvent;
}
