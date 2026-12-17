<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\ExternalCalendarEvent;
use App\Models\ExternalCalendarProvider;
use App\Models\PaymentAttempt;
use App\Models\PaymentConflict;
use App\Models\PaymentOffer;
use Illuminate\Database\Eloquent\Collection;

class ExternalCalendarConflictService
{
    public function recordForOffer(PaymentOffer $offer, PaymentAttempt $attempt): bool
    {
        $events = ExternalCalendarEvent::query()
            ->whereHas('provider', fn ($query) => $query->availableForAvailability())
            ->whereDate('start_date', '<', $offer->checkout->toDateString())
            ->whereDate('end_date', '>', $offer->checkin->toDateString())
            ->get();

        $hasConflict = false;
        foreach ($events as $event) {
            if ($event->isSiteExportEcho()) {
                continue;
            }

            $this->recordConflict($offer, $attempt, $event);
            $hasConflict = true;
        }

        return $hasConflict;
    }

    /**
     * @param  iterable<ExternalCalendarEvent>  $events
     */
    public function recordForProviderEvents(ExternalCalendarProvider $provider, iterable $events): void
    {
        if (! $provider->enabled) {
            return;
        }

        foreach ($events as $event) {
            if ($event->isSiteExportEcho()) {
                continue;
            }

            foreach ($this->overlappingOffers($event) as $offer) {
                $attempt = $offer->attempts()->latest('id')->first();
                $this->recordConflict($offer, $attempt, $event);
            }
        }
    }

    /** @return Collection<int, PaymentOffer> */
    private function overlappingOffers(ExternalCalendarEvent $event): Collection
    {
        return PaymentOffer::query()
            ->whereDate('checkin', '<', $event->end_date->toDateString())
            ->whereDate('checkout', '>', $event->start_date->toDateString())
            ->where(function ($query): void {
                $query->whereIn('state', [
                    PaymentOffer::STATE_OPEN,
                    PaymentOffer::STATE_PROCESSING,
                    PaymentOffer::STATE_CONFLICT,
                ])->orWhere(function ($query): void {
                    $query->where('state', PaymentOffer::STATE_PAID)
                        ->whereHas('booking', fn ($booking) => $booking->whereNull('canceled_at'));
                });
            })
            ->where(function ($query): void {
                $query->whereNull('booking_id')
                    ->orWhereHas('booking', fn ($booking) => $booking->whereNull('canceled_at'));
            })
            ->get();
    }

    private function recordConflict(
        PaymentOffer $offer,
        ?PaymentAttempt $attempt,
        ExternalCalendarEvent $event,
    ): PaymentConflict {
        $bookingIdentity = match (true) {
            $offer->booking_id !== null => 'booking:'.$offer->booking_id,
            $offer->availability_block_id !== null => 'block:'.$offer->availability_block_id,
            default => 'offer:'.$offer->id,
        };
        $startDate = $event->start_date->toDateString();
        $endDate = $event->end_date->toDateString();
        $conflictKey = hash('sha256', implode("\0", [
            (string) $event->external_calendar_provider_id,
            $event->external_uid,
            $bookingIdentity,
            $startDate,
            $endDate,
        ]));

        $conflict = PaymentConflict::query()->firstOrCreate(
            ['conflict_key' => $conflictKey],
            [
                'payment_offer_id' => $offer->id,
                'payment_attempt_id' => $attempt?->id,
                'booking_id' => $offer->booking_id,
                'external_calendar_provider_id' => $event->external_calendar_provider_id,
                'external_calendar_event_id' => $event->id,
                'state' => PaymentConflict::STATE_OPEN,
                'external_event_uid' => $event->external_uid,
                'external_start_date' => $startDate,
                'external_end_date' => $endDate,
                'detected_at' => now(),
            ],
        );

        if (
            ! $conflict->wasRecentlyCreated
            && $conflict->state === PaymentConflict::STATE_OPEN
            && $conflict->external_calendar_event_id !== $event->id
        ) {
            $conflict->update(['external_calendar_event_id' => $event->id]);
        }

        return $conflict;
    }
}
