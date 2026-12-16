<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Booking;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StripeBookingHostKeeperMail extends Mailable
{
    use SerializesModels;

    public function __construct(public readonly Booking $booking)
    {
        $this->booking->loadMissing('person');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('app.stripe_host_keeper_subject'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.stripe-booking-host-keeper',
        );
    }
}
