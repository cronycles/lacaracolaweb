@extends('layouts.app')

@section('title', __('app.payment_checkout_title') . ' — ' . config('apartment.name'))

@push('head_css')
    <meta name="referrer" content="no-referrer">
    <style>
        .container.payment-checkout { width: 100%; max-width: 45rem; min-width: 0; margin-inline: auto; }
        .payment-checkout__summary { min-width: 0; padding: clamp(1rem, 3vw, 1.5rem); border: 1px solid #d8dee8; border-radius: 12px; }
        .payment-checkout__summary dl { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; margin: 0; }
        .payment-checkout__summary dt { color: #526174; font-size: .9rem; }
        .payment-checkout__summary dd { margin: .25rem 0 0; overflow-wrap: anywhere; font-weight: 600; }
        .payment-checkout__total { margin: 1.25rem 0 0; font-size: clamp(1.125rem, 4vw, 1.375rem); font-weight: 700; }
        .payment-checkout__status { margin-top: 1rem; overflow-wrap: anywhere; }
        #stripe-checkout { width: 100%; min-width: 0; }
        #payment-checkout-retry { margin-top: 1rem; }
        @media (min-width: 36rem) {
            .payment-checkout__summary dl { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>
@endpush

@section('content')
<section class="section" aria-labelledby="payment-checkout-heading">
    <div class="container payment-checkout">
        <h1 id="payment-checkout-heading" class="section-title">{{ __('app.payment_checkout_title') }}</h1>

        @if ($paid)
            <div class="payment-checkout__status" role="status" aria-atomic="true">
                <h2>{{ __('app.payment_checkout_paid') }}</h2>
            </div>
        @elseif ($pending)
            <div class="payment-checkout__status" role="status" aria-atomic="true">
                <h2>{{ __('app.payment_checkout_pending') }}</h2>
            </div>
        @elseif (! $canStart)
            <div class="payment-checkout__status" role="status" aria-atomic="true">
                <h2>{{ __('app.payment_checkout_unavailable') }}</h2>
            </div>
        @else
            <p>{{ __('app.payment_checkout_intro') }}</p>

            <div class="payment-checkout__summary">
                <dl>
                    <div>
                        <dt>{{ __('app.payment_checkout_checkin') }}</dt>
                        <dd>{{ $checkin }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('app.payment_checkout_checkout') }}</dt>
                        <dd>{{ $checkout }}</dd>
                    </div>
                </dl>
                <p class="payment-checkout__total">
                    {{ __('app.payment_checkout_total') }}: {{ $formattedAmount }}
                </p>
                @if (($offer->price_snapshot['parking_requested'] ?? false) && isset($offer->price_snapshot['parking_cents']))
                    <p>{{ __('app.payment_checkout_parking', [
                        'price' => \Illuminate\Support\Number::currency($offer->price_snapshot['parking_cents'] / 100, 'EUR', app()->getLocale()),
                    ]) }}</p>
                @endif
            </div>

            <p>{{ __('app.payment_checkout_security') }}</p>
            <div id="stripe-checkout" role="region" aria-label="{{ __('app.payment_checkout_form_label') }}"></div>
            <p id="payment-checkout-status" class="payment-checkout__status" role="status" aria-live="polite" aria-atomic="true">
                {{ __('app.payment_checkout_loading') }}
            </p>
            <button id="payment-checkout-retry" class="btn btn-primary" type="button" aria-controls="stripe-checkout" aria-describedby="payment-checkout-status" hidden>
                {{ __('app.payment_checkout_retry') }}
            </button>
            @if ($offer->flow === \App\Models\PaymentOffer::FLOW_DIRECT)
                <div id="payment-checkout-fallback" class="payment-checkout__fallback" role="region" aria-label="{{ __('app.payment_checkout_fallback_action') }}" aria-live="polite" hidden>
                    <p id="payment-checkout-fallback-copy">{{ __('app.payment_checkout_fallback_intro') }}</p>
                    <button id="payment-checkout-fallback-submit" class="btn btn--outline" type="button" aria-describedby="payment-checkout-fallback-copy">
                        {{ __('app.payment_checkout_fallback_action') }}
                    </button>
                </div>
            @endif
            <noscript>{{ __('app.payment_checkout_javascript_required') }}</noscript>
        @endif
    </div>
</section>
@endsection

@push('scripts')
@if ($canStart && ! $paid && ! $pending)
    <script src="https://js.stripe.com/v3/" referrerpolicy="no-referrer"></script>
    <script>
        (() => {
            const container = document.getElementById('stripe-checkout');
            const status = document.getElementById('payment-checkout-status');
            const retry = document.getElementById('payment-checkout-retry');
            const fallback = document.getElementById('payment-checkout-fallback');
            const fallbackSubmit = document.getElementById('payment-checkout-fallback-submit');
            const endpoint = @json($sessionUrl);
            const fallbackEndpoint = @json($fallbackUrl);
            const publishableKey = @json($publishableKey);
            const messages = {
                error: @json(__('app.payment_checkout_error')),
                pending: @json(__('app.payment_checkout_pending')),
                loading: @json(__('app.payment_checkout_loading')),
                fallbackSubmitting: @json(__('app.payment_checkout_fallback_submitting')),
                fallbackError: @json(__('app.payment_checkout_fallback_error')),
            };

            const startCheckout = async () => {
                retry.disabled = true;
                retry.hidden = true;
                if (fallback) {
                    fallback.hidden = true;
                }
                status.textContent = messages.loading;
                let fallbackAvailable = false;

                try {
                    if (typeof window.Stripe !== 'function' || !publishableKey) {
                        fallbackAvailable = fallback !== null;
                        throw new Error(messages.error);
                    }

                    const response = await fetch(endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                        },
                        body: '{}',
                    });
                    const result = await response.json();

                    fallbackAvailable = fallback !== null && result.fallback_available === true;
                    if (response.status === 202) {
                        status.textContent = result.message || messages.pending;
                        return;
                    }

                    if (!response.ok || result.status !== 'ready' || !result.client_secret) {
                        throw new Error(result.message || messages.error);
                    }

                    const stripe = window.Stripe(publishableKey, {
                        locale: @json(app()->getLocale()),
                    });
                    const checkout = await stripe.initEmbeddedCheckout({
                        clientSecret: result.client_secret,
                    });
                    checkout.mount(container);
                    status.textContent = '';
                } catch {
                    status.textContent = messages.error;
                    retry.hidden = false;
                    if (fallback) {
                        fallback.hidden = !fallbackAvailable;
                    }
                } finally {
                    retry.disabled = false;
                }
            };

            retry.addEventListener('click', startCheckout);
            fallbackSubmit?.addEventListener('click', async () => {
                fallbackSubmit.disabled = true;
                retry.disabled = true;
                status.textContent = messages.fallbackSubmitting;

                try {
                    const response = await fetch(fallbackEndpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                        },
                        body: '{}',
                    });
                    const result = await response.json();

                    if (!response.ok || !result.redirect_url) {
                        status.textContent = result.message || messages.fallbackError;
                        if (response.status === 409) {
                            fallback.hidden = true;
                        } else {
                            fallbackSubmit.disabled = false;
                        }

                        return;
                    }

                    window.location.assign(result.redirect_url);
                } catch {
                    status.textContent = messages.fallbackError;
                    fallbackSubmit.disabled = false;
                } finally {
                    retry.disabled = false;
                }
            });
            startCheckout();
        })();
    </script>
@endif
@endpush
