@extends('emails.layout')

@section('title', __('app.booking_payment_received_mail_subject'))

@section('content')

    <h1>🐚 {{ __('app.booking_payment_received_mail_title') }}</h1>

    <p>{{ __('app.booking_payment_received_mail_intro', ['name' => $booking->person->first_name]) }}</p>

    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_summary_title') }}</div>
        <table>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_booking_name') }}</th>
                <td>{{ $booking->person->full_name }}</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkin') }}</th>
                <td>{{ $booking->checkin->copy()->locale($mailLocale)->translatedFormat('d F Y') }} ({{ __('app.booking_confirmed_mail_from') }} {{ config('apartment.booking.checkin_time') }})</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkout') }}</th>
                <td>{{ $booking->checkout->copy()->locale($mailLocale)->translatedFormat('d F Y') }} ({{ __('app.booking_confirmed_mail_by') }} {{ config('apartment.booking.checkout_time') }})</td>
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
            @if ($booking->house_price !== null)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_house_total') }}</th>
                <td><strong>€ {{ $formattedHouseAmount }}</strong></td>
            </tr>
            @endif
            @if ($booking->parking_amount !== null)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_parking') }}</th>
                <td>€ {{ $formattedParkingAmount }}<br>
                    <small>{{ __($booking->income_includes_parking ? 'app.booking_parking_included' : ($booking->parking_paid && $booking->parking_paid_at ? 'app.booking_parking_paid' : 'app.booking_confirmed_mail_parking_payment')) }}</small></td>
            </tr>
            @endif
        </table>
    </div>

    <div class="payment-section">
        <div class="payment-title">{{ __('app.booking_confirmed_mail_checkin_title') }}</div>
        {{ __('app.booking_confirmed_mail_checkin_text') }}
        <p><a href="{{ $checkinUrl }}" class="btn">{{ __('app.booking_confirmed_mail_checkin_button') }}</a></p>
    </div>

    <div class="section">
        <div class="section-title">{{ __('app.booking_payment_received_mail_host_contact_title') }}</div>
        <p>{{ __('app.booking_payment_received_mail_host_contact_intro') }}</p>
        @forelse ($hostKeepers as $hostKeeper)
            <p><strong>{{ $hostKeeper->name }}</strong><br>
                <a href="mailto:{{ $hostKeeper->email }}">{{ $hostKeeper->email }}</a>
                @if ($hostKeeper->phone)
                    <br><a href="tel:{{ $hostKeeper->phone }}">{{ $hostKeeper->phone }}</a>
                @endif
            </p>
        @empty
            <p>{{ __('app.booking_payment_received_mail_host_contact_fallback') }}</p>
        @endforelse
    </div>

    <div class="section">
        <div class="section-title">{{ __('app.booking_payment_received_mail_house_title') }}</div>
        <p><strong>{{ config('apartment.name') }}</strong><br>{{ $address }}</p>
        <p>
            <a href="{{ $mapLinks['google'] }}">{{ __('app.booking_payment_received_mail_google_maps') }}</a><br>
            <a href="{{ $mapLinks['apple'] }}">{{ __('app.booking_payment_received_mail_apple_maps') }}</a><br>
            <a href="{{ $mapLinks['openstreetmap'] }}">{{ __('app.booking_payment_received_mail_openstreetmap') }}</a>
        </p>
    </div>

    <div class="footer">
        {{ __('app.booking_payment_received_mail_footer') }}
    </div>

@endsection
