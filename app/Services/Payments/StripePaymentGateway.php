<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use DateTimeImmutable;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Collection as StripeCollection;
use Stripe\Event;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Webhook;
use TypeError;
use UnexpectedValueException;

class StripePaymentGateway implements PaymentGatewayInterface
{
    private ?StripeClient $stripe;

    public function __construct(?StripeClient $stripe = null)
    {
        $this->stripe = $stripe;
    }

    public function providerName(): string
    {
        return 'stripe';
    }

    public function isLiveMode(): bool
    {
        return config('services.stripe.mode') === 'live';
    }

    public function createCheckout(
        PaymentOffer $offer,
        PaymentAttempt $attempt,
        string $returnUrl,
    ): GatewayCheckoutSession {
        $this->assertAuthorizedAmount($offer, $attempt);

        $guest = $offer->guest_snapshot ?? [];
        $holdMinutes = (int) ($offer->policy_snapshot['direct_hold_minutes'] ?? 30);
        $expiresAt = $offer->flow === PaymentOffer::FLOW_DIRECT
            ? now()->addMinutes($holdMinutes + 1)
            : now()->addHours(23);
        $metadata = [
            'payment_offer_id' => (string) $offer->id,
            'payment_attempt_id' => (string) $attempt->id,
        ];

        try {
            $params = [
                'ui_mode' => 'embedded',
                'mode' => 'payment',
                'redirect_on_completion' => 'if_required',
                'return_url' => $returnUrl,
                'expires_at' => $expiresAt->timestamp,
                'client_reference_id' => (string) $attempt->id,
                'locale' => $this->stripeLocale($offer->locale),
                'line_items' => [[
                    'price_data' => [
                        'currency' => strtolower($attempt->currency),
                        'unit_amount' => $attempt->amount_cents,
                        'product_data' => [
                            'name' => config('apartment.name').' — '.
                                $offer->checkin->format('d/m/Y').' – '.$offer->checkout->format('d/m/Y'),
                        ],
                    ],
                    'quantity' => 1,
                ]],
                'metadata' => $metadata,
                'payment_intent_data' => [
                    'metadata' => $metadata,
                ],
            ];
            if (is_string($guest['email'] ?? null) && $guest['email'] !== '') {
                $params['customer_email'] = $guest['email'];
            }

            $session = $this->stripe()->checkout->sessions->create($params, [
                'idempotency_key' => $attempt->provider_idempotency_key,
            ]);
        } catch (ApiConnectionException $exception) {
            throw new PaymentGatewayException(
                'Stripe checkout creation has an uncertain outcome.',
                true,
                'connection_error',
                $exception,
            );
        } catch (ApiErrorException $exception) {
            $status = $exception->getHttpStatus();

            throw new PaymentGatewayException(
                'Stripe checkout creation failed.',
                $status === null || $status >= 500,
                'api_error',
                $exception,
            );
        }

        return $this->normalizeCheckout($session);
    }

    public function retrieveCheckout(PaymentAttempt $attempt): GatewayCheckoutSession
    {
        $sessionId = $attempt->provider_checkout_session_id;

        if ($attempt->provider !== 'stripe' || $sessionId === null || $sessionId === '') {
            throw new PaymentGatewayException('The Stripe checkout session is unavailable.', false, 'missing_session');
        }

        try {
            return $this->normalizeCheckout(
                $this->stripe()->checkout->sessions->retrieve($sessionId),
            );
        } catch (ApiConnectionException $exception) {
            throw new PaymentGatewayException(
                'Stripe checkout status could not be established.',
                true,
                'connection_error',
                $exception,
            );
        } catch (ApiErrorException $exception) {
            $status = $exception->getHttpStatus();

            throw new PaymentGatewayException(
                'Stripe checkout status could not be retrieved.',
                $status === null || $status >= 500,
                'api_error',
                $exception,
            );
        }
    }

    public function expireCheckout(PaymentAttempt $attempt): PaymentStatus
    {
        $current = $this->retrieveCheckout($attempt);

        if ($current->status !== PaymentStatus::OPEN) {
            return $current->status;
        }

        try {
            $expired = $this->stripe()->checkout->sessions->expire($current->sessionId);
        } catch (ApiConnectionException $exception) {
            throw new PaymentGatewayException(
                'Stripe checkout expiration has an uncertain outcome.',
                true,
                'connection_error',
                $exception,
            );
        } catch (ApiErrorException $exception) {
            $status = $exception->getHttpStatus();

            throw new PaymentGatewayException(
                'Stripe checkout could not be expired.',
                $status === null || $status >= 500,
                'api_error',
                $exception,
            );
        }

        return $this->normalizeCheckout($expired)->status;
    }

