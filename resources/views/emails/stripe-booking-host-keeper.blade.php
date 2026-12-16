@extends('emails.layout')

@section('title', __('app.stripe_host_keeper_subject'))

@section('content')
    <h1>🐚 {{ __('app.stripe_host_keeper_title') }}</h1>
    <p>{{ __('app.stripe_host_keeper_intro') }}</p>

    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_summary_title') }}</div>
        <table>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_booking_name') }}</th>
                <td>{{ $booking->person->full_name }}</td>
            </tr>
            @if ($booking->person->phone_display)
                <tr>
                    <th>{{ __('app.stripe_host_keeper_phone') }}</th>
                    <td><a href="tel:{{ $booking->person->phone_display }}">{{ $booking->person->phone_display }}</a></td>
                </tr>
            @endif
            @if ($booking->person->email)
                <tr>
                    <th>{{ __('app.stripe_host_keeper_email') }}</th>
                    <td><a href="mailto:{{ $booking->person->email }}">{{ $booking->person->email }}</a></td>
                </tr>
            @endif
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
            <tr>
                <th>{{ __('app.booking_children') }}</th>
                <td>{{ $booking->children }}</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_babies') }}</th>
                <td>{{ $booking->babies }}</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_pets') }}</th>
                <td>{{ $booking->pets }}</td>
            </tr>
            @if ($booking->parking_amount !== null)
                <tr>
                    <th>{{ __('app.stripe_host_keeper_parking') }}</th>
                    <td>{{ __('app.stripe_host_keeper_parking_requested') }}</td>
                </tr>
            @endif
        </table>
    </div>
@endsection
