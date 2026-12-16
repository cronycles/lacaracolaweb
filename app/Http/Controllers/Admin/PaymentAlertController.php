<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Models\PaymentDispute;
use App\Models\PaymentEventInbox;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\PaymentRefund;
use App\Services\Payments\PaymentPolicySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PaymentAlertController extends Controller
{
    public function index(PaymentPolicySettings $policySettings): View
    {
        $threshold = $policySettings->current()['processing_alert_minutes'];
        $cutoff = now()->subMinutes($threshold);
        $processingAttempts = PaymentAttempt::query()
            ->with('offer.booking')
            ->whereIn('state', [PaymentAttempt::STATE_PROCESSING, PaymentAttempt::STATE_UNCERTAIN])
            ->orderByDesc('id')
            ->get()
            ->filter(function (PaymentAttempt $attempt) use ($cutoff): bool {
                $offer = $attempt->offer;
                $cancellationRisk = $offer?->revoked_at !== null
                    && (bool) ($offer->cancellation_snapshot['risk_remains'] ?? false);
                $processingAt = $attempt->processing_at ?? $attempt->created_at;

                return $attempt->state === PaymentAttempt::STATE_UNCERTAIN
                    || $cancellationRisk
                    || ($processingAt !== null && $processingAt->lte($cutoff));
            })
            ->values();

        return view('admin.payment-alerts.index', [
            'processingAttempts' => $processingAttempts,
            'conflictedOffers' => PaymentOffer::query()
                ->with(['booking', 'attempts.refunds'])
                ->where('state', PaymentOffer::STATE_CONFLICT)
                ->latest('updated_at')
                ->get()
                ->filter(fn (PaymentOffer $offer): bool => $this->requiresConflictReview($offer))
                ->take(100)
                ->values(),
            'inboxIssues' => PaymentEventInbox::query()
                ->with('attempt.offer.booking')
                ->whereIn('state', ['received', 'review'])
                ->where(function ($query) use ($cutoff): void {
                    $query->where('state', 'review')
                        ->orWhereNotNull('last_error')
                        ->orWhere('received_at', '<=', $cutoff);
                })
                ->latest('received_at')
                ->limit(100)
                ->get(),
            'reconciliationErrors' => PaymentAttempt::query()
                ->with('offer.booking')
                ->where(function ($query): void {
                    $query->whereNotNull('provider_snapshot->reconciliation_error')
                        ->orWhereNotNull('provider_snapshot->financial_reconciliation_error');
                })
                ->latest('updated_at')
                ->limit(100)
                ->get(),
            'failedRefunds' => PaymentRefund::query()
                ->with('attempt.offer.booking')
                ->where('state', 'failed')
                ->latest('updated_at')
                ->limit(100)
                ->get(),
            'openDisputes' => PaymentDispute::query()
                ->with('attempt.offer.booking')
                ->whereIn('state', ['needs_response', 'warning_needs_response', 'under_review', 'warning_under_review'])
                ->latest('opened_at')
                ->limit(100)
                ->get(),
            'failedNotifications' => PaymentNotificationOutbox::query()
                ->with(['booking', 'offer', 'attempt'])
                ->where(function ($query): void {
                    $query->where('state', 'failed')
                        ->orWhere(function ($query): void {
                            $query->where('state', 'processing')
                                ->where('processing_at', '<=', now()->subMinutes(10));
                        });
                })
                ->latest('updated_at')
                ->paginate(25),
            'processingThreshold' => $threshold,
        ]);
    }

    public function retry(PaymentNotificationOutbox $notification): RedirectResponse
    {
        $retried = DB::transaction(function () use ($notification): bool {
            $lockedNotification = PaymentNotificationOutbox::query()
                ->whereKey($notification->id)
                ->lockForUpdate()
                ->first();

            if ($lockedNotification === null || $lockedNotification->state !== 'failed') {
                return false;
            }

            $lockedNotification->update([
                'state' => 'pending',
                'available_at' => now(),
                'processing_at' => null,
                'last_error' => null,
            ]);

            return true;
        });

        if (! $retried) {
            return back()->with('error', 'Questa notifica non è più in stato di errore e non può essere ritentata.');
        }

        return back()->with('success', 'Nuovo tentativo di consegna pianificato.');
    }

    private function requiresConflictReview(PaymentOffer $offer): bool
    {
        $paidAttempts = $offer->attempts->where('state', PaymentAttempt::STATE_PAID);
        if ($offer->booking?->canceled_at === null || $paidAttempts->isEmpty()) {
            return true;
        }

        return $paidAttempts->contains(function (PaymentAttempt $attempt): bool {
            $refundedCents = $attempt->refunds
                ->where('state', 'succeeded')
                ->sum('amount_cents');

            return $refundedCents < $attempt->amount_cents;
        });
    }
}