    public function inspectAttempt(
        PaymentAttempt $attempt,
        ?string $sessionId = null,
        ?string $paymentId = null,
        bool $expireOpen = false,
    ): GatewayPaymentSnapshot {
        if (
            $attempt->provider !== 'stripe'
            || $attempt->provider_account_id !== null
            || ! in_array(config('services.stripe.mode'), ['test', 'live'], true)
        ) {
            throw new PaymentGatewayException('The Stripe account does not match this attempt.', false, 'account_mismatch');
        }

        $sessionId ??= $attempt->provider_checkout_session_id;
        $paymentId ??= $attempt->provider_payment_id;

        try {
            if ($sessionId === null && $paymentId !== null) {
                $sessions = $this->stripe()->checkout->sessions->all([
                    'payment_intent' => $paymentId,
                    'limit' => 2,
                ]);
                if (count($sessions->data) !== 1 || $sessions->has_more || ! is_string($sessions->data[0]->id ?? null)) {
                    throw new PaymentGatewayException('The Stripe checkout session could not be identified.', true, 'missing_session');
                }
                $sessionId = $sessions->data[0]->id;
            }

            if ($sessionId === null && ($attempt->provider_snapshot['checkout_creation_started'] ?? false)) {
                $sessionId = $this->findCheckoutSession($attempt);
            }

            if ($sessionId === null || $sessionId === '') {
                throw new PaymentGatewayException('The Stripe checkout session is unavailable.', true, 'missing_session');
            }

            $session = $this->stripe()->checkout->sessions->retrieve($sessionId, [
                'expand' => ['payment_intent.latest_charge'],
            ]);
            $snapshot = $this->paymentSnapshot($attempt, $session, $sessionId, $paymentId);

            if ($expireOpen && $snapshot->status === PaymentStatus::OPEN) {
                $this->stripe()->checkout->sessions->expire($sessionId);
                $session = $this->stripe()->checkout->sessions->retrieve($sessionId, [
                    'expand' => ['payment_intent.latest_charge'],
                ]);
                $snapshot = $this->paymentSnapshot($attempt, $session, $sessionId, $paymentId);
            }

            return $snapshot;
        } catch (ApiConnectionException $exception) {
            throw new PaymentGatewayException('Stripe payment reconciliation is unavailable.', true, 'connection_error', $exception);
        } catch (ApiErrorException $exception) {
            throw new PaymentGatewayException('Stripe payment reconciliation failed.', true, 'api_error', $exception);
        }
    }

