<?php

declare(strict_types=1);

namespace Tests\Fakes\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Services\Payments\GatewayCheckoutSession;
use App\Services\Payments\GatewayFinancialSnapshot;
use App\Services\Payments\GatewayPaymentSnapshot;
use App\Services\Payments\NormalizedPaymentEvent;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentStatus;
use Closure;

class FakePaymentGateway implements PaymentGatewayInterface
{
    public string $provider = 'fake';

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

    public ?PaymentGatewayException $nextRetrieveException = null;

    public int $retrievalCalls = 0;

    /** @var list<int> */
    public array $expired = [];

    /** @var array<int, PaymentStatus> */
    public array $expireOverrides = [];

    public ?PaymentGatewayException $nextExpireException = null;

    /** @var Closure(PaymentAttempt): void|null */
    public ?Closure $duringExpire = null;

    /** @var array<int, GatewayPaymentSnapshot> */
    public array $snapshots = [];

    public ?PaymentGatewayException $nextInspectException = null;

    /** @var array<int, GatewayFinancialSnapshot> */
    public array $financialSnapshots = [];

    public ?PaymentGatewayException $nextFinancialInspectException = null;

    public function providerName(): string
    {
        return $this->provider;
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

        if ($this->nextRetrieveException !== null) {
            $exception = $this->nextRetrieveException;
            $this->nextRetrieveException = null;

            throw $exception;
        }

        return $this->retrievalOverrides[$attempt->id]
            ?? $this->sessions[$attempt->id]
            ?? throw new PaymentGatewayException('Fake session not found.', false, 'missing_session');
    }

    public function expireCheckout(PaymentAttempt $attempt): PaymentStatus
    {
        $this->expired[] = $attempt->id;

        if ($this->nextExpireException !== null) {
            $exception = $this->nextExpireException;
            $this->nextExpireException = null;

            throw $exception;
        }

        if ($this->duringExpire !== null) {
            $callback = $this->duringExpire;
            $this->duringExpire = null;
            $callback($attempt);
        }

        return $this->expireOverrides[$attempt->id] ?? PaymentStatus::EXPIRED;
    }

    public function inspectAttempt(
        PaymentAttempt $attempt,
        ?string $sessionId = null,
        ?string $paymentId = null,
        bool $expireOpen = false,
    ): GatewayPaymentSnapshot {
        if ($this->nextInspectException !== null) {
            $exception = $this->nextInspectException;
            $this->nextInspectException = null;

            throw $exception;
        }

        return $this->snapshots[$attempt->id]
            ?? throw new PaymentGatewayException('Fake payment not found.', true, 'missing_session');
    }

    public function inspectFinancials(PaymentAttempt $attempt, ?string $paymentId = null): GatewayFinancialSnapshot
    {
        if ($this->nextFinancialInspectException !== null) {
            $exception = $this->nextFinancialInspectException;
            $this->nextFinancialInspectException = null;

            throw $exception;
        }

        return $this->financialSnapshots[$attempt->id] ?? new GatewayFinancialSnapshot(
            $attempt->provider,
            $attempt->provider_account_id,
            $attempt->livemode,
            $attempt->id,
            $paymentId ?? $attempt->provider_payment_id ?? 'pi_fake_'.$attempt->id,
            'ch_fake_'.$attempt->id,
            $attempt->amount_cents,
            $attempt->currency,
            now()->subMinute()->toDateTimeImmutable(),
            null,
            null,
            [],
            [],
        );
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
