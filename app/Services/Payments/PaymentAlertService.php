<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Mail\BookingPaymentReceivedMail;
use App\Mail\PaymentOperationsAlertMail;
use App\Mail\StripeBookingHostKeeperMail;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentConflict;
use App\Models\PaymentDispute;
use App\Models\PaymentEventInbox;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PaymentAlertService
{
    public function __construct(
        private readonly PaymentPolicySettings $policySettings,
        private readonly TelegramService $telegram,
    ) {}

    public function run(): void
    {
        $thresholdMinutes = $this->policySettings->current()['processing_alert_minutes'];
        $cutoff = now()->subMinutes($thresholdMinutes);

        $this->recoverStuckDeliveries();
        $this->discoverProcessingAttempts($cutoff, $thresholdMinutes);
        $this->discoverConflictedOffers();
        $this->discoverExternalCalendarConflicts();
        $this->discoverInboxIssues($cutoff);
        $this->discoverAttemptErrors();
        $this->discoverFailedRefunds();
        $this->discoverOpenDisputes();
        $this->deliverDueNotifications();
    }

    private function discoverProcessingAttempts(Carbon $cutoff, int $thresholdMinutes): void
    {
        PaymentAttempt::query()
            ->with('offer.booking')
            ->whereIn('state', [PaymentAttempt::STATE_PROCESSING, PaymentAttempt::STATE_UNCERTAIN])
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $attempts) use ($cutoff, $thresholdMinutes): void {
                foreach ($attempts as $attempt) {
                    $offer = $attempt->offer;
                    $cancellationRisk = $offer?->revoked_at !== null
                        && (bool) ($offer->cancellation_snapshot['risk_remains'] ?? false);
                    $processingAt = $attempt->processing_at ?? $attempt->created_at;

                    if (
                        $attempt->state !== PaymentAttempt::STATE_UNCERTAIN
                        && ! $cancellationRisk
                        && ($processingAt === null || $processingAt->gt($cutoff))
                    ) {
                        continue;
                    }

                    if ($cancellationRisk) {
                        $type = 'cancelled_payment_at_risk';
                        $title = 'Pagamento ancora incerto dopo la cancellazione';
                        $details = 'La prenotazione è stata cancellata mentre il pagamento potrebbe ancora concludersi. Verificare lo stato e gestire manualmente un eventuale incasso.';
                    } elseif ($attempt->state === PaymentAttempt::STATE_UNCERTAIN) {
                        $type = 'uncertain_payment';
                        $title = 'Esito del pagamento da verificare';
                        $details = 'Il provider non ha confermato un esito definitivo. Verificare il pagamento prima di intervenire sulla prenotazione.';
                    } else {
                        $type = 'stale_payment_processing';
                        $title = 'Pagamento in elaborazione oltre la soglia';
                        $details = 'Il pagamento risulta ancora in elaborazione da oltre '.$thresholdMinutes.' minuti.';
                    }

                    $this->queueAlert(
                        $type,
                        'attempt',
                        $attempt->id,
                        $title,
                        $details,
                        $offer,
                        $attempt,
                        $offer?->booking,
                    );
                }
            });
    }

    private function discoverConflictedOffers(): void
    {
        PaymentOffer::query()
            ->with(['booking', 'attempts.refunds'])
            ->where('state', PaymentOffer::STATE_CONFLICT)
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $offers): void {
                foreach ($offers as $offer) {
                    $paidAttempts = $offer->attempts->where('state', PaymentAttempt::STATE_PAID);
                    $bookingWasCancelled = $offer->booking?->canceled_at !== null;

                    if ($bookingWasCancelled && $paidAttempts->isNotEmpty()) {
                        $unrefundedPayment = $paidAttempts->first(function (PaymentAttempt $attempt): bool {
                            $refundedCents = $attempt->refunds
                                ->where('state', 'succeeded')
                                ->sum('amount_cents');

                            return $refundedCents < $attempt->amount_cents;
                        });

                        if ($unrefundedPayment === null) {
                            continue;
                        }

                        $this->queueAlert(
                            'late_payment_manual_refund',
                            'offer',
                            $offer->id,
                            'Pagamento tardivo su prenotazione cancellata',
                            'È stato rilevato un pagamento dopo la cancellazione. Verificare il provider e gestire manualmente il rimborso, se dovuto.',
                            $offer,
                            $unrefundedPayment,
                            $offer->booking,
                        );

                        continue;
                    }

                    if ($this->hasExternalCalendarConflict($offer)) {
                        continue;
                    }

                    $this->queueAlert(
                        'payment_conflict',
                        'offer',
                        $offer->id,
                        'Conflitto sul pagamento o sulla disponibilità',
                        'Il pagamento non è stato associato automaticamente a una prenotazione. Verificare il caso prima di confermare o rimborsare.',
                        $offer,
                        $offer->attempts->sortByDesc('id')->first(),
                        $offer->booking,
                    );
                }
            });
    }

    private function discoverExternalCalendarConflicts(): void
    {
        PaymentConflict::query()
            ->with(['offer', 'attempt', 'booking', 'provider'])
            ->whereNotNull('external_event_uid')
            ->where('state', PaymentConflict::STATE_OPEN)
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $conflicts): void {
                foreach ($conflicts as $conflict) {
                    $provider = $conflict->provider?->key ?? 'Calendario rimosso';
                    $startDate = $conflict->external_start_date->format('d/m/Y');
                    $endDate = $conflict->external_end_date->format('d/m/Y');
                    $details = 'Calendario: '.$provider.'. Evento: '.$conflict->external_event_uid
                        .' dal '.$startDate.' al '.$endDate.' (checkout escluso). '
                        .'Verificare e gestire manualmente l’eventuale sovrapposizione; nessuna prenotazione o rimborso viene modificato automaticamente.';

                    $this->queueAlert(
                        'external_calendar_conflict',
                        'conflict',
                        $conflict->id,
                        'Conflitto tra calendario esterno e prenotazione Stripe',
                        $details,
                        $conflict->offer,
                        $conflict->attempt,
                        $conflict->booking,
                    );
                }
            });
    }

    private function discoverInboxIssues(Carbon $cutoff): void
    {
        PaymentEventInbox::query()
            ->with('attempt.offer.booking')
            ->whereIn('state', ['received', 'review'])
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $events) use ($cutoff): void {
                foreach ($events as $event) {
                    $requiresReview = $event->state === 'review';
                    $isStalled = $event->received_at !== null && $event->received_at->lte($cutoff);
                    if (! $requiresReview && $event->last_error === null && ! $isStalled) {
                        continue;
                    }

                    $attempt = $event->attempt;
                    $offer = $attempt?->offer;
                    if (
                        $event->last_error === 'payment_conflict'
                        && $offer !== null
                        && $this->hasExternalCalendarConflict($offer)
                    ) {
                        continue;
                    }

                    $type = $requiresReview ? 'payment_event_review' : 'payment_reconciliation_error';
                    $title = $requiresReview
                        ? 'Evento di pagamento richiede revisione'
                        : 'Riconciliazione del pagamento bloccata';
                    $details = $requiresReview
                        ? 'Un evento del provider è stato messo in revisione manuale.'
                        : 'Un evento di pagamento non è stato riconciliato entro la soglia configurata.';
                    if ($event->last_error !== null) {
                        $details .= ' Codice: '.$event->last_error.'.';
                    }

                    $this->queueAlert(
                        $type,
                        'event',
                        $event->id,
                        $title,
                        $details,
                        $offer,
                        $attempt,
                        $offer?->booking,
                    );
                }
            });
    }

    private function hasExternalCalendarConflict(PaymentOffer $offer): bool
    {
        return PaymentConflict::query()
            ->where('payment_offer_id', $offer->id)
            ->whereNotNull('external_event_uid')
            ->exists();
    }

    private function discoverAttemptErrors(): void
    {
        PaymentAttempt::query()
            ->with('offer.booking')
            ->where(function ($query): void {
                $query->whereNotNull('provider_snapshot->reconciliation_error')
                    ->orWhereNotNull('provider_snapshot->financial_reconciliation_error');
            })
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $attempts): void {
                foreach ($attempts as $attempt) {
                    $snapshot = $attempt->provider_snapshot ?? [];
                    $offer = $attempt->offer;

                    foreach ([
                        'reconciliation_error' => [
                            'payment_reconciliation_error',
                            'Errore nella riconciliazione del pagamento',
                        ],
                        'financial_reconciliation_error' => [
                            'payment_financial_sync_error',
                            'Errore nella sincronizzazione finanziaria',
                        ],
                    ] as $key => [$type, $title]) {
                        $error = $snapshot[$key] ?? null;
                        if (! is_array($error) || ! is_string($error['code'] ?? null)) {
                            continue;
                        }

                        $this->queueAlert(
                            $type,
                            'attempt',
                            $attempt->id,
                            $title,
                            'La sincronizzazione con il provider ha richiesto un intervento. Codice: '.$error['code'].'.',
                            $offer,
                            $attempt,
                            $offer?->booking,
                        );
                    }
                }
            });
    }

    private function discoverFailedRefunds(): void
    {
        PaymentRefund::query()
            ->with('attempt.offer.booking')
            ->where('state', 'failed')
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $refunds): void {
                foreach ($refunds as $refund) {
                    $attempt = $refund->attempt;
                    $offer = $attempt?->offer;
                    $this->queueAlert(
                        'failed_refund',
                        'refund',
                        $refund->id,
                        'Rimborso non riuscito',
                        'Il provider segnala un rimborso non riuscito. Verificare il rimborso e i movimenti finanziari.',
                        $offer,
                        $attempt,
                        $offer?->booking,
                    );
                }
            });
    }

    private function discoverOpenDisputes(): void
    {
        PaymentDispute::query()
            ->with('attempt.offer.booking')
            ->whereIn('state', ['needs_response', 'warning_needs_response', 'under_review', 'warning_under_review'])
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $disputes): void {
                foreach ($disputes as $dispute) {
                    $attempt = $dispute->attempt;
                    $offer = $attempt?->offer;
                    $this->queueAlert(
                        'open_payment_dispute',
                        'dispute',
                        $dispute->id,
                        'Contestazione di pagamento aperta',
                        'È richiesta una verifica della contestazione nel provider e il rispetto delle relative scadenze.',
                        $offer,
                        $attempt,
                        $offer?->booking,
                    );
                }
            });
    }

    private function queueAlert(
        string $type,
        string $sourceType,
        int $sourceId,
        string $title,
        string $details,
        ?PaymentOffer $offer,
        ?PaymentAttempt $attempt,
        ?Booking $booking,
    ): void {
        $bookingId = $booking?->id ?? $offer?->booking_id;
        $url = $sourceType === 'conflict'
            ? route('admin.payment-alerts.index').'#external-calendar-conflicts'
            : ($bookingId !== null
                ? route('admin.bookings.show', $bookingId)
                : route('admin.payment-alerts.index'));
        $message = $title."\n".$details."\nRiferimento: ".$sourceType.' #'.$sourceId."\nApri: ".$url;
        $payload = [
            'subject' => 'Azione richiesta: pagamenti Stripe',
            'message' => $message,
        ];

        $ownerEmail = User::paymentOwner()?->email;
        $this->queueNotification(
            $type,
            $sourceType,
            $sourceId,
            'email',
            $ownerEmail,
            $payload,
            $offer?->id,
            $attempt?->id,
            $bookingId,
        );

        if (! filled(config('services.telegram.token'))) {
            return;
        }

        User::query()
            ->whereNotNull('telegram_chat_id')
            ->where('telegram_notifications_enabled', true)
            ->orderBy('id')
            ->pluck('telegram_chat_id')
            ->each(function (int|string $chatId) use (
                $type,
                $sourceType,
                $sourceId,
                $message,
                $offer,
                $attempt,
                $bookingId,
            ): void {
                $this->queueNotification(
                    $type,
                    $sourceType,
                    $sourceId,
                    'telegram',
                    (string) $chatId,
                    ['message' => $message],
                    $offer?->id,
                    $attempt?->id,
                    $bookingId,
                );
            });
    }

    private function queueNotification(
        string $type,
        string $sourceType,
        int $sourceId,
        string $channel,
        ?string $recipient,
        array $payload,
        ?int $offerId,
        ?int $attemptId,
        ?int $bookingId,
    ): void {
        $recipientKey = $recipient ?? 'missing-recipient';
        $idempotencyKey = 'payment-alert:'.hash(
            'sha256',
            implode(':', [$type, $sourceType, (string) $sourceId, $channel, $recipientKey]),
        );

        PaymentNotificationOutbox::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'payment_offer_id' => $offerId,
                'payment_attempt_id' => $attemptId,
                'booking_id' => $bookingId,
                'notification_type' => $type,
                'channel' => $channel,
                'recipient' => $recipient,
                'state' => 'pending',
                'payload' => $payload,
                'available_at' => now(),
            ],
        );
    }

    private function recoverStuckDeliveries(): void
    {
        PaymentNotificationOutbox::query()
            ->where('state', 'processing')
            ->where('processing_at', '<=', now()->subMinutes(10))
            ->update([
                'state' => 'failed',
                'processing_at' => null,
                'available_at' => now(),
                'last_error' => 'delivery_interrupted',
            ]);
    }

    private function deliverDueNotifications(): void
    {
        $ids = PaymentNotificationOutbox::query()
            ->whereIn('state', ['pending', 'failed'])
            ->where(function ($query): void {
                $query->whereNull('available_at')->orWhere('available_at', '<=', now());
            })
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        foreach ($ids as $id) {
            $notification = DB::transaction(function () use ($id): ?PaymentNotificationOutbox {
                $notification = PaymentNotificationOutbox::query()->lockForUpdate()->find($id);
                if (
                    $notification === null
                    || ! in_array($notification->state, ['pending', 'failed'], true)
                    || ($notification->available_at !== null && $notification->available_at->isFuture())
                ) {
                    return null;
                }

                $notification->update([
                    'state' => 'processing',
                    'processing_at' => now(),
                    'delivery_attempts' => min(65535, $notification->delivery_attempts + 1),
                ]);

                return $notification->fresh();
            });

            if ($notification !== null) {
                $this->deliver($notification);
            }
        }
    }

    private function deliver(PaymentNotificationOutbox $notification): void
    {
        $payload = $notification->payload ?? [];

        if ($notification->channel === 'email') {
            $recipient = $notification->recipient;
            if (! is_string($recipient) || trim($recipient) === '') {
                $recipient = match ($notification->notification_type) {
                    'stripe_guest_confirmation' => $notification->booking?->person?->email,
                    'stripe_owner_notice' => User::paymentOwner()?->email,
                    'stripe_host_keeper_summary' => null,
                    default => User::paymentOwner()?->email,
                };
            }

            if (! is_string($recipient) || trim($recipient) === '') {
                $this->markFailed($notification, 'email_recipient_not_configured');

                return;
            }
            $recipient = trim($recipient);

            if (! is_string($notification->recipient) || trim($notification->recipient) === '') {
                $notification->update(['recipient' => $recipient]);
            }

            try {
                if ($notification->notification_type === 'stripe_guest_confirmation') {
                    $notification->loadMissing(['booking.person', 'offer', 'attempt']);
                    if ($notification->booking === null || $notification->offer === null || $notification->attempt === null) {
                        $this->markFailed($notification, 'payment_confirmation_context_missing');

                        return;
                    }

                    Mail::to($recipient)
                        ->locale($this->notificationLocale($payload))
                        ->send(new BookingPaymentReceivedMail(
                            $notification->booking,
                            $notification->offer,
                            $notification->attempt,
                        ));
                } elseif ($notification->notification_type === 'stripe_host_keeper_summary') {
                    $notification->loadMissing(['booking.person']);
                    if ($notification->booking === null) {
                        $this->markFailed($notification, 'host_keeper_booking_missing');

                        return;
                    }

                    Mail::to($recipient)
                        ->locale($this->notificationLocale($payload))
                        ->send(new StripeBookingHostKeeperMail($notification->booking));
                } else {
                    Mail::to($recipient)->send(new PaymentOperationsAlertMail(
                        (string) ($payload['subject'] ?? 'Azione richiesta: pagamenti Stripe'),
                        (string) ($payload['message'] ?? 'È necessaria una verifica dei pagamenti.'),
                    ));
                }
            } catch (TransportExceptionInterface $exception) {
                Log::warning('Payment notification email delivery failed.', [
                    'outbox_id' => $notification->id,
                    'exception' => $exception::class,
                ]);
                $this->markFailed($notification, 'email_delivery_failed');

                return;
            }

            $this->markSent($notification);

            return;
        }

        if ($notification->channel === 'telegram') {
            if (! filled(config('services.telegram.token'))) {
                $this->markFailed($notification, 'telegram_not_configured');

                return;
            }

            if (! $this->telegram->sendMessage(
                (string) $notification->recipient,
                (string) ($payload['message'] ?? ''),
            )) {
                $this->markFailed($notification, 'telegram_delivery_failed');

                return;
            }

            $this->markSent($notification);

            return;
        }

        $this->markFailed($notification, 'unsupported_notification_channel');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function notificationLocale(array $payload): string
    {
        $locale = $payload['locale'] ?? 'it';

        return is_string($locale) && in_array($locale, ['it', 'en', 'fr', 'de'], true)
            ? $locale
            : 'it';
    }

    private function markSent(PaymentNotificationOutbox $notification): void
    {
        DB::transaction(function () use ($notification): void {
            $sentAt = now();
            $updated = PaymentNotificationOutbox::query()
                ->whereKey($notification->id)
                ->where('state', 'processing')
                ->update([
                    'state' => 'sent',
                    'processing_at' => null,
                    'sent_at' => $sentAt,
                    'last_error' => null,
                ]);

            if ($updated === 1 && $notification->notification_type === 'stripe_guest_confirmation' && $notification->booking_id !== null) {
                Booking::query()
                    ->whereKey($notification->booking_id)
                    ->update(['payment_received_sent_at' => $sentAt]);
            }
        });
    }

    private function markFailed(PaymentNotificationOutbox $notification, string $reason): void
    {
        $delayMinutes = min(60, 2 ** min($notification->delivery_attempts, 6));
        PaymentNotificationOutbox::query()
            ->whereKey($notification->id)
            ->where('state', 'processing')
            ->update([
                'state' => 'failed',
                'processing_at' => null,
                'available_at' => now()->addMinutes($delayMinutes),
                'last_error' => $reason,
            ]);

        Log::warning('Payment notification delivery failed.', [
            'outbox_id' => $notification->id,
            'channel' => $notification->channel,
            'reason' => $reason,
        ]);
    }
}