    public function inspectFinancials(PaymentAttempt $attempt, ?string $paymentId = null): GatewayFinancialSnapshot
    {
        $paymentId ??= $attempt->provider_payment_id;
        if (
            $attempt->provider !== 'stripe'
            || $attempt->provider_account_id !== null
            || $paymentId === null
            || $paymentId === ''
            || ! in_array(config('services.stripe.mode'), ['test', 'live'], true)
        ) {
            throw new PaymentGatewayException('The Stripe payment is unavailable for financial reconciliation.', false, 'missing_payment');
        }

        try {
            $intent = $this->stripe()->paymentIntents->retrieve($paymentId, [
                'expand' => ['latest_charge.balance_transaction'],
            ]);
            $metadata = $intent->metadata ?? null;
            if (
                ! is_string($intent->id ?? null)
                || $intent->id !== $paymentId
                || ! $metadata instanceof StripeObject
                || $this->nullablePositiveInt($metadata->payment_offer_id ?? null) !== $attempt->payment_offer_id
                || $this->nullablePositiveInt($metadata->payment_attempt_id ?? null) !== $attempt->id
                || ($intent->status ?? null) !== 'succeeded'
                || ($intent->livemode ?? null) !== $attempt->livemode
                || ($intent->livemode ?? null) !== $this->isLiveMode()
                || ($intent->amount ?? null) !== $attempt->amount_cents
                || ($intent->amount_received ?? null) !== $attempt->amount_cents
                || ! is_string($intent->currency ?? null)
                || strtoupper($intent->currency) !== 'EUR'
                || strtoupper($intent->currency) !== strtoupper($attempt->currency)
            ) {
                throw new PaymentGatewayException('Stripe payment details do not match the payment attempt.', false, 'identity_mismatch');
            }

            $charge = $intent->latest_charge ?? null;
            if (is_string($charge) && $charge !== '') {
                $charge = $this->stripe()->charges->retrieve($charge, [
                    'expand' => ['balance_transaction'],
                ]);
            }
            if (! $charge instanceof StripeObject) {
                throw new PaymentGatewayException('The Stripe charge is not available yet.', true, 'charge_pending');
            }
            $chargePaymentId = $charge->payment_intent ?? null;
            $chargePaymentId = $chargePaymentId instanceof StripeObject
                ? ($chargePaymentId->id ?? null)
                : $chargePaymentId;
            if (
                ! is_string($charge->id ?? null)
                || $charge->id === ''
                || $chargePaymentId !== $paymentId
                || ($charge->paid ?? null) !== true
                || ($charge->captured ?? null) !== true
                || ($charge->livemode ?? null) !== $attempt->livemode
                || ($charge->amount ?? null) !== $attempt->amount_cents
                || ! is_string($charge->currency ?? null)
                || strtoupper($charge->currency) !== strtoupper($attempt->currency)
                || ! is_int($charge->created ?? null)
                || $charge->created <= 0
            ) {
                throw new PaymentGatewayException('Stripe charge details do not match the payment attempt.', false, 'identity_mismatch');
            }

            $feeCents = null;
            $netCents = null;
            $balanceTransaction = $charge->balance_transaction ?? null;
            if (is_string($balanceTransaction) && $balanceTransaction !== '') {
                $balanceTransaction = $this->stripe()->balanceTransactions->retrieve($balanceTransaction);
            }
            if ($balanceTransaction instanceof StripeObject) {
                if (
                    ($balanceTransaction->amount ?? null) !== $attempt->amount_cents
                    || ! is_string($balanceTransaction->currency ?? null)
                    || strtoupper($balanceTransaction->currency) !== strtoupper($attempt->currency)
                ) {
                    throw new PaymentGatewayException('Stripe settlement details do not match the payment attempt.', false, 'settlement_mismatch');
                }
                $feeCents = is_int($balanceTransaction->fee ?? null) ? $balanceTransaction->fee : null;
                $netCents = is_int($balanceTransaction->net ?? null) ? $balanceTransaction->net : null;
                if (
                    ($feeCents !== null && ($feeCents < 0 || $feeCents > $attempt->amount_cents))
                    || ($netCents !== null && ($netCents < 0 || $netCents > $attempt->amount_cents))
                    || ($feeCents !== null && $netCents !== null
                        && $feeCents + $netCents !== $attempt->amount_cents)
                ) {
                    throw new PaymentGatewayException('Stripe settlement totals are inconsistent.', false, 'settlement_mismatch');
                }
            }

            $refunds = [];
            foreach ($this->allFinancialObjects(
                fn (array $params): StripeCollection => $this->stripe()->refunds->all(['charge' => $charge->id] + $params),
                'refund',
            ) as $refund) {
                $refundCharge = $refund->charge ?? null;
                $refundCharge = $refundCharge instanceof StripeObject ? ($refundCharge->id ?? null) : $refundCharge;
                if (
                    ! is_string($refund->id ?? null)
                    || $refund->id === ''
                    || $refundCharge !== $charge->id
                    || ! is_int($refund->amount ?? null)
                    || $refund->amount <= 0
                    || $refund->amount > $attempt->amount_cents
                    || ! is_string($refund->currency ?? null)
                    || strtoupper($refund->currency) !== strtoupper($attempt->currency)
                    || ! is_string($refund->status ?? null)
                    || $refund->status === ''
                    || strlen($refund->status) > 32
                    || ! is_int($refund->created ?? null)
                    || $refund->created <= 0
                ) {
                    throw new PaymentGatewayException('Stripe refund details are incomplete or inconsistent.', true, 'refund_mismatch');
                }
                $refunds[] = [
                    'id' => $refund->id,
                    'status' => $refund->status,
                    'amount_cents' => $refund->amount,
                    'currency' => strtoupper($refund->currency),
                    'reason' => is_string($refund->reason ?? null) ? substr($refund->reason, 0, 100) : null,
                    'occurred_at' => $refund->created,
                ];
            }

            $disputes = [];
            foreach ($this->allFinancialObjects(
                fn (array $params): StripeCollection => $this->stripe()->disputes->all(['charge' => $charge->id] + $params),
                'dispute',
            ) as $dispute) {
                $disputeCharge = $dispute->charge ?? null;
                $disputeCharge = $disputeCharge instanceof StripeObject ? ($disputeCharge->id ?? null) : $disputeCharge;
                if (
                    ! is_string($dispute->id ?? null)
                    || $dispute->id === ''
                    || $disputeCharge !== $charge->id
                    || ! is_int($dispute->amount ?? null)
                    || $dispute->amount <= 0
                    || $dispute->amount > $attempt->amount_cents
                    || ! is_string($dispute->currency ?? null)
                    || strtoupper($dispute->currency) !== strtoupper($attempt->currency)
                    || ! is_string($dispute->status ?? null)
                    || $dispute->status === ''
                    || strlen($dispute->status) > 32
                    || ! is_int($dispute->created ?? null)
                    || $dispute->created <= 0
                ) {
                    throw new PaymentGatewayException('Stripe dispute details are incomplete or inconsistent.', true, 'dispute_mismatch');
                }
                $disputes[] = [
                    'id' => $dispute->id,
                    'status' => $dispute->status,
                    'amount_cents' => $dispute->amount,
                    'currency' => strtoupper($dispute->currency),
                    'reason' => is_string($dispute->reason ?? null) ? substr($dispute->reason, 0, 100) : null,
                    'opened_at' => $dispute->created,
                    'closed_at' => null,
                ];
            }

            return new GatewayFinancialSnapshot(
                'stripe',
                null,
                $attempt->livemode,
                $attempt->id,
                $paymentId,
                $charge->id,
                $attempt->amount_cents,
                strtoupper($attempt->currency),
                new DateTimeImmutable('@'.$charge->created),
                $feeCents,
                $netCents,
                $refunds,
                $disputes,
            );
        } catch (ApiConnectionException $exception) {
            throw new PaymentGatewayException('Stripe financial reconciliation is unavailable.', true, 'connection_error', $exception);
        } catch (ApiErrorException $exception) {
            throw new PaymentGatewayException('Stripe financial reconciliation failed.', true, 'api_error', $exception);
        }
    }

