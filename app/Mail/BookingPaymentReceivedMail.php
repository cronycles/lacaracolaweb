<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\User;
use App\Support\LocalizedMoney;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class BookingPaymentReceivedMail extends Mailable
{
    use SerializesModels;

    public readonly string $checkinUrl;

    public readonly ?string $formattedHouseAmount;

    public readonly ?string $formattedParkingAmount;

    public readonly string $mailLocale;

    public readonly string $address;

    public readonly array $mapLinks;

    /** @var Collection<int, User> */
    public readonly Collection $hostKeepers;

    public function __construct(
        public readonly Booking $booking,
        public readonly ?PaymentOffer $paymentOffer = null,
        public readonly ?PaymentAttempt $paymentAttempt = null,
    ) {
        $this->booking->loadMissing('person');
        $this->mailLocale = $paymentOffer?->locale
            ?: $booking->locale
            ?: (string) config('routes.fallback', 'it');
        $this->locale($this->mailLocale);

        $token = $booking->checkin_token ?: $booking->generateCheckinToken();
        $this->checkinUrl = route('checkin.show', $token);
        $this->formattedHouseAmount = $booking->house_price === null
            ? null
            : LocalizedMoney::format($booking->house_price, $this->mailLocale);
        $this->formattedParkingAmount = $booking->parking_amount === null
            ? null
            : LocalizedMoney::format((float) $booking->parking_amount, $this->mailLocale);

        $address = config('apartment.address', []);
        $this->address = implode(', ', array_filter([
            $address['street'] ?? null,
            trim(implode(' ', array_filter([$address['zip'] ?? null, $address['city'] ?? null]))),
            $address['province'] ?? null,
            $address['country'] ?? null,
        ]));

        $encodedAddress = rawurlencode($this->address);
        $this->mapLinks = [
            'google' => 'https://www.google.com/maps/search/?api=1&query='.$encodedAddress,
            'apple' => 'https://maps.apple.com/?address='.$encodedAddress,
            'openstreetmap' => 'https://www.openstreetmap.org/search?query='.$encodedAddress,
        ];

        $this->hostKeepers = User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'host_keeper'))
            ->whereNotNull('email')
            ->orderBy('name')
            ->get();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->paymentOffer === null
                ? __('app.booking_payment_received_mail_subject')
                : __('app.stripe_payment_confirmation_subject'),
            bcc: [new Address(config('apartment.email'))],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: $this->paymentOffer === null
                ? 'emails.booking-payment-received'
                : 'emails.stripe-payment-confirmed',
        );
    }
}
