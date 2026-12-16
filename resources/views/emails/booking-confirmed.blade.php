@extends('emails.layout')

@section('title', __('app.booking_confirmed_mail_subject'))

@section('content')

    <h1>🐚 {{ __('app.booking_confirmed_mail_title') }}</h1>

    <p>{{ __('app.booking_confirmed_mail_intro', [
        'checkin'  => $booking->checkin->copy()->locale($mailLocale)->translatedFormat('d F Y'),
        'checkout' => $booking->checkout->copy()->locale($mailLocale)->translatedFormat('d F Y'),
    ]) }}</p>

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
            @if ($booking->pets > 0)
            <tr>
                <th>{{ __('app.booking_pets') }}</th>
                <td>{{ $booking->pets }}</td>
            </tr>
            @endif
            @if ($booking->house_price !== null)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_house_total') }}</th>
                <td>€ {{ $formattedHouseAmount }}</td>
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
        <div class="payment-title">{{ __('app.booking_confirmed_mail_payment_title') }}</div>
        <p>{{ __('app.booking_confirmed_mail_payment_intro', ['hours' => config('apartment.payment.deadline_hours', 48)]) }}</p>
        <table>
            @if ($paymentOwner?->payment_beneficiary)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_beneficiary') }}</th>
                <td>{{ $paymentOwner->payment_beneficiary }}</td>
            </tr>
            @endif
            @if ($paymentOwner?->payment_iban)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_iban') }}</th>
                <td>{{ $paymentOwner->payment_iban }}</td>
            </tr>
            @endif
            @if ($paymentOwner?->payment_bic)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_bic') }}</th>
                <td>{{ $paymentOwner->payment_bic }}</td>
            </tr>
            @endif
            <tr>
                <th>{{ __('app.booking_confirmed_mail_reference') }}</th>
                <td>{{ __('app.booking_confirmed_mail_reference_value', [
                    'checkin'  => $booking->checkin->copy()->locale($mailLocale)->translatedFormat('d/m/Y'),
                    'checkout' => $booking->checkout->copy()->locale($mailLocale)->translatedFormat('d/m/Y'),
                ]) }}</td>
            </tr>
        </table>

        <div class="payment-deadline">
                {!! __('app.booking_confirmed_mail_deadline', ['deadline' => $paymentDeadline->copy()->locale($mailLocale)->translatedFormat('d F Y \\a\\l\\l\\e H:i')]) !!}
        </div>
    </div>

    @if ($cancellationStillFree)
    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_cancellation_title') }}</div>
        <p>{{ __('app.booking_confirmed_mail_cancellation', ['date' => $freeCancellationDate->copy()->locale($mailLocale)->translatedFormat('d F Y')]) }}</p>
    </div>
    @endif

    @if ($booking->bookingRequest)
    <div class="callout">
        {!! __('app.booking_confirmed_mail_terms', [
            'date'      => $booking->bookingRequest->terms_accepted_at->copy()->locale($mailLocale)->translatedFormat('d F Y \a\l\l\e H:i'),
            'rules_url' => route_locale('rules', [], $mailLocale),
            'terms_url' => route_locale('terms', [], $mailLocale),
        ]) !!}
    </div>
    @endif

    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_checkin_title') }}</div>
        <p>{{ __('app.booking_confirmed_mail_checkin_text') }}</p>
        <p><a href="{{ $checkinUrl }}" class="btn">{{ __('app.booking_confirmed_mail_checkin_button') }}</a></p>
    </div>

    <div class="footer">
        {{ __('app.booking_confirmed_mail_footer') }}
    </div>

@endsection