    /**
     * @param  callable(array<string, mixed>): StripeCollection  $retrieve
     * @return list<StripeObject>
     */
    private function allFinancialObjects(callable $retrieve, string $kind): array
    {
        $params = ['limit' => 100];
        $objects = [];

        for ($page = 0; $page < 20; $page++) {
            $collection = $retrieve($params);
            foreach ($collection->data as $object) {
                if (! $object instanceof StripeObject) {
                    throw new PaymentGatewayException("Stripe {$kind} history is incomplete.", true, 'history_incomplete');
                }
                $objects[] = $object;
            }
            if (! $collection->has_more) {
                return $objects;
            }

            $last = end($collection->data);
            if (! $last instanceof StripeObject || ! is_string($last->id ?? null) || $last->id === '') {
                throw new PaymentGatewayException("Stripe {$kind} history is incomplete.", true, 'history_incomplete');
            }
            $params['starting_after'] = $last->id;
        }

        throw new PaymentGatewayException("Stripe {$kind} history is incomplete.", true, 'history_incomplete');
    }

    private function findCheckoutSession(PaymentAttempt $attempt): string
    {
        if ($attempt->created_at === null) {
            throw new PaymentGatewayException('The checkout creation time is unavailable.', true, 'missing_creation_time');
        }

        $params = ['created' => ['gte' => $attempt->created_at->getTimestamp() - 60], 'limit' => 100];
        $matches = [];

        for ($page = 0; $page < 20; $page++) {
            $sessions = $this->stripe()->checkout->sessions->all($params);
            foreach ($sessions->data as $session) {
                $metadata = $session->metadata ?? null;
                if ($metadata instanceof StripeObject
                    && $this->nullablePositiveInt($metadata->payment_offer_id ?? null) === $attempt->payment_offer_id
                    && $this->nullablePositiveInt($metadata->payment_attempt_id ?? null) === $attempt->id
                    && is_string($session->id ?? null)
                    && $session->id !== '') {
                    $matches[] = $session->id;
                }
            }

            if (count($matches) > 1) {
                throw new PaymentGatewayException('Multiple Stripe sessions match the payment attempt.', true, 'multiple_sessions');
            }
            if (! $sessions->has_more) {
                return $matches[0]
                    ?? throw new PaymentGatewayException('The Stripe checkout session has not been found.', true, 'missing_session');
            }
            $data = $sessions->data;
            $last = end($data);
            if (! $last instanceof StripeObject || ! is_string($last->id ?? null) || $last->id === '') {
                throw new PaymentGatewayException('The Stripe session search is incomplete.', true, 'search_incomplete');
            }
            $params['starting_after'] = $last->id;
        }

        throw new PaymentGatewayException('The Stripe session search is incomplete.', true, 'search_incomplete');
    }

