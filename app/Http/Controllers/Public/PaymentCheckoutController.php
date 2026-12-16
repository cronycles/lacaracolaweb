<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Services\Payments\PaymentCheckoutService;
use App\Services\Payments\PaymentCheckoutUnavailable;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PaymentCheckoutController extends Controller
{
    public function show(string $token, PaymentCheckoutService $checkout): Response|RedirectResponse
    {
        $offer = $checkout->offerForToken($token);
        $locale = $this->offerLocale($offer);

        if (request()->segment(1) !== $locale) {
            return $this->privateResponse(
                redirect()->route($locale.'.payment.show', ['token' => $token]),
            );
        }

        $paid = $offer->state === PaymentOffer::STATE_PAID;
        $offerMatchesBooking = $checkout->matchesCurrentBooking($offer);
        $pending = $offerMatchesBooking && $offer->state === PaymentOffer::STATE_PROCESSING;
        $canStart = $offer->revoked_at === null
            && in_array($offer->state, [PaymentOffer::STATE_OPEN, PaymentOffer::STATE_PROCESSING], true)
            && ($offer->flow !== PaymentOffer::FLOW_APPROVED_REQUEST || $offer->sent_at !== null)
            && $offerMatchesBooking;

        if ($offer->flow === PaymentOffer::FLOW_DIRECT && $offer->hold_expires_at?->isPast()) {
            $hasUnresolvedAttempt = $offer->attempts()
                ->whereIn('state', [PaymentAttempt::STATE_PROCESSING, PaymentAttempt::STATE_UNCERTAIN])
                ->exists();
            $canStart = $canStart && $hasUnresolvedAttempt;
        }

        $response = response()->view('public.payment-checkout', [
            'offer' => $offer,
            'canStart' => $canStart,
            'paid' => $paid,
            'pending' => $pending,
            'formattedAmount' => Number::currency($offer->amount_cents / 100, 'EUR', $locale),
            'checkin' => $offer->checkin->locale($locale)->translatedFormat('d M Y'),
            'checkout' => $offer->checkout->locale($locale)->translatedFormat('d M Y'),
            'sessionUrl' => route($locale.'.payment.session', ['token' => $token]),
            'fallbackUrl' => route($locale.'.payment.fallback', ['token' => $token]),
            'publishableKey' => (string) config('services.stripe.key', ''),
        ]);

        return $this->privateResponse($response);
    }

    public function start(string $token, PaymentCheckoutService $checkout): JsonResponse
    {
        try {
            $offer = $checkout->offerForToken($token);
            $locale = $this->offerLocale($offer);

            if (
                request()->segment(1) !== $locale
                || $offer->revoked_at !== null
                || ! in_array($offer->state, [PaymentOffer::STATE_OPEN, PaymentOffer::STATE_PROCESSING], true)
            ) {
                throw new PaymentCheckoutUnavailable('This payment offer is no longer available.');
            }

            $returnUrl = route($locale.'.payment.show', ['token' => $token])
                .'?session_id={CHECKOUT_SESSION_ID}';
            $session = $checkout->start($token, $returnUrl);

            if ($session->status === PaymentStatus::OPEN && $session->clientSecret !== null) {
                return $this->privateResponse(response()->json([
                    'status' => 'ready',
                    'client_secret' => $session->clientSecret,
                ]));
            }

            return $this->privateResponse(response()->json([
                'status' => 'pending',
                'message' => __('app.payment_checkout_pending'),
            ], 202));
        } catch (PaymentCheckoutUnavailable) {
            return $this->privateResponse(response()->json([
                'status' => 'unavailable',
                'message' => __('app.payment_checkout_unavailable'),
            ], 410));
        } catch (PaymentGatewayException $exception) {
            Log::warning('Payment checkout gateway request failed.', [
                'provider_code' => $exception->providerCode,
                'outcome_uncertain' => $exception->outcomeUncertain,
            ]);

            return $this->privateResponse(response()->json([
                'status' => 'error',
                'message' => __('app.payment_checkout_error'),
                'fallback_available' => $offer->flow === PaymentOffer::FLOW_DIRECT
                    && ! $exception->outcomeUncertain,
            ], $exception->outcomeUncertain ? 503 : 502));
        }
    }

    private function offerLocale(PaymentOffer $offer): string
    {
        $locales = (array) config('routes.locales', ['it', 'en', 'fr', 'de']);

        return in_array($offer->locale, $locales, true)
            ? $offer->locale
            : (string) config('routes.fallback', 'it');
    }

    private function privateResponse(SymfonyResponse $response): SymfonyResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
