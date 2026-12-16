<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefund;
use Illuminate\Support\Collection;

class BookingMovements
{
    public function all(bool $taxOnly = false): Collection
    {
        $movements = collect();

        foreach (Booking::whereNull('canceled_at')->with(['person', 'attachments'])->get() as $booking) {
            $description = ($booking->person?->full_name ?? 'Prenotazione #'.$booking->id)
                .' ('.$booking->checkin->format('d/m').'–'.$booking->checkout->format('d/m/Y').')';

            foreach ([
                ['income', 'income', 'Prenotazione', $booking->income_paid, $booking->income_paid_at, $booking->income_amount, $booking->income_tax],
                ['parking', 'income', 'Posto auto', ! $booking->income_includes_parking && $booking->parking_paid, $booking->parking_paid_at, $booking->parking_amount, $booking->parking_tax],
                ['cleaning', 'expense', 'Pulizie', $booking->cleaning_paid, $booking->services_paid_at, $booking->cleaning_amount, $booking->cleaning_tax],
                ['linen', 'expense', 'Biancheria', $booking->linen_paid, $booking->services_paid_at, $booking->linen_amount, $booking->linen_tax],
            ] as [$name, $type, $label, $paid, $date, $amount, $tax]) {
                if (! $paid || $date === null || $amount === null || ($taxOnly && ! $tax)) {
                    continue;
                }

                $movements->push([
                    'date' => $date,
                    'type' => $type,
                    'category_label' => $label,
                    'description' => $description,
                    'amount' => (float) $amount,
                    'included' => true,
                    'source' => 'booking_'.$name,
                    'entry' => null,
                    'booking_id' => $booking->id,
                    'model_type' => 'booking',
                    'model_id' => $booking->id,
                    'attachments' => $booking->attachments,
                ]);
            }
        }

        $stripeAttempts = PaymentAttempt::query()
            ->where('provider', 'stripe')
            ->where('state', PaymentAttempt::STATE_PAID)
            ->whereNotNull('paid_at')
            ->whereHas('offer.booking')
            ->with(['offer.booking.person', 'offer.booking.attachments'])
            ->orderBy('id')
            ->get();
        $countedBookingReceipt = [];
        foreach ($stripeAttempts as $attempt) {
            $booking = $attempt->offer?->booking;
            if ($booking === null || ($taxOnly && ! $booking->income_tax)) {
                continue;
            }

            if (! $taxOnly && $attempt->fee_cents !== null && $attempt->paid_at !== null) {
                $movements->push([
                    'date' => $attempt->paid_at,
                    'type' => 'expense',
                    'category_label' => 'Commissione Stripe',
                    'description' => ($booking->person?->full_name ?? 'Prenotazione #'.$booking->id)
                        .' ('.$booking->checkin->format('d/m').'–'.$booking->checkout->format('d/m/Y').')',
                    'amount' => $attempt->fee_cents / 100,
                    'included' => true,
                    'source' => 'stripe_fee',
                    'entry' => null,
                    'booking_id' => $booking->id,
                    'model_type' => 'booking',
                    'model_id' => $booking->id,
                    'attachments' => $booking->attachments,
                ]);
            }

            if (
                ! isset($countedBookingReceipt[$booking->id])
                && $booking->canceled_at === null
                && $booking->income_paid
                && $booking->income_paid_at !== null
            ) {
                $countedBookingReceipt[$booking->id] = true;

                continue;
            }

            $movements->push([
                'date' => $attempt->paid_at,
                'type' => 'income',
                'category_label' => 'Incasso Stripe',
                'description' => ($booking->person?->full_name ?? 'Prenotazione #'.$booking->id)
                    .' ('.$booking->checkin->format('d/m').'–'.$booking->checkout->format('d/m/Y').')',
                'amount' => $attempt->amount_cents / 100,
                'included' => true,
                'source' => 'stripe_payment',
                'entry' => null,
                'booking_id' => $booking->id,
                'model_type' => 'booking',
                'model_id' => $booking->id,
                'attachments' => $booking->attachments,
            ]);
        }

        $refunds = PaymentRefund::query()
            ->where('provider', 'stripe')
            ->where('state', 'succeeded')
            ->whereNotNull('refunded_at')
            ->whereHas('attempt.offer.booking', function ($query) use ($taxOnly): void {
                if ($taxOnly) {
                    $query->where('income_tax', true);
                }
            })
            ->with(['attempt.offer.booking.person', 'attempt.offer.booking.attachments'])
            ->orderBy('id')
            ->get();
        foreach ($refunds as $refund) {
            $booking = $refund->attempt?->offer?->booking;
            if ($booking === null) {
                continue;
            }

            $movements->push([
                'date' => $refund->refunded_at,
                'type' => 'income',
                'category_label' => 'Rimborso Stripe',
                'description' => ($booking->person?->full_name ?? 'Prenotazione #'.$booking->id)
                    .' ('.$booking->checkin->format('d/m').'–'.$booking->checkout->format('d/m/Y').')',
                'amount' => -($refund->amount_cents / 100),
                'included' => true,
                'source' => 'stripe_refund',
                'entry' => null,
                'booking_id' => $booking->id,
                'model_type' => 'booking',
                'model_id' => $booking->id,
                'attachments' => $booking->attachments,
            ]);
        }

        return $movements;
    }
}
