@extends('emails.layout')

@section('title', __('app.stripe_payment_confirmation_subject'))

@section('content')
    <h1>🐚 {{ __('app.stripe_payment_confirmation_title') }}</h1>
    <p>{{ __('app.stripe_payment_confirmation_intro', ['name' => $booking->person->first_name]) }}</p>

    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_summary_title') }}</div>
        <table>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_booking_name') }}</th>
                <td>{{ $booking->person->full_name }}</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkin') }}</th>
                <td>{{ $booking->checkin->locale(app()->getLocale())->translatedFormat('d F Y') }} ({{ __('app.booking_confirmed_mail_from') }} {{ config('apartment.booking.checkin_time') }})</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkout') }}</th>
                <td>{{ $booking->checkout->locale(app()->getLocale())->translatedFormat('d F Y') }} ({{ __('app.booking_confirmed_mail_by') }} {{ config('apartment.booking.checkout_time') }})</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_adults') }}</th>
                <td>{{ $booking->adults }}</td>
            </tr>
            @if ($booking->children > 0)
                <tr>
                    <th>{{ __('app.booking_children') }}</th>
                    <td>{{ $booking->children }}</td>
                </tr>
            @endif
            @if ($booking->babies > 0)
                <tr>
                    <th>{{ __('app.booking_babies') }}</th>
                    <td>{{ $booking->babies }}</td>
                </tr>
            @endif
            @if ($booking->pets > 0)
                <tr>
                    <th>{{ __('app.booking_pets') }}</th>
                    <td>{{ $booking->pets }}</td>
                </tr>
            @endif
            @if ($booking->parking_amount !== null)
                <tr>
                    <th>{{ __('app.booking_confirmed_mail_parking') }}</th>
                    <td>
                        € {{ \App\Support\LocalizedMoney::format((float) $booking->parking_amount, app()->getLocale()) }}<br>
                        <small>{{ __($booking->income_includes_parking ? 'app.booking_parking_included' : ($booking->parking_paid && $booking->parking_paid_at ? 'app.booking_parking_paid' : 'app.booking_confirmed_mail_parking_payment')) }}</small>
                    </td>
                </tr>
            @endif
        </table>
    </div>

    <div class="payment-section">
        <div class="payment-title">{{ __('app.stripe_payment_confirmation_payment_title') }}</div>
        <table>
            <tr>
                <th>{{ __('app.stripe_payment_confirmation_amount') }}</th>
                <td><strong>€ {{ \App\Support\LocalizedMoney::format($paymentOffer->amount_cents / 100, app()->getLocale()) }}</strong></td>
            </tr>
            @if ($paymentAttempt?->paid_at)
                <tr>
                    <th>{{ __('app.stripe_payment_confirmation_paid_at') }}</th>
                    <td>{{ $paymentAttempt->paid_at->copy()->setTimezone(config('app.timezone'))->locale(app()->getLocale())->translatedFormat('d F Y \\a\\l\\l\\e H:i') }}</td>
                </tr>
            @endif
        </table>
    </div>

    <div class="payment-section">
        <div class="payment-title">{{ __('app.booking_confirmed_mail_checkin_title') }}</div>
        <p>{{ __('app.booking_confirmed_mail_checkin_text') }}</p>
        <p><a href="{{ $checkinUrl }}" class="btn">{{ __('app.booking_confirmed_mail_checkin_button') }}</a></p>
    </div>

    <div class="section">
        <div class="section-title">{{ __('app.stripe_payment_confirmation_host_contact_title') }}</div>
        @forelse ($hostKeepers as $hostKeeper)
            <p>
                <strong>{{ $hostKeeper->name }}</strong><br>
                @if ($hostKeeper->email)
                    <a href="mailto:{{ $hostKeeper->email }}">{{ $hostKeeper->email }}</a>
                @endif
                @if ($hostKeeper->phone)
                    <br><a href="tel:{{ $hostKeeper->phone }}">{{ $hostKeeper->phone }}</a>
                @endif
            </p>
        @empty
            <p>{{ __('app.stripe_payment_confirmation_no_host_contact') }}</p>
        @endforelse
    </div>

    <div class="section">
        <div class="section-title">{{ __('app.stripe_payment_confirmation_address_title') }}</div>
        <p><strong>{{ config('apartment.name') }}</strong><br>{{ $address }}</p>
        <p>
            <a href="{{ $mapLinks['google'] }}">{{ __('app.booking_payment_received_mail_google_maps') }}</a><br>
            <a href="{{ $mapLinks['apple'] }}">{{ __('app.booking_payment_received_mail_apple_maps') }}</a><br>
            <a href="{{ $mapLinks['openstreetmap'] }}">{{ __('app.booking_payment_received_mail_openstreetmap') }}</a>
        </p>
    </div>
@endsection
