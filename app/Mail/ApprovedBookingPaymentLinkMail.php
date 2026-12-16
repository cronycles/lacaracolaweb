<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Booking;
use App\Models\PaymentOffer;
use App\Support\LocalizedMoney;
use Carbon\Carbon;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use LogicException;

class ApprovedBookingPaymentLinkMail extends Mailable
{
    use SerializesModels;

    public readonly Booking $booking;

    public readonly Carbon $paymentDeadline;

    public readonly Carbon $freeCancellationDate;

    public readonly bool $cancellationStillFree;

    public readonly string $paymentUrl;

    public readonly string $formattedAmount;

    public readonly ?string $formattedParkingAmount;

    public function __construct(
        public readonly PaymentOffer $offer,
        string $token,
        Carbon $sentAt,
    ) {
        $offer->loadMissing(['booking.person', 'booking.bookingRequest']);
        $this->booking = $offer->booking ?? throw new LogicException('An approved payment offer must belong to a booking.');
        $locale = $offer->locale ?: (string) config('routes.fallback', 'it');
        $this->locale($locale);
        $this->paymentDeadline = $sentAt->copy()->addHours(
            (int) ($offer->policy_snapshot['approved_payment_period_hours'] ?? 48),
        );
        $this->freeCancellationDate = $this->booking->checkin->copy()->subDays(
            (int) ($offer->policy_snapshot['free_cancellation_days'] ?? 14),
        );
        $this->cancellationStillFree = $this->freeCancellationDate->isFuture();
        $this->paymentUrl = route($locale.'.payment.show', ['token' => $token]);

        $this->formattedAmount = LocalizedMoney::format($offer->amount_cents / 100, $locale);
        $this->formattedParkingAmount = $this->booking->parking_amount === null
            ? null
            : LocalizedMoney::format((float) $this->booking->parking_amount, $locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('app.approved_payment_link_subject'),
            bcc: [config('apartment.email')],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.approved-payment-link',
        );
    }
}
