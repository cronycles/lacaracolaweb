<?php

declare(strict_types=1);

namespace Tests\Fakes\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Services\Payments\GatewayCheckoutSession;
use App\Services\Payments\NormalizedPaymentEvent;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentStatus;

class FakePaymentGateway implements PaymentGatewayInterface
{
    /**
     * @var list<array{
     *     flow: string,
     *     offer_id: int,
     *     attempt_id: int,
     *     amount_cents: int,
     *     currency: string,
     *     idempotency_key: string,
     *     return_url: string
     * }>
     */
    public array $created = [];

    /** @var array<int, GatewayCheckoutSession> */
    public array $sessions = [];

    /** @var array<int, GatewayCheckoutSession> */
    public array $retrievalOverrides = [];

    public ?PaymentGatewayException $nextCreateException = null;

    public int $retrievalCalls = 0;

    public function providerName(): string
    {
        return 'fake';
    }

    public function isLiveMode(): bool
    {
        return false;
    }

    public function createCheckout(
        PaymentOffer $offer,
        PaymentAttempt $attempt,
        string $returnUrl,
    ): GatewayCheckoutSession {
        $this->created[] = [
            'flow' => $offer->flow,
            'offer_id' => $offer->id,
            'attempt_id' => $attempt->id,
            'amount_cents' => $attempt->amount_cents,
            'currency' => $attempt->currency,
            'idempotency_key' => $attempt->provider_idempotency_key,
            'return_url' => $returnUrl,
        ];

        if ($this->nextCreateException !== null) {
            $exception = $this->nextCreateException;
            $this->nextCreateException = null;

            throw $exception;
        }

        $expiresAt = $offer->flow === PaymentOffer::FLOW_DIRECT
            ? now()->addMinutes((int) ($offer->policy_snapshot['direct_hold_minutes'] ?? 30) + 1)
            : now()->addHours(23);
        $session = new GatewayCheckoutSession(
            'cs_fake_'.$attempt->id,
            'cs_secret_fake_'.$attempt->id,
            PaymentStatus::OPEN,
            $expiresAt->toDateTimeImmutable(),
        );
        $this->sessions[$attempt->id] = $session;

        return $session;
    }

    public function retrieveCheckout(PaymentAttempt $attempt): GatewayCheckoutSession
    {
        $this->retrievalCalls++;

        return $this->retrievalOverrides[$attempt->id]
            ?? $this->sessions[$attempt->id]
            ?? throw new PaymentGatewayException('Fake session not found.', false, 'missing_session');
    }

    public function expireCheckout(PaymentAttempt $attempt): PaymentStatus
    {
        return PaymentStatus::EXPIRED;
    }

    public function verifyNotification(string $payload, string $signature): NormalizedPaymentEvent
    {
        return new NormalizedPaymentEvent(
            'evt_fake',
            'checkout.session.completed',
            PaymentStatus::SUCCEEDED,
            null,
            null,
            null,
            null,
            null,
            null,
            false,
            null,
            now()->toDateTimeImmutable(),
            [],
        );
    }
}
