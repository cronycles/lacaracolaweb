<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\PaymentAttempt;
use App\Models\PaymentEventInbox;
use App\Models\PaymentOffer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentWebhookService
{
    public function __construct(private readonly StripePaymentGateway $gateway) {}

    public function receive(string $payload, string $signature): void
    {
        if (! in_array(config('services.stripe.mode'), ['test', 'live'], true)) {
            throw new PaymentGatewayException('Stripe mode is not configured.', false, 'configuration');
        }

        $event = $this->gateway->verifyNotification($payload, $signature);
        $provider = $this->gateway->providerName();
        $attempt = $event->attemptId === null
            ? null
            : PaymentAttempt::query()->with('offer')->whereKey($event->attemptId)->first();
        if ($attempt === null && $this->isFinancialEvent($event) && $event->paymentId !== null) {
            $attempt = PaymentAttempt::query()
                ->with('offer')
                ->where('provider', $provider)
                ->where('provider_payment_id', $event->paymentId)
                ->first();
        }
        if ($attempt === null && $this->isFinancialEvent($event)) {
            $chargeId = $event->payload['charge_id'] ?? null;
            if (is_string($chargeId) && $chargeId !== '') {
                $attempt = PaymentAttempt::query()
                    ->with('offer')
                    ->where('provider', $provider)
                    ->where('provider_snapshot->stripe_charge_id', $chargeId)
                    ->first();
            }
        }
        $normalized = [
            'status' => $event->status->value,
            'offer_id' => $event->offerId ?? $attempt?->payment_offer_id,
            'attempt_id' => $event->attemptId ?? $attempt?->id,
            'checkout_session_id' => $event->checkoutSessionId,
            'payment_id' => $event->paymentId,
            'amount_cents' => $event->amountCents,
            'currency' => $event->currency,
            'occurred_at_epoch' => $event->occurredAt?->getTimestamp(),
            'details' => $event->payload,
        ];

        try {
            DB::transaction(function () use ($provider, $event, $normalized): void {
                $attempt = ($normalized['attempt_id'] ?? null) === null
                    ? null
                    : PaymentAttempt::query()->with('offer')->whereKey($normalized['attempt_id'])->lockForUpdate()->first();
                $reason = $this->validationError($event, $attempt);

                PaymentEventInbox::query()->create([
                    'provider' => $provider,
                    'provider_event_id' => $event->providerEventId,
                    'event_type' => $event->type,
                    'payment_attempt_id' => $attempt?->id,
                    'provider_account_id' => $event->accountId,
                    'livemode' => $event->livemode,
                    'state' => $reason === null ? 'received' : 'review',
                    'normalized_payload' => $normalized,
                    'provider_created_at' => $event->occurredAt,
                    'received_at' => now(),
                    'last_error' => $reason,
                ]);

                if ($reason !== null) {
                    Log::warning('A verified payment notification requires review.', [
                        'provider' => $provider,
                        'event_id' => $event->providerEventId,
                        'reason' => $reason,
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = PaymentEventInbox::query()
                ->where('provider', $provider)
                ->where('provider_event_id', $event->providerEventId)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            if (
                $existing->event_type !== $event->type
                || $existing->provider_account_id !== $event->accountId
                || $existing->livemode !== $event->livemode
                || ! $this->samePayload($existing->normalized_payload, $normalized)
            ) {
                Log::error('A payment notification reused an event ID with different data.', [
                    'provider' => $provider,
                    'event_id' => $event->providerEventId,
                ]);
            }
        }
    }

    private function samePayload(mixed $left, mixed $right): bool
    {
        if (! is_array($left) || ! is_array($right)) {
            return $left === $right;
        }
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (! array_key_exists($key, $right) || ! $this->samePayload($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    public function validationError(NormalizedPaymentEvent $event, ?PaymentAttempt $attempt): ?string
    {
        $objectType = $event->payload['object_type'] ?? null;
        if ($this->isFinancialEvent($event)) {
            return $this->financialValidationError($event, $attempt, $objectType);
        }
        $supported = match ($event->type) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired' => $objectType === 'checkout.session',
            'payment_intent.succeeded',
            'payment_intent.payment_failed',
            'payment_intent.processing',
            'payment_intent.requires_action',
            'payment_intent.canceled' => $objectType === 'payment_intent',
            default => false,
        };

        if (! $supported) {
            return 'unsupported_event';
        }
        if ($event->status === PaymentStatus::UNKNOWN) {
            return 'unknown_status';
        }
        if ($objectType === 'checkout.session' && (
            ($event->payload['status'] ?? null) !== ($event->type === 'checkout.session.expired' ? 'expired' : 'complete')
            || ! in_array($event->payload['payment_status'] ?? null, ['paid', 'unpaid'], true)
            || ($event->type === 'checkout.session.async_payment_failed' && $event->payload['payment_status'] !== 'unpaid')
        )) {
            return 'payment_status_mismatch';
        }
        if ($objectType === 'payment_intent') {
            $expectedStatuses = match ($event->type) {
                'payment_intent.succeeded' => ['succeeded'],
                'payment_intent.payment_failed' => ['requires_payment_method', 'requires_action'],
                'payment_intent.processing' => ['processing'],
                'payment_intent.requires_action' => ['requires_action'],
                'payment_intent.canceled' => ['canceled'],
            };
            if (! in_array($event->payload['status'] ?? null, $expectedStatuses, true)) {
                return 'payment_status_mismatch';
            }
        }
        if ($attempt === null || $event->offerId === null || $attempt->payment_offer_id !== $event->offerId) {
            return 'attempt_mismatch';
        }
        if ($attempt->provider !== $this->gateway->providerName()) {
            return 'provider_mismatch';
        }
        if ($event->livemode !== $this->gateway->isLiveMode() || $event->livemode !== $attempt->livemode) {
            return 'mode_mismatch';
        }
        if ($event->accountId !== $attempt->provider_account_id) {
            return 'account_mismatch';
        }
        if (
            $event->amountCents === null
            || $event->amountCents <= 0
            || $event->amountCents !== $attempt->amount_cents
            || $event->amountCents !== $attempt->offer->amount_cents
        ) {
            return 'amount_mismatch';
        }
        if (
            $event->currency !== 'EUR'
            || $event->currency !== strtoupper($attempt->currency)
            || $event->currency !== strtoupper($attempt->offer->currency)
        ) {
            return 'currency_mismatch';
        }
        if ($event->status === PaymentStatus::SUCCEEDED) {
            if ($objectType === 'checkout.session' && (
                ($event->payload['status'] ?? null) !== 'complete'
                || ($event->payload['payment_status'] ?? null) !== 'paid'
                || $event->paymentId === null
                || $event->paymentId === ''
            )) {
                return 'payment_status_mismatch';
            }
            if ($objectType === 'payment_intent' && (
                ($event->payload['status'] ?? null) !== 'succeeded'
                || ($event->payload['amount_received'] ?? null) !== $event->amountCents
            )) {
                return 'payment_status_mismatch';
            }
        }
        if ($objectType === 'checkout.session') {
            if (
                $event->checkoutSessionId === null
                || $event->checkoutSessionId === ''
                || $event->checkoutSessionId !== $attempt->provider_checkout_session_id
                || ($attempt->provider_payment_id !== null && $event->paymentId !== $attempt->provider_payment_id)
            ) {
                return 'session_mismatch';
            }
        } elseif (
            $event->paymentId === null
            || $event->paymentId === ''
            || $event->paymentId !== $attempt->provider_payment_id
        ) {
            return 'payment_mismatch';
        }

        if ($event->status === PaymentStatus::SUCCEEDED && (
            $attempt->offer->revoked_at !== null
            || ! in_array($attempt->offer->state, [
                PaymentOffer::STATE_OPEN,
                PaymentOffer::STATE_PROCESSING,
                PaymentOffer::STATE_PAID,
            ], true)
            || ! in_array($attempt->state, [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_UNCERTAIN,
                PaymentAttempt::STATE_PAID,
            ], true)
            || (($attempt->offer->state === PaymentOffer::STATE_PAID) !== ($attempt->state === PaymentAttempt::STATE_PAID))
        )) {
            return 'state_mismatch';
        }

        return null;
    }

    public function isFinancialEvent(NormalizedPaymentEvent $event): bool
    {
        return ($event->type === 'charge.refunded' && ($event->payload['object_type'] ?? null) === 'charge')
            || (str_starts_with($event->type, 'refund.') && ($event->payload['object_type'] ?? null) === 'refund')
            || (str_starts_with($event->type, 'charge.dispute.') && ($event->payload['object_type'] ?? null) === 'dispute');
    }

    private function financialValidationError(
        NormalizedPaymentEvent $event,
        ?PaymentAttempt $attempt,
        mixed $objectType,
    ): ?string {
        $objectId = $event->payload['object_id'] ?? null;
        $eventStatus = $event->payload['status'] ?? null;
        $isChargeRefund = $event->type === 'charge.refunded';

        if (
            $attempt === null
            || ($objectType !== 'charge' && $objectType !== 'refund' && $objectType !== 'dispute')
            || ! is_string($objectId)
            || $objectId === ''
            || strlen($objectId) > 255
            || ! is_string($eventStatus)
            || $eventStatus === ''
        ) {
            return 'financial_event_mismatch';
        }
        if (
            ($event->attemptId !== null && $event->attemptId !== $attempt->id)
            || ($event->offerId !== null && $event->offerId !== $attempt->payment_offer_id)
        ) {
            return 'attempt_mismatch';
        }
        if ($attempt->provider !== $this->gateway->providerName()) {
            return 'provider_mismatch';
        }
        if ($event->livemode !== $this->gateway->isLiveMode() || $event->livemode !== $attempt->livemode) {
            return 'mode_mismatch';
        }
        if ($event->accountId !== $attempt->provider_account_id) {
            return 'account_mismatch';
        }
        if (
            $event->paymentId === null
            || $event->paymentId === ''
            || ($attempt->provider_payment_id !== null && $event->paymentId !== $attempt->provider_payment_id)
        ) {
            return 'payment_mismatch';
        }
        if (
            $event->amountCents === null
            || $event->amountCents <= 0
            || ($isChargeRefund && $event->amountCents !== $attempt->amount_cents)
            || (! $isChargeRefund && $event->amountCents > $attempt->amount_cents)
        ) {
            return 'amount_mismatch';
        }
        if (
            $event->currency !== 'EUR'
            || $event->currency !== strtoupper($attempt->currency)
            || ($attempt->offer !== null && $event->currency !== strtoupper($attempt->offer->currency))
        ) {
            return 'currency_mismatch';
        }

        return null;
    }
}