    private function paymentSnapshot(
        PaymentAttempt $attempt,
        StripeCheckoutSession $session,
        string $expectedSessionId,
        ?string $expectedPaymentId,
    ): GatewayPaymentSnapshot {
        $metadata = $session->metadata ?? null;
        $intent = $session->payment_intent ?? null;
        $paymentId = $intent instanceof StripeObject && is_string($intent->id ?? null) ? $intent->id : null;
        $amount = $session->amount_total ?? null;
        $currency = $session->currency ?? null;
        $mode = $session->livemode ?? null;

        if (
            ! is_string($session->id ?? null)
            || $session->id === ''
            || $session->id !== $expectedSessionId
            || ($expectedPaymentId !== null && $expectedPaymentId !== $paymentId)
            || ($attempt->provider_checkout_session_id !== null && $attempt->provider_checkout_session_id !== $session->id)
            || ($attempt->provider_payment_id !== null && $attempt->provider_payment_id !== $paymentId)
            || ! $metadata instanceof StripeObject
            || $this->nullablePositiveInt($metadata->payment_offer_id ?? null) !== $attempt->payment_offer_id
            || $this->nullablePositiveInt($metadata->payment_attempt_id ?? null) !== $attempt->id
            || ($session->mode ?? null) !== 'payment'
            || ! is_bool($mode)
            || $mode !== $attempt->livemode
            || $mode !== $this->isLiveMode()
            || ! is_int($amount)
            || $amount <= 0
            || $amount !== $attempt->amount_cents
            || ! is_string($currency)
            || strtoupper($currency) !== 'EUR'
            || strtoupper($currency) !== strtoupper($attempt->currency)
        ) {
            throw new PaymentGatewayException('Stripe checkout details do not match the payment attempt.', false, 'identity_mismatch');
        }

        if ($intent !== null && (! $intent instanceof StripeObject || $paymentId === null)) {
            throw new PaymentGatewayException('Stripe payment details are incomplete.', true, 'payment_not_expanded');
        }

        if ($intent instanceof StripeObject && (
            ($intent->livemode ?? null) !== $mode
            || ($intent->amount ?? null) !== $amount
            || ! is_string($intent->currency ?? null)
            || strtoupper($intent->currency) !== strtoupper($currency)
            || ! ($intent->metadata ?? null) instanceof StripeObject
            || $this->nullablePositiveInt($intent->metadata->payment_offer_id ?? null) !== $attempt->payment_offer_id
            || $this->nullablePositiveInt($intent->metadata->payment_attempt_id ?? null) !== $attempt->id
        )) {
            throw new PaymentGatewayException('Stripe payment details do not match the payment attempt.', false, 'identity_mismatch');
        }

        $status = PaymentStatus::UNKNOWN;
        $paidAt = null;
        if (($session->status ?? null) === 'open' && ($session->payment_status ?? null) === 'unpaid') {
            $status = $intent instanceof StripeObject && in_array($intent->status ?? null, [
                'processing', 'requires_action', 'requires_capture', 'succeeded',
            ], true) ? PaymentStatus::PROCESSING : PaymentStatus::OPEN;
        } elseif (($session->status ?? null) === 'complete' && ($session->payment_status ?? null) === 'paid') {
            $charge = $intent instanceof StripeObject ? ($intent->latest_charge ?? null) : null;
            if (
                $intent instanceof StripeObject
                && ($intent->status ?? null) === 'succeeded'
                && ($intent->amount_received ?? null) === $amount
                && $charge instanceof StripeObject
                && ($charge->paid ?? null) === true
                && ($charge->captured ?? null) === true
                && is_int($charge->created ?? null)
                && $charge->created > 0
            ) {
                $status = PaymentStatus::SUCCEEDED;
                $paidAt = new DateTimeImmutable('@'.$charge->created);
            }
        } elseif (
            ($session->status ?? null) === 'expired'
            && ($session->payment_status ?? null) === 'unpaid'
            && ($intent === null || ($intent->status ?? null) === 'canceled')
        ) {
            $status = PaymentStatus::EXPIRED;
        } elseif (($session->status ?? null) === 'complete' && ($session->payment_status ?? null) === 'unpaid') {
            $status = ($intent instanceof StripeObject && ($intent->status ?? null) === 'canceled')
                ? PaymentStatus::FAILED
                : PaymentStatus::PROCESSING;
        }

        return new GatewayPaymentSnapshot(
            'stripe',
            null,
            $mode,
            $attempt->payment_offer_id,
            $attempt->id,
            $session->id,
            $paymentId,
            $amount,
            strtoupper($currency),
            $status,
            is_int($session->expires_at ?? null) ? new DateTimeImmutable('@'.$session->expires_at) : null,
            $paidAt,
        );
    }

