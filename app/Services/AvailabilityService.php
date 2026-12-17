<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\ExternalCalendarEvent;
use Carbon\Carbon;

class AvailabilityService
{
    public function isAvailable(
        string $checkin,
        string $checkout,
        ?int $ignoreBookingId = null,
        ?int $ignoreBookingRequestId = null,
        ?int $ignoreBlockId = null,
    ): bool {
        return ! $this->hasBookingConflict($checkin, $checkout, $ignoreBookingId)
            && ! $this->hasPendingRequestConflict($checkin, $checkout, $ignoreBookingRequestId)
            && ! $this->hasManualBlockConflict($checkin, $checkout, $ignoreBlockId)
            && ! $this->hasExternalCalendarConflict($checkin, $checkout);
    }

    public function isAvailableForManualBlock(string $startDate, string $endDate, ?int $ignoreBlockId = null): bool
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            return false;
        }

        if ($end->equalTo($start)) {
            $end->addDay();
        }

        return $this->isAvailable(
            $start->toDateString(),
            $end->toDateString(),
            ignoreBlockId: $ignoreBlockId,
        );
    }

    private function hasBookingConflict(string $checkin, string $checkout, ?int $ignoreBookingId = null): bool
    {
        $query = Booking::query()
            ->whereNull('canceled_at')
            ->whereDate('checkin', '<', $checkout)
            ->whereDate('checkout', '>', $checkin);

        if ($ignoreBookingId !== null) {
            $query->whereKeyNot($ignoreBookingId);
        }

        return $query->exists();
    }

    private function hasPendingRequestConflict(string $checkin, string $checkout, ?int $ignoreBookingRequestId = null): bool
    {
        $query = AvailabilityBlock::query()
            ->whereNull('booking_id')
            ->whereNotNull('booking_request_id')
            ->whereDate('start_date', '<', $checkout)
            ->whereDate('end_date', '>', $checkin);

        if ($ignoreBookingRequestId !== null) {
            $query->where('booking_request_id', '!=', $ignoreBookingRequestId);
        }

        return $query->exists();
    }

    private function hasManualBlockConflict(string $checkin, string $checkout, ?int $ignoreBlockId = null): bool
    {
        $query = AvailabilityBlock::query()
            ->whereNull('booking_id')
            ->whereNull('booking_request_id')
            ->whereIn('reason', ['owner', 'maintenance', 'pending_payment'])
            ->whereDate('start_date', '<', $checkout)
            ->where(function ($query) use ($checkin): void {
                $query->whereDate('end_date', '>', $checkin)
                    ->orWhere(function ($query) use ($checkin): void {
                        $query->whereColumn('start_date', 'end_date')
                            ->whereDate('start_date', '=', $checkin);
                    });
            });

        if ($ignoreBlockId !== null) {
            $query->whereKeyNot($ignoreBlockId);
        }

        return $query->exists();
    }

    private function hasExternalCalendarConflict(string $checkin, string $checkout): bool
    {
        return ExternalCalendarEvent::query()
            ->whereHas('provider', fn ($query) => $query->availableForAvailability())
            ->whereDate('start_date', '<', $checkout)
            ->whereDate('end_date', '>', $checkin)
            ->get(['id', 'external_uid'])
            ->contains(fn (ExternalCalendarEvent $event): bool => ! $event->isSiteExportEcho());
    }
}
