<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\PaymentAttempt;
use App\Models\PaymentDispute;
use App\Models\PaymentEventInbox;
use App\Models\PaymentOffer;
use App\Models\PaymentRefund;
use App\Services\AvailabilityLockService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;

class PaymentFinancialSyncService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentWebhookService $webhooks,
        private readonly PaymentOfferService $offers,
        private readonly AvailabilityLockService $availabilityLock,
    ) {}

    public function synchronize(
        int $attemptId,
        ?PaymentEventInbox $inbox = null,
        ?NormalizedPaymentEvent $event = null,
    ): void {
        $attempt = PaymentAttempt::query()->with('offer')->findOrFail($attemptId);
        if ($inbox !== null && $inbox->provider !== $this->gateway->providerName()) {
            $this->recordError($attemptId, $inbox, 'provider_mismatch', true);

            return;
        }
        if ($event !== null) {
            $reason = $this->webhooks->validationError($event, $attempt);
            if ($reason !== null) {
                $this->recordError($attemptId, $inbox, $reason, true);

                return;
            }
        }

        try {
            $snapshot = $this->gateway->inspectFinancials($attempt, $event?->paymentId);
        } catch (PaymentGatewayException $exception) {
            $this->recordError(
                $attemptId,
                $inbox,
                $exception->providerCode ?? 'provider_error',
                ! $exception->uncertain,
            );

            return;
        }

        if (! $this->matches($snapshot, $attempt, $attempt->offer)) {
            $this->recordError($attemptId, $inbox, 'identity_mismatch', true);

            return;
        }
        if ($event !== null && ! $this->eventMatchesSnapshot($event, $snapshot)) {
            $this->recordError($attemptId, $inbox, 'financial_event_mismatch', true);

            return;
        }

        if ($attempt->state !== PaymentAttempt::STATE_PAID) {
            $this->offers->finalizeVerifiedPayment(
                $attempt->id,
                $snapshot->grossAmountCents,
                $snapshot->currency,
                $snapshot->paidAt,
            );
        }

        $this->availabilityLock->synchronize(function () use ($attemptId, $inbox, $snapshot): void {
            $offerId = PaymentAttempt::query()->whereKey($attemptId)->value('payment_offer_id');
            PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $lockedInbox = $inbox === null
                ? null
                : PaymentEventInbox::query()->whereKey($inbox->id)->lockForUpdate()->firstOrFail();

            if ($lockedInbox !== null && ! in_array($lockedInbox->state, ['received', 'review'], true)) {
                return;
            }

            if (
                $attempt->provider !== $snapshot->provider
                || $attempt->id !== $snapshot->attemptId
                || ($attempt->provider_payment_id !== null && $attempt->provider_payment_id !== $snapshot->paymentId)
            ) {
                $this->saveError($attempt, $lockedInbox, 'identity_mismatch', true);

                return;
            }

            foreach ($snapshot->refunds as $refund) {
                $existing = PaymentRefund::query()
                    ->where('provider', $snapshot->provider)
                    ->where('provider_refund_id', $refund['id'])
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null && $existing->payment_attempt_id !== $attempt->id) {
                    $this->saveError($attempt, $lockedInbox, 'refund_identity_mismatch', true);

                    return;
                }
            }
            foreach ($snapshot->disputes as $dispute) {
                $existing = PaymentDispute::query()
                    ->where('provider', $snapshot->provider)
                    ->where('provider_dispute_id', $dispute['id'])
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null && $existing->payment_attempt_id !== $attempt->id) {
                    $this->saveError($attempt, $lockedInbox, 'dispute_identity_mismatch', true);

                    return;
                }
            }

            $providerSnapshot = $attempt->provider_snapshot ?? [];
            unset($providerSnapshot['financial_reconciliation_error']);
            $providerSnapshot['stripe_charge_id'] = $snapshot->chargeId;
            $providerSnapshot['financial_checked_at'] = now()->toIso8601String();
            $providerSnapshot['financial_sync_attempted_at'] = now()->toIso8601String();
            $feeCents = $snapshot->feeCents ?? $attempt->fee_cents;
            $netCents = $snapshot->netCents ?? $attempt->net_cents;
            $providerSnapshot['fee_pending'] = $feeCents === null;
            $providerSnapshot['net_pending'] = $netCents === null;
            $attempt->update([
                'provider_payment_id' => $snapshot->paymentId,
                'fee_cents' => $feeCents,
                'net_cents' => $netCents,
                'last_reconciled_at' => now(),
                'provider_snapshot' => $providerSnapshot,
            ]);

            foreach ($snapshot->refunds as $refund) {
                $existing = PaymentRefund::query()
                    ->where('provider', $snapshot->provider)
                    ->where('provider_refund_id', $refund['id'])
                    ->lockForUpdate()
                    ->first();
                $data = [
                    'state' => $refund['status'],
                    'amount_cents' => $refund['amount_cents'],
                    'currency' => $refund['currency'],
                    'reason' => $refund['reason'],
                    'refunded_at' => $this->appTimestamp($refund['occurred_at']),
                    'provider_snapshot' => [
                        'charge_id' => $snapshot->chargeId,
                        'payment_id' => $snapshot->paymentId,
                    ],
                ];
                if ($existing === null) {
                    PaymentRefund::query()->create($data + [
                        'payment_attempt_id' => $attempt->id,
                        'provider' => $snapshot->provider,
                        'provider_refund_id' => $refund['id'],
                    ]);
                } else {
                    $existing->update($data);
                }
            }

            foreach ($snapshot->disputes as $dispute) {
                $existing = PaymentDispute::query()
                    ->where('provider', $snapshot->provider)
                    ->where('provider_dispute_id', $dispute['id'])
                    ->lockForUpdate()
                    ->first();
                $data = [
                    'state' => $dispute['status'],
                    'amount_cents' => $dispute['amount_cents'],
                    'currency' => $dispute['currency'],
                    'reason' => $dispute['reason'],
                    'opened_at' => $this->appTimestamp($dispute['opened_at']),
                    'closed_at' => $dispute['closed_at'] === null
                        ? $existing?->closed_at : $this->appTimestamp($dispute['closed_at']),
                    'provider_snapshot' => [
                        'charge_id' => $snapshot->chargeId,
                        'payment_id' => $snapshot->paymentId,
                    ],
                ];
                if ($existing === null) {
                    PaymentDispute::query()->create($data + [
                        'payment_attempt_id' => $attempt->id,
                        'provider' => $snapshot->provider,
                        'provider_dispute_id' => $dispute['id'],
                    ]);
                } else {
                    $existing->update($data);
                }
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

    private function matches(
        GatewayFinancialSnapshot $snapshot,
        PaymentAttempt $attempt,
        PaymentOffer $offer,
    ): bool {
        return $snapshot->provider === $attempt->provider
            && $snapshot->provider === $this->gateway->providerName()
            && $snapshot->accountId === $attempt->provider_account_id
            && $snapshot->livemode === $attempt->livemode
            && $snapshot->livemode === $this->gateway->isLiveMode()
            && $snapshot->attemptId === $attempt->id
            && $snapshot->paymentId !== ''
            && ($attempt->provider_payment_id === null || $snapshot->paymentId === $attempt->provider_payment_id)
            && $snapshot->chargeId !== ''
            && $snapshot->grossAmountCents > 0
            && $snapshot->grossAmountCents === $attempt->amount_cents
            && $snapshot->grossAmountCents === $offer->amount_cents
            && $snapshot->currency === 'EUR'
            && $snapshot->currency === strtoupper($attempt->currency)
            && $snapshot->currency === strtoupper($offer->currency)
            && ($snapshot->feeCents === null
                || ($snapshot->feeCents >= 0 && $snapshot->feeCents <= $snapshot->grossAmountCents))
            && ($snapshot->netCents === null
                || ($snapshot->netCents >= 0 && $snapshot->netCents <= $snapshot->grossAmountCents))
            && ($snapshot->feeCents === null || $snapshot->netCents === null
                || $snapshot->feeCents + $snapshot->netCents === $snapshot->grossAmountCents);
    }

    private function eventMatchesSnapshot(
        NormalizedPaymentEvent $event,
        GatewayFinancialSnapshot $snapshot,
    ): bool {
        $objectId = $event->payload['object_id'] ?? null;
        $objectType = $event->payload['object_type'] ?? null;
        if ($event->type === 'charge.refunded') {
            return $objectType === 'charge'
                && $objectId === $snapshot->chargeId
                && $event->amountCents === $snapshot->grossAmountCents;
        }
        if (str_starts_with($event->type, 'refund.')) {
            foreach ($snapshot->refunds as $refund) {
                if (
                    $refund['id'] === $objectId
                    && $refund['amount_cents'] === $event->amountCents
                    && $refund['currency'] === $event->currency
                ) {
                    return true;
                }
            }

            return false;
        }
        if (str_starts_with($event->type, 'charge.dispute.')) {
            foreach ($snapshot->disputes as $dispute) {
                if (
                    $dispute['id'] === $objectId
                    && $dispute['amount_cents'] === $event->amountCents
                    && $dispute['currency'] === $event->currency
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function appTimestamp(?int $timestamp): ?DateTimeImmutable
    {
        return $timestamp === null
            ? null
            : (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone((string) config('app.timezone')));
    }

    private function recordError(int $attemptId, ?PaymentEventInbox $inbox, string $reason, bool $review): void
    {
        $this->availabilityLock->synchronize(function () use ($attemptId, $inbox, $reason, $review): void {
            $offerId = PaymentAttempt::query()->whereKey($attemptId)->value('payment_offer_id');
            PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $lockedInbox = $inbox === null
                ? null
                : PaymentEventInbox::query()->whereKey($inbox->id)->lockForUpdate()->firstOrFail();

            $this->saveError($attempt, $lockedInbox, $reason, $review);
        });
    }

    private function saveError(
        PaymentAttempt $attempt,
        ?PaymentEventInbox $inbox,
        string $reason,
        bool $review,
    ): void {
        if ($inbox !== null && in_array($inbox->state, ['received', 'review'], true)) {
            $inbox->update([
                'state' => $review ? 'review' : 'received',
                'processing_attempts' => min(65535, $inbox->processing_attempts + 1),
                'last_error' => $reason,
            ]);
        }
        $inboxNeedsReview = $inbox !== null && in_array($inbox->state, ['received', 'review'], true);
        $providerSnapshot = $attempt->provider_snapshot ?? [];
        $providerSnapshot['financial_sync_attempted_at'] = now()->toIso8601String();
        if (! $inboxNeedsReview) {
            $providerSnapshot['financial_reconciliation_error'] = [
                'code' => $reason,
                'at' => now()->toIso8601String(),
            ];
        } else {
            unset($providerSnapshot['financial_reconciliation_error']);
        }
        $attempt->update([
            'last_reconciled_at' => now(),
            'provider_snapshot' => $providerSnapshot,
        ]);
        Log::warning('Stripe financial reconciliation requires attention.', [
            'attempt_id' => $attempt->id,
            'event_id' => $inbox?->provider_event_id,
            'reason' => $reason,
        ]);
    }
}