    public function verifyNotification(string $payload, string $signature): NormalizedPaymentEvent
    {
        $secret = config('services.stripe.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            throw new PaymentGatewayException('Stripe webhook verification is not configured.', false, 'configuration');
        }

        try {
            $event = Webhook::constructEvent($payload, $signature, $secret);
        } catch (SignatureVerificationException|UnexpectedValueException|TypeError $exception) {
            throw new PaymentGatewayException('The Stripe notification is invalid.', false, 'invalid_notification', $exception);
        }

        if (
            ($event->object ?? null) !== 'event'
            || ! is_string($event->id ?? null)
            || $event->id === ''
            || strlen($event->id) > 255
            || ! is_string($event->type ?? null)
            || $event->type === ''
            || strlen($event->type) > 100
            || ! is_bool($event->livemode ?? null)
            || ! is_int($event->created ?? null)
            || $event->created <= 0
            || $event->created > time() + 300
            || (isset($event->account) && (! is_string($event->account) || $event->account === '' || strlen($event->account) > 255))
            || ! (($event->data ?? null) instanceof StripeObject)
            || ! (($event->data->object ?? null) instanceof StripeObject)
        ) {
            throw new PaymentGatewayException('The Stripe notification is invalid.', false, 'invalid_notification');
        }

        return $this->normalizeEvent($event);
    }

    private function assertAuthorizedAmount(PaymentOffer $offer, PaymentAttempt $attempt): void
    {
        if (
            $attempt->provider !== 'stripe'
            || $attempt->payment_offer_id !== $offer->id
            || $attempt->amount_cents !== $offer->amount_cents
            || strtoupper($attempt->currency) !== strtoupper($offer->currency)
            || $attempt->amount_cents <= 0
            || strtoupper($attempt->currency) !== 'EUR'
            || $attempt->livemode !== $this->isLiveMode()
        ) {
            throw new PaymentGatewayException('The payment attempt does not match its authorized offer.', false, 'amount_mismatch');
        }
    }

    private function stripe(): StripeClient
    {
        if ($this->stripe !== null) {
            return $this->stripe;
        }

        $secret = config('services.stripe.secret');
        $mode = config('services.stripe.mode');
        $expectedPrefix = $mode === 'live' ? 'sk_live_' : 'sk_test_';

        if (
            ! is_string($secret)
            || ! in_array($mode, ['test', 'live'], true)
            || ! str_starts_with($secret, $expectedPrefix)
        ) {
            throw new PaymentGatewayException('Stripe API credentials are not configured.', false, 'configuration');
        }

        $this->stripe = new StripeClient([
            'api_key' => $secret,
            'max_network_retries' => 2,
        ]);

        return $this->stripe;
    }

    private function normalizeCheckout(StripeCheckoutSession $session): GatewayCheckoutSession
    {
        $expiresAt = isset($session->expires_at)
            ? new DateTimeImmutable('@'.(int) $session->expires_at)
            : null;
        $paymentId = is_string($session->payment_intent ?? null)
            ? $session->payment_intent
            : (($session->payment_intent ?? null) instanceof StripeObject
                ? $session->payment_intent->id
                : null);

        return new GatewayCheckoutSession(
            (string) $session->id,
            is_string($session->client_secret ?? null) ? $session->client_secret : null,
            $this->checkoutStatus(
                (string) ($session->status ?? ''),
                isset($session->payment_status) ? (string) $session->payment_status : null,
            ),
            $expiresAt,
            $paymentId,
        );
    }

