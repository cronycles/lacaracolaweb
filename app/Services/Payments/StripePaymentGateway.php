<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use DateTimeImmutable;
use Stripe\Checkout\Session as StripeCheckoutSession;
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
