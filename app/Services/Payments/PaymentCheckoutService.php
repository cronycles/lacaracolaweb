<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;

class PaymentCheckoutService
{
    public function __construct(
        private readonly PaymentOfferService $offers,
        private readonly PaymentGatewayInterface $gateway,
    ) {}

    public function offerForToken(string $token): PaymentOffer
    {
        return $this->offers->findByPublicToken($token);
    }

    public function start(string $token, string $returnUrl): GatewayCheckoutSession
    {
        $offer = $this->offerForToken($token);

        if (
            $offer->revoked_at !== null
            || ! in_array($offer->state, [PaymentOffer::STATE_OPEN, PaymentOffer::STATE_PROCESSING], true)
        ) {
            throw new PaymentCheckoutUnavailable('This payment offer is no longer available.');
        }

        if (
            $offer->flow === PaymentOffer::FLOW_DIRECT
            && ($offer->hold_expires_at === null || $offer->hold_expires_at->isPast())
            && ! $offer->attempts()
                ->whereIn('state', [PaymentAttempt::STATE_PROCESSING, PaymentAttempt::STATE_UNCERTAIN])
                ->exists()
        ) {
            throw new PaymentCheckoutUnavailable('The direct checkout hold has expired.');
        }

        for ($generation = 0; $generation < 2; $generation++) {
            $attempt = $this->offers->startAttempt($offer->id);

            if ($attempt->provider_checkout_session_id !== null) {
                try {
                    $checkout = $this->gateway->retrieveCheckout($attempt);
                } catch (PaymentGatewayException $exception) {
                    if ($exception->outcomeUncertain) {
                        $this->offers->markAttemptUncertain($attempt->id, $exception->providerCode);
                    } else {
                        $this->offers->markAttemptFailed($attempt->id, $exception->providerCode);
                    }

                    throw $exception;
                }

                if ($checkout->status === PaymentStatus::EXPIRED) {
                    $this->offers->markAttemptExpired($attempt->id);
                    if ($offer->flow === PaymentOffer::FLOW_DIRECT) {
                        throw new PaymentCheckoutUnavailable('The direct checkout session has expired.');
                    }

                    continue;
                }

                if (in_array($checkout->status, [PaymentStatus::FAILED, PaymentStatus::CANCELLED], true)) {
                    $this->offers->markAttemptFailed($attempt->id, $checkout->status->value);

                    continue;
                }

                if (in_array($checkout->status, [PaymentStatus::PROCESSING, PaymentStatus::SUCCEEDED], true)) {
                    $this->offers->markAttemptProcessing($attempt->id);
                }

                if ($checkout->status === PaymentStatus::OPEN && $attempt->state === PaymentAttempt::STATE_PROCESSING) {
                    return new GatewayCheckoutSession(
                        $checkout->sessionId,
                        null,
                        PaymentStatus::PROCESSING,
                        $checkout->expiresAt,
                        $checkout->paymentId,
                    );
                }

                if ($checkout->status === PaymentStatus::UNKNOWN || (
                    $checkout->status === PaymentStatus::OPEN
                    && (
                        $checkout->clientSecret === null
                        || $checkout->expiresAt === null
                        || $checkout->expiresAt <= now()->toDateTimeImmutable()
                        || $checkout->expiresAt > now()->addHours(24)->toDateTimeImmutable()
                    )
                )) {
                    $this->offers->markAttemptUncertain($attempt->id, 'checkout_not_ready');

                    throw new PaymentGatewayException(
                        'Stripe did not return a usable embedded checkout session.',
                        true,
                        'checkout_not_ready',
                    );
                }

                if ($checkout->status === PaymentStatus::OPEN && $attempt->state === PaymentAttempt::STATE_UNCERTAIN) {
                    $this->offers->markAttemptOpen(
                        $attempt->id,
                        $checkout->sessionId,
                        $checkout->expiresAt,
                        $checkout->paymentId,
                    );
                }

                return $checkout;
            }

            try {
                $checkout = $this->gateway->createCheckout($offer, $attempt, $returnUrl);
            } catch (PaymentGatewayException $exception) {
                if ($exception->outcomeUncertain) {
                    $this->offers->markAttemptUncertain($attempt->id, $exception->providerCode);
                } else {
                    $this->offers->markAttemptFailed($attempt->id, $exception->providerCode);
                }

                throw $exception;
            }

            if ($checkout->status === PaymentStatus::EXPIRED) {
                $this->offers->markAttemptExpired($attempt->id);
                if ($offer->flow === PaymentOffer::FLOW_DIRECT) {
                    throw new PaymentCheckoutUnavailable('The direct checkout session has expired.');
                }

                continue;
            }

            if (in_array($checkout->status, [PaymentStatus::FAILED, PaymentStatus::CANCELLED], true)) {
                $this->offers->markAttemptFailed($attempt->id, $checkout->status->value);

                continue;
            }

            if ($checkout->expiresAt === null) {
                $this->offers->markAttemptUncertain($attempt->id, 'missing_session_expiry');

                throw new PaymentGatewayException(
                    'The checkout session did not include an expiry.',
                    true,
                    'missing_session_expiry',
                );
            }

            $this->offers->markAttemptOpen(
                $attempt->id,
                $checkout->sessionId,
                $checkout->expiresAt,
                $checkout->paymentId,
            );

            if (in_array($checkout->status, [PaymentStatus::PROCESSING, PaymentStatus::SUCCEEDED], true)) {
                $this->offers->markAttemptProcessing($attempt->id);
            } elseif ($checkout->status === PaymentStatus::UNKNOWN || $checkout->clientSecret === null) {
                $this->offers->markAttemptUncertain($attempt->id, 'checkout_not_ready');
                throw new PaymentGatewayException(
                    'Stripe did not return a usable embedded checkout session.',
                    true,
                    'checkout_not_ready',
                );
            }

            return $checkout;
        }

        throw new PaymentCheckoutUnavailable('A valid checkout session could not be created.');
    }
}