    private function checkoutStatus(string $status, ?string $paymentStatus = null): PaymentStatus
    {
        if ($status === 'expired') {
            return PaymentStatus::EXPIRED;
        }

        if ($status === 'complete') {
            return in_array($paymentStatus, ['paid', 'no_payment_required'], true)
                ? PaymentStatus::SUCCEEDED
                : PaymentStatus::PROCESSING;
        }

        return $status === 'open' ? PaymentStatus::OPEN : PaymentStatus::UNKNOWN;
    }

    private function normalizeEvent(Event $event): NormalizedPaymentEvent
    {
        $object = $event->data->object;
        $objectType = is_string($object->object ?? null) ? $object->object : '';
        $eventType = (string) $event->type;
        $metadata = $object->metadata ?? [];
        $metadata = $metadata instanceof StripeObject ? $metadata->toArray() : (array) $metadata;
        $paymentIntent = $object->payment_intent ?? null;
        $paymentId = is_string($paymentIntent)
            ? $paymentIntent
            : ($paymentIntent instanceof StripeObject && is_string($paymentIntent->id ?? null) ? $paymentIntent->id : null);
        if ($paymentId === null && $objectType === 'payment_intent') {
            $paymentId = is_string($object->id ?? null) ? $object->id : null;
        }
        $sessionId = $objectType === 'checkout.session' && is_string($object->id ?? null) ? $object->id : null;
        $amount = $object->amount_total ?? $object->amount ?? $object->amount_received ?? null;
        $status = match ($eventType) {
            'checkout.session.async_payment_succeeded',
            'payment_intent.succeeded' => PaymentStatus::SUCCEEDED,
            'checkout.session.async_payment_failed',
            'payment_intent.payment_failed' => PaymentStatus::FAILED,
            'checkout.session.expired' => PaymentStatus::EXPIRED,
            'payment_intent.processing',
            'payment_intent.requires_action' => PaymentStatus::PROCESSING,
            'payment_intent.canceled' => PaymentStatus::CANCELLED,
            'checkout.session.completed' => $this->checkoutStatus(
                is_string($object->status ?? null) ? $object->status : '',
                is_string($object->payment_status ?? null) ? $object->payment_status : null,
            ),
            default => PaymentStatus::UNKNOWN,
        };
        $created = isset($event->created) ? new DateTimeImmutable('@'.(int) $event->created) : null;

        return new NormalizedPaymentEvent(
            (string) $event->id,
            $eventType,
            $status,
            $this->nullablePositiveInt($metadata['payment_offer_id'] ?? null),
            $this->nullablePositiveInt($metadata['payment_attempt_id'] ?? null),
            $sessionId,
            $paymentId,
            is_int($amount) ? $amount : null,
            is_string($object->currency ?? null) ? strtoupper($object->currency) : null,
            (bool) ($event->livemode ?? false),
            is_string($event->account ?? null) ? $event->account : null,
            $created,
            [
                'object_type' => $objectType,
                'object_id' => is_string($object->id ?? null) ? $object->id : null,
                'status' => is_string($object->status ?? null) ? $object->status : null,
                'payment_status' => is_string($object->payment_status ?? null) ? $object->payment_status : null,
                'amount_received' => is_int($object->amount_received ?? null) ? $object->amount_received : null,
                'amount_refunded' => is_int($object->amount_refunded ?? null) ? $object->amount_refunded : null,
                'charge_id' => is_string($object->charge ?? null)
                    ? $object->charge
                    : ($objectType === 'charge' && is_string($object->id ?? null) ? $object->id : null),
                'metadata' => array_intersect_key($metadata, array_flip(['payment_offer_id', 'payment_attempt_id'])),
            ],
        );
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $string = (string) $value;

        return ctype_digit($string) && (int) $string > 0 ? (int) $string : null;
    }

    private function stripeLocale(string $locale): string
    {
        return in_array($locale, ['it', 'en', 'fr', 'de'], true) ? $locale : 'auto';
    }
}
