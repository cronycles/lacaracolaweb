@extends('emails.layout')

@section('title', __('app.approved_payment_link_subject'))

@section('content')
    <h1>🐚 {{ __('app.approved_payment_link_title') }}</h1>

    <p>{{ __('app.approved_payment_link_intro', ['name' => $booking->person->first_name]) }}</p>

    <div class="section">
        <div class="section-title">{{ __('app.approved_payment_link_summary_title') }}</div>
        <table>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkin') }}</th>
                <td>{{ $booking->checkin->copy()->locale($offer->locale ?: 'it')->translatedFormat('d F Y') }}</td>
            </tr>
            <tr>
                <th>{{ __('app.booking_confirmed_mail_checkout') }}</th>
                <td>{{ $booking->checkout->copy()->locale($offer->locale ?: 'it')->translatedFormat('d F Y') }}</td>
            </tr>
            <tr>
                <th>{{ __('app.approved_payment_link_amount') }}</th>
                <td>{{ $formattedAmount }} €</td>
            </tr>
            @if ($booking->parking_amount !== null && ! $booking->income_includes_parking)
            <tr>
                <th>{{ __('app.booking_confirmed_mail_parking') }}</th>
                <td>{{ $formattedParkingAmount }} € — {{ __('app.approved_payment_link_parking') }}</td>
            </tr>
            @endif
        </table>
    </div>

    <div class="payment-section">
        <div class="payment-title">{{ __('app.approved_payment_link_payment_title') }}</div>
        <p>{{ __('app.approved_payment_link_deadline', [
            'deadline' => $paymentDeadline->copy()->locale($offer->locale ?: 'it')->translatedFormat('d F Y \\a\\l\\l\\e H:i'),
        ]) }}</p>
        <p>{{ __('app.approved_payment_link_deadline_note') }}</p>
        <p><a href="{{ $paymentUrl }}" class="btn">{{ __('app.approved_payment_link_button') }}</a></p>
    </div>

    @if ($cancellationStillFree)
    <div class="section">
        <div class="section-title">{{ __('app.booking_confirmed_mail_cancellation_title') }}</div>
        <p>{{ __('app.booking_confirmed_mail_cancellation', [
            'date' => $freeCancellationDate->copy()->locale($offer->locale ?: 'it')->translatedFormat('d F Y'),
        ]) }}</p>
    </div>
    @endif

    <div class="footer">{{ __('app.booking_confirmed_mail_footer') }}</div>
@endsection
