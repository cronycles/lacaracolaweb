<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\BookingRequestDeclinedMail;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Services\AvailabilityLockService;
use App\Services\AvailabilityService;
use App\Services\BookingCreationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class BookingRequestController extends Controller
{
    /** List pending requests (not declined, not yet converted), oldest first, with a person-match preview. */
    public function index(BookingCreationService $creationService): View
    {
        $requests = BookingRequest::pending()
            ->orderBy('created_at')
            ->get();

        $matches = $requests->mapWithKeys(function (BookingRequest $request) use ($creationService) {
            return [$request->id => $creationService->previewMatch($this->personData($request))];
        });

        return view('admin.booking-requests.index', [
            'requests' => $requests,
            'matches' => $matches,
        ]);
    }

    /** Confirm a pending request: find/create the guest, create the linked booking, redirect to edit it. */
    public function confirm(
        BookingRequest $bookingRequest,
        BookingCreationService $creationService,
        AvailabilityService $availabilityService,
        AvailabilityLockService $availabilityLockService,
    ): RedirectResponse {
        $booking = $availabilityLockService->synchronize(function () use (
            $bookingRequest,
            $creationService,
            $availabilityService,
        ): ?Booking {
            $request = BookingRequest::query()
                ->whereKey($bookingRequest->id)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->declined_at || $request->booking()->withTrashed()->exists()) {
                return null;
            }

            if (! $availabilityService->isAvailable(
                $request->checkin->toDateString(),
                $request->checkout->toDateString(),
                ignoreBookingRequestId: $request->id,
            )) {
                return null;
            }

            $person = $creationService->findOrCreatePerson($this->personData($request));

            $booking = Booking::create([
                'person_id' => $person->id,
                'booking_request_id' => $request->id,
                'checkin' => $request->checkin,
                'checkout' => $request->checkout,
                'adults' => $request->adults,
                'children' => $request->children,
                'babies' => $request->babies,
                'pets' => $request->pets,
                'source' => 'direct',
                'locale' => $request->locale,
                'notes' => $request->message,
                // Pre-fill the financial fields with the price quoted to the guest
                // on the public form, so the owner just has to verify/adjust it.
                'income_amount' => $request->estimated_total_amount,
                'cleaning_amount' => $request->estimated_cleaning_amount,
                'linen_amount' => $request->estimated_linen_amount,
                'parking_amount' => $request->estimated_parking_amount,
                'income_includes_cleaning' => true,
                'income_includes_linen' => true,
                'income_tax' => true,
                'cleaning_tax' => true,
                'linen_tax' => true,
            ]);

            $block = AvailabilityBlock::where('booking_request_id', $request->id)->first();
            if ($block) {
                $block->update([
                    'reason' => 'booked',
                    'booking_id' => $booking->id,
                    'booking_request_id' => null,
                ]);
            } else {
                AvailabilityBlock::create([
                    'start_date' => $request->checkin,
                    'end_date' => $request->checkout,
                    'reason' => 'booked',
                    'booking_id' => $booking->id,
                ]);
            }

            return $booking;
        });

        if ($booking === null) {
            return redirect()
                ->route('admin.booking-requests.index')
                ->with('error', 'Richiesta già gestita o periodo non più disponibile.');
        }

        return redirect()
            ->route('admin.bookings.edit', $booking)
            ->with('success', 'Richiesta confermata: completa i dati economici della prenotazione.');
    }

    /** Decline a pending request: keeps the row (legal consent proof), removes it from the queue, notifies the guest. */
    public function decline(BookingRequest $bookingRequest, AvailabilityLockService $availabilityLockService): RedirectResponse
    {
        $declined = $availabilityLockService->synchronize(function () use ($bookingRequest): bool {
            $request = BookingRequest::query()
                ->whereKey($bookingRequest->id)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->declined_at || $request->booking()->withTrashed()->exists()) {
                return false;
            }

            AvailabilityBlock::where('booking_request_id', $request->id)->delete();
            $request->update(['declined_at' => now()]);

            return true;
        });

        if (! $declined) {
            return redirect()
                ->route('admin.booking-requests.index')
                ->with('error', 'La richiesta è già stata gestita.');
        }

        try {
            Mail::to($bookingRequest->email)
                ->locale($bookingRequest->locale ?? 'it')
                ->send(new BookingRequestDeclinedMail($bookingRequest));
        } catch (\Throwable $e) {
            Log::error('BookingRequestDeclinedMail failed to send', [
                'error' => $e->getMessage(),
                'booking_request_id' => $bookingRequest->id,
                'email' => $bookingRequest->email,
            ]);
        }

        return redirect()
            ->route('admin.booking-requests.index')
            ->with('success', 'Richiesta rifiutata: abbiamo avvisato l\'ospite via email.');
    }

    /** Permanently delete a request row (no email, no trace) — for cleanup/testing or requests the owner wants gone entirely. */
    public function destroy(BookingRequest $bookingRequest, AvailabilityLockService $availabilityLockService): RedirectResponse
    {
        $deleted = $availabilityLockService->synchronize(function () use ($bookingRequest): bool {
            $request = BookingRequest::query()
                ->whereKey($bookingRequest->id)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->booking()->withTrashed()->exists()) {
                return false;
            }

            AvailabilityBlock::where('booking_request_id', $request->id)->delete();
            $request->delete();

            return true;
        });

        if (! $deleted) {
            return redirect()
                ->route('admin.booking-requests.index')
                ->with('error', 'La richiesta è già stata gestita.');
        }

        return redirect()
            ->route('admin.booking-requests.index')
            ->with('success', 'Richiesta eliminata.');
    }

    /** @return array{first_name: string, last_name: string, email: string|null, phone: string|null} */
    private function personData(BookingRequest $bookingRequest): array
    {
        return [
            'first_name' => $bookingRequest->first_name,
            'last_name' => $bookingRequest->last_name,
            'email' => $bookingRequest->email,
            'phone' => $bookingRequest->phone,
        ];
    }
}
