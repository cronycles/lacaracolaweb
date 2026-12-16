<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentEventInbox;
use App\Models\PaymentOffer;
use App\Services\AvailabilityLockService;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

class PaymentReconciliationService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentWebhookService $webhooks,
        private readonly PaymentFinancialSyncService $financials,
        private readonly PaymentOfferService $offers,
        private readonly AvailabilityLockService $availabilityLock,
    ) {}

    public function reconcile(): void
    {
        $handled = [];

        PaymentEventInbox::query()
            ->whereNotNull('payment_attempt_id')
            ->where(function ($query): void {
                $query->where('state', 'received')
                    ->orWhere(function ($query): void {
                        $query->where('state', 'review')
                            ->whereIn('last_error', ['session_mismatch', 'payment_mismatch', 'state_mismatch']);
                    });
            })
            ->orderBy('id')
            ->chunkById(100, function ($events) use (&$handled): void {
                foreach ($events as $inbox) {
                    $handled[$inbox->payment_attempt_id] = true;
                    $this->reconcileAttempt($inbox->payment_attempt_id, $inbox);
                }
            });

        PaymentAttempt::query()
            ->where(function ($query): void {
                $query->whereIn('state', [
                    PaymentAttempt::STATE_CREATED,
                    PaymentAttempt::STATE_OPEN,
                    PaymentAttempt::STATE_PROCESSING,
                    PaymentAttempt::STATE_UNCERTAIN,
                ])->orWhere(function ($query): void {
                    $query->where('state', PaymentAttempt::STATE_PAID)
                        ->where(function ($query): void {
                            $query->whereNull('provider_snapshot->financial_sync_attempted_at')
                                ->orWhere('provider_snapshot->financial_sync_attempted_at', '<', now()->subDay()->toIso8601String());
                        });
                })->orWhere(function ($query): void {
                    $query->whereIn('state', [
                        PaymentAttempt::STATE_FAILED,
                        PaymentAttempt::STATE_CANCELLED,
                        PaymentAttempt::STATE_EXPIRED,
                    ])->whereNotNull('provider_checkout_session_id')
                        ->where(function ($query): void {
                            $query->whereNull('last_reconciled_at')
                                ->orWhere('last_reconciled_at', '<', now()->subDay());
                        });
                });
            })
            ->orderBy('id')
            ->chunkById(100, function ($attempts) use ($handled): void {
                foreach ($attempts as $attempt) {
                    if (! isset($handled[$attempt->id])) {
                        $this->reconcileAttempt($attempt->id);
                    }
                }
            });

        PaymentOffer::query()
            ->where('flow', PaymentOffer::FLOW_DIRECT)
            ->whereIn('state', [PaymentOffer::STATE_OPEN, PaymentOffer::STATE_PROCESSING])
            ->where('hold_expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($offers): void {
                foreach ($offers as $offer) {
                    $this->offers->releaseExpiredDirectHold($offer->id, false);
                }
            });
    }

    private function reconcileAttempt(int $attemptId, ?PaymentEventInbox $inbox = null): void
    {
        $attempt = PaymentAttempt::query()->with('offer')->findOrFail($attemptId);
        $event = $inbox === null ? null : $this->eventFromInbox($inbox);

        if ($inbox !== null && $inbox->provider !== $this->gateway->providerName()) {
            $this->recordError($attemptId, $inbox, 'identity_mismatch');

            return;
        }

        if ($inbox !== null && $event === null) {
            $this->recordError($attemptId, $inbox, 'invalid_stored_event');

            return;
        }

        if ($event !== null && $this->webhooks->isFinancialEvent($event)) {
            $this->financials->synchronize($attemptId, $inbox, $event);

            return;
        }
        if ($event === null && $attempt->state === PaymentAttempt::STATE_PAID) {
            $this->financials->synchronize($attemptId);

            return;
        }

        if ($event !== null) {
            $reason = $this->webhooks->validationError($event, $attempt);
            $recoverable = ($reason === 'session_mismatch' && $attempt->provider_checkout_session_id === null)
                || ($reason === 'payment_mismatch' && $attempt->provider_payment_id === null)
                || ($reason === 'state_mismatch' && $event->status === PaymentStatus::SUCCEEDED);
            if ($reason !== null && ! $recoverable) {
                $this->recordError($attemptId, $inbox, 'identity_mismatch');

                return;
            }
        }

        try {
            $snapshot = $this->gateway->inspectAttempt(
                $attempt,
                $attempt->provider_checkout_session_id ?? $event?->checkoutSessionId,
                $attempt->provider_payment_id ?? $event?->paymentId,
                $attempt->offer->flow === PaymentOffer::FLOW_DIRECT
                    && $attempt->offer->hold_expires_at !== null
                    && $attempt->offer->hold_expires_at->isPast(),
            );
        } catch (PaymentGatewayException $exception) {
            $this->recordError($attemptId, $inbox, $exception->providerCode ?? 'provider_error');

            return;
        }

        $this->availabilityLock->synchronize(function () use ($attemptId, $inbox, $event, $snapshot): void {
            $offerId = PaymentAttempt::query()->whereKey($attemptId)->value('payment_offer_id');
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $attempt->setRelation('offer', $offer);
            $lockedInbox = $inbox === null
                ? null
                : PaymentEventInbox::query()->whereKey($inbox->id)->lockForUpdate()->firstOrFail();

            if ($lockedInbox !== null && ! in_array($lockedInbox->state, ['received', 'review'], true)) {
                return;
            }

            if (! $this->matches($snapshot, $offer, $attempt)) {
                $this->saveError($attempt, $lockedInbox, 'identity_mismatch');

                return;
            }

            $providerSnapshot = $attempt->provider_snapshot ?? [];
            unset($providerSnapshot['reconciliation_error']);
            $attempt->update([
                'provider_checkout_session_id' => $snapshot->sessionId,
                'provider_payment_id' => $snapshot->paymentId,
                'checkout_expires_at' => $snapshot->expiresAt ?? $attempt->checkout_expires_at,
                'last_reconciled_at' => now(),
                'provider_snapshot' => $providerSnapshot,
            ]);

            if ($event !== null) {
                $reason = $this->webhooks->validationError($event, $attempt);
                if ($reason !== null && ! ($reason === 'state_mismatch' && $event->status === PaymentStatus::SUCCEEDED)) {
                    $this->saveError($attempt, $lockedInbox, 'identity_mismatch');

                    return;
                }
                if ($event->status === PaymentStatus::SUCCEEDED && $snapshot->status !== PaymentStatus::SUCCEEDED) {
                    $this->saveError($attempt, $lockedInbox, 'unresolved_provider_state');

                    return;
                }
            }

            $active = in_array($attempt->state, [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_UNCERTAIN,
            ], true);
            $offerActive = $offer->revoked_at === null
                && in_array($offer->state, [PaymentOffer::STATE_OPEN, PaymentOffer::STATE_PROCESSING], true);

            if ($snapshot->status === PaymentStatus::SUCCEEDED && $snapshot->paidAt !== null) {
                $this->offers->finalizeVerifiedPayment($attempt->id, $snapshot->amountCents, $snapshot->currency, $snapshot->paidAt);
                $offer->refresh();
                if ($offer->state === PaymentOffer::STATE_CONFLICT) {
                    $this->saveError($attempt, $lockedInbox, 'payment_conflict');

                    return;
                }
            } elseif ($snapshot->status === PaymentStatus::OPEN && $active && $offerActive) {
                if ($offer->flow === PaymentOffer::FLOW_DIRECT && $snapshot->expiresAt !== null
                    && ($offer->hold_expires_at === null || $offer->hold_expires_at->lt($snapshot->expiresAt))) {
                    $offer->update(['hold_expires_at' => $snapshot->expiresAt]);
                }
                if ($attempt->state !== PaymentAttempt::STATE_PROCESSING) {
                    $attempt->update(['state' => PaymentAttempt::STATE_OPEN, 'failure_code' => null]);
                    $offer->update(['state' => PaymentOffer::STATE_OPEN]);
                }
            } elseif ($snapshot->status === PaymentStatus::PROCESSING && $active && $offerActive) {
                $this->offers->markAttemptProcessing($attempt->id);
            } elseif (in_array($snapshot->status, [PaymentStatus::EXPIRED, PaymentStatus::FAILED], true) && $active) {
                if (PaymentEventInbox::query()
                    ->where('payment_attempt_id', $attempt->id)
                    ->whereIn('state', ['received', 'review'])
                    ->where('normalized_payload->status', PaymentStatus::SUCCEEDED->value)
                    ->exists()) {
                    $this->saveError($attempt, $lockedInbox, 'unresolved_provider_state');

                    return;
                }
                $attempt->update([
                    'state' => $snapshot->status === PaymentStatus::EXPIRED
                        ? PaymentAttempt::STATE_EXPIRED : PaymentAttempt::STATE_FAILED,
                    'failed_at' => $snapshot->status === PaymentStatus::FAILED ? now() : $attempt->failed_at,
                ]);
                if ($offer->state === PaymentOffer::STATE_PROCESSING && ! $offer->attempts()->whereIn('state', [
                    PaymentAttempt::STATE_CREATED,
                    PaymentAttempt::STATE_OPEN,
                    PaymentAttempt::STATE_PROCESSING,
                    PaymentAttempt::STATE_UNCERTAIN,
                ])->exists()) {
                    $offer->update(['state' => PaymentOffer::STATE_OPEN]);
                }
            } elseif ($snapshot->status === PaymentStatus::UNKNOWN
                || ($snapshot->status === PaymentStatus::OPEN && (! $active || ! $offerActive))
                || ($snapshot->status === PaymentStatus::PROCESSING && (! $active || ! $offerActive))) {
                $this->saveError($attempt, $lockedInbox, 'unresolved_provider_state');

                return;
            }

            if ($lockedInbox !== null) {
                $lockedInbox->update([
                    'state' => 'processed',
                    'processed_at' => now(),
                    'processing_attempts' => min(65535, $lockedInbox->processing_attempts + 1),
                    'last_error' => null,
                ]);
            }
        });
    }

    private function matches(GatewayPaymentSnapshot $snapshot, PaymentOffer $offer, PaymentAttempt $attempt): bool
    {
        return $snapshot->provider === $attempt->provider
            && $snapshot->provider === $this->gateway->providerName()
            && $snapshot->accountId === $attempt->provider_account_id
            && $snapshot->livemode === $attempt->livemode
            && $snapshot->livemode === $this->gateway->isLiveMode()
            && $snapshot->offerId === $offer->id
            && $snapshot->attemptId === $attempt->id
            && $attempt->payment_offer_id === $offer->id
            && $snapshot->amountCents > 0
            && $snapshot->amountCents === $attempt->amount_cents
            && $snapshot->amountCents === $offer->amount_cents
            && $snapshot->currency === 'EUR'
            && $snapshot->currency === strtoupper($attempt->currency)
            && $snapshot->currency === strtoupper($offer->currency)
            && $snapshot->sessionId !== ''
            && ($snapshot->status !== PaymentStatus::SUCCEEDED
                || ($snapshot->paymentId !== null && $snapshot->paymentId !== '' && $snapshot->paidAt !== null))
            && ($attempt->provider_checkout_session_id === null || $snapshot->sessionId === $attempt->provider_checkout_session_id)
            && ($attempt->provider_payment_id === null || $snapshot->paymentId === $attempt->provider_payment_id);
    }

    private function eventFromInbox(PaymentEventInbox $inbox): ?NormalizedPaymentEvent
    {
        $payload = $inbox->normalized_payload;
        $status = is_string($payload['status'] ?? null) ? PaymentStatus::tryFrom($payload['status']) : null;
        if ($status === null || ! is_array($payload['details'] ?? null)
            || ! is_int($payload['offer_id'] ?? null)
            || ! is_int($payload['attempt_id'] ?? null)
            || ! is_int($payload['amount_cents'] ?? null)
            || ! is_string($payload['currency'] ?? null)
            || ! is_int($payload['occurred_at_epoch'] ?? null)) {
            return null;
        }

        return new NormalizedPaymentEvent(
            $inbox->provider_event_id,
            $inbox->event_type,
            $status,
            $payload['offer_id'],
            $payload['attempt_id'],
            is_string($payload['checkout_session_id'] ?? null) ? $payload['checkout_session_id'] : null,
            is_string($payload['payment_id'] ?? null) ? $payload['payment_id'] : null,
            $payload['amount_cents'],
            $payload['currency'],
            $inbox->livemode,
            $inbox->provider_account_id,
            new DateTimeImmutable('@'.$payload['occurred_at_epoch']),
            $payload['details'],
        );
    }

    private function recordError(int $attemptId, ?PaymentEventInbox $inbox, string $reason): void
    {
        $this->availabilityLock->synchronize(function () use ($attemptId, $inbox, $reason): void {
            $offerId = PaymentAttempt::query()->whereKey($attemptId)->value('payment_offer_id');
            PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $lockedInbox = $inbox === null
                ? null
                : PaymentEventInbox::query()->whereKey($inbox->id)->lockForUpdate()->firstOrFail();
            $this->saveError($attempt, $lockedInbox, $reason);
        });
    }

    private function saveError(PaymentAttempt $attempt, ?PaymentEventInbox $inbox, string $reason): void
    {
        $inboxNeedsReview = $inbox !== null && in_array($inbox->state, ['received', 'review'], true);
        $providerSnapshot = $attempt->provider_snapshot ?? [];
        if (! $inboxNeedsReview) {
            $providerSnapshot['reconciliation_error'] = [
                'code' => $reason,
                'at' => now()->toIso8601String(),
            ];
        } else {
            unset($providerSnapshot['reconciliation_error']);
        }
        $attempt->update([
            'last_reconciled_at' => now(),
            'provider_snapshot' => $providerSnapshot,
        ]);
        if ($inboxNeedsReview) {
            $inbox->update([
                'state' => in_array($reason, ['identity_mismatch', 'payment_conflict', 'invalid_stored_event'], true)
                    ? 'review' : 'received',
                'processing_attempts' => min(65535, $inbox->processing_attempts + 1),
                'last_error' => $reason,
            ]);
        }
        Log::warning('Payment reconciliation requires attention.', [
            'attempt_id' => $attempt->id,
            'event_id' => $inbox?->provider_event_id,
            'reason' => $reason,
        ]);
    }
}
