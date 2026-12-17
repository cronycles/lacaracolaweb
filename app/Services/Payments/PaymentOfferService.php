<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\PaymentAttempt;
use App\Models\PaymentEventInbox;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\Setting;
use App\Models\User;
use App\Services\AvailabilityLockService;
use App\Services\AvailabilityService;
use App\Services\BookingCreationService;
use App\Services\BookingTermsSnapshotService;
use App\Services\PricingQuoteService;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class PaymentOfferService
{
    private const OWNER_CANCELLATION_PENDING = 'owner_cancellation_pending';

    private const ACTIVE_ATTEMPT_STATES = [
        PaymentAttempt::STATE_CREATED,
        PaymentAttempt::STATE_OPEN,
        PaymentAttempt::STATE_PROCESSING,
        PaymentAttempt::STATE_UNCERTAIN,
    ];

    public function __construct(
        private readonly AvailabilityLockService $availabilityLockService,
        private readonly AvailabilityService $availabilityService,
        private readonly BookingTermsSnapshotService $bookingTermsSnapshotService,
        private readonly BookingCreationService $bookingCreationService,
        private readonly ExternalCalendarConflictService $externalCalendarConflictService,
        private readonly PaymentPolicySettings $paymentPolicySettings,
        private readonly PricingQuoteService $pricingQuoteService,
        private readonly PaymentGatewayInterface $paymentGateway,
    ) {}

    /**
     * Create a direct-payment offer and its availability hold from trusted server-side pricing.
     *
     * @param  array<string, mixed>  $input  Public booking form fields; submitted prices are ignored.
     * @return array{offer: PaymentOffer, token: string}
     */
    public function createDirectOffer(array $input, ?string $ipAddress, ?string $userAgent): array
    {
        if (! $this->paymentPolicySettings->current()['enabled']) {
            throw new LogicException('Direct Stripe payments are not enabled.');
        }

        $minLeadDays = (int) config('apartment.booking.min_booking_lead_days', 0);
        $earliestCheckin = now()->startOfDay()->addDays($minLeadDays)->toDateString();
        $data = Validator::make($input, [
            'checkin' => ['required', 'date', 'after_or_equal:'.$earliestCheckin],
            'checkout' => ['required', 'date', 'after:checkin'],
            'adults' => ['required', 'integer', 'min:1', 'max:6'],
            'children' => ['nullable', 'integer', 'min:0', 'max:6'],
            'babies' => ['nullable', 'integer', 'min:0', 'max:3'],
            'pets' => ['nullable', 'integer', 'min:0', 'max:3'],
            'first_name' => ['required', 'string', 'min:3', 'max:100'],
            'last_name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9][0-9\\s\\-]*$/'],
            'phone_prefix' => ['required', 'string', 'max:10', 'regex:/^\\+?[0-9]{1,4}$/'],
            'message' => ['nullable', 'string', 'max:1000'],
            'newsletter' => ['nullable', 'boolean'],
            'parking_requested' => ['nullable', 'boolean'],
            'accepted_terms' => ['required', 'accepted'],
        ], [
            'checkin.after_or_equal' => __('app.error_checkin_lead_time', ['days' => $minLeadDays]),
            'accepted_terms.required' => __('app.error_terms_required'),
            'accepted_terms.accepted' => __('app.error_terms_required'),
            'phone.regex' => __('app.error_phone_digits_only'),
        ])->validate();

        $children = (int) ($data['children'] ?? 0);
        $guests = (int) $data['adults'] + $children;
        $maxBeds = (int) config('apartment.specs.beds');

        if ($guests > $maxBeds) {
            throw ValidationException::withMessages([
                'children' => __('app.error_max_guests', ['guests' => $maxBeds]),
            ]);
        }

        $phone = trim($data['phone_prefix'].' '.$data['phone']);
        $parkingRequested = (bool) ($data['parking_requested'] ?? false);

        return $this->availabilityLockService->synchronize(function () use (
            $data,
            $children,
            $guests,
            $phone,
            $parkingRequested,
            $ipAddress,
            $userAgent,
        ): array {
            $policy = $this->paymentPolicySettings->current();

            if (! $policy['enabled']) {
                throw new LogicException('Direct Stripe payments are not enabled.');
            }

            $checkin = new DateTimeImmutable($data['checkin']);
            $checkout = new DateTimeImmutable($data['checkout']);
            $nights = (int) $checkin->diff($checkout)->days;
            $minNights = (int) Setting::get(
                'pricing_min_nights',
                (string) config('apartment.booking.min_nights', 3),
            );
            $maxNights = (int) config('apartment.booking.max_nights', 28);

            if ($nights < $minNights) {
                throw ValidationException::withMessages([
                    'checkout' => __('app.error_min_nights', ['nights' => $minNights]),
                ]);
            }

            if ($nights > $maxNights) {
                throw ValidationException::withMessages([
                    'checkout' => __('app.error_max_nights', ['nights' => $maxNights]),
                ]);
            }

            if (! $this->availabilityService->isAvailable($data['checkin'], $data['checkout'])) {
                throw ValidationException::withMessages([
                    'checkin' => __('app.booking_dates_unavailable'),
                ]);
            }

            $quote = $this->pricingQuoteService->calculate(
                $data['checkin'],
                $data['checkout'],
                $guests,
                $parkingRequested,
            );

            if (! $quote['available'] || $quote['total_cents'] === null || $quote['total_cents'] <= 0) {
                throw ValidationException::withMessages([
                    'checkin' => __('app.booking_price_unavailable'),
                ]);
            }

            $token = Str::random(64);
            $tokenHash = hash('sha256', $token);
            $locale = app()->getLocale();
            $priceSnapshot = [
                'currency' => 'EUR',
                'amount_cents' => $quote['total_cents'],
                'stay_gross_cents' => $quote['stay_gross_cents'],
                'stay_discount_cents' => $quote['stay_discount_cents'],
                'stay_cents' => $quote['stay_cents'],
                'tax_gross_up_cents' => $quote['tax_gross_up_cents'],
                'cleaning_cents' => $quote['cleaning_cents'],
                'linen_cents' => $quote['linen_cents'],
                'parking_cents' => $quote['parking_cents'],
                'parking_requested' => $parkingRequested,
                'calculated_at' => now()->toIso8601String(),
            ];
            $policySnapshot = $policy;
            unset($policySnapshot['enabled']);
            $guestSnapshot = [
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone' => $phone,
                'adults' => (int) $data['adults'],
                'children' => $children,
                'babies' => (int) ($data['babies'] ?? 0),
                'pets' => (int) ($data['pets'] ?? 0),
                'parking_requested' => $parkingRequested,
                'newsletter' => (bool) ($data['newsletter'] ?? false),
                'message' => $data['message'] ?? null,
            ];

            $offer = PaymentOffer::create([
                'flow' => PaymentOffer::FLOW_DIRECT,
                'state' => PaymentOffer::STATE_OPEN,
                'public_token_hash' => $tokenHash,
                'idempotency_key' => (string) Str::uuid(),
                'checkin' => $data['checkin'],
                'checkout' => $data['checkout'],
                'amount_cents' => $quote['total_cents'],
                'currency' => 'EUR',
                'locale' => $locale,
                'guest_snapshot' => $guestSnapshot,
                'price_snapshot' => $priceSnapshot,
                'policy_snapshot' => $policySnapshot,
                'terms_snapshot' => $this->bookingTermsSnapshotService->create(
                    $locale,
                    $policySnapshot['free_cancellation_days'],
                ),
                'consented_at' => now(),
                'consent_ip_address' => $ipAddress,
                'consent_user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
                'hold_expires_at' => now()->addMinutes($policy['direct_hold_minutes']),
            ]);

            $block = AvailabilityBlock::create([
                'start_date' => $offer->checkin,
                'end_date' => $offer->checkout,
                'reason' => 'pending_payment',
            ]);
            $offer->update(['availability_block_id' => $block->id]);

            return ['offer' => $offer->fresh(), 'token' => $token];
        });
    }

    /**
     * Transfer a direct-payment hold to a normal owner-approved request after a definite startup failure.
     *
     * @return array{request: BookingRequest, created: bool}
     */
    public function fallbackDirectOfferToRequest(string $token): array
    {
        $offerId = $this->findByPublicToken($token)->id;

        return $this->availabilityLockService->synchronize(function () use ($offerId): array {
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();

            if ($offer->flow !== PaymentOffer::FLOW_DIRECT) {
                throw new PaymentCheckoutUnavailable('Only direct offers can become owner-approved requests.');
            }

            if ($offer->state === PaymentOffer::STATE_CANCELLED && $offer->booking_request_id !== null) {
                $existingRequest = BookingRequest::query()->find($offer->booking_request_id);

                if ($existingRequest !== null) {
                    return ['request' => $existingRequest, 'created' => false];
                }
            }

            $guest = $offer->guest_snapshot ?? [];
            $termsVersion = $offer->terms_snapshot['version'] ?? null;
            if (
                $offer->state !== PaymentOffer::STATE_OPEN
                || $offer->revoked_at !== null
                || $offer->hold_expires_at === null
                || $offer->hold_expires_at->isPast()
                || $offer->consented_at === null
                || ! is_string($termsVersion)
                || $termsVersion === ''
                || ! is_string($guest['first_name'] ?? null)
                || ! is_string($guest['last_name'] ?? null)
                || ! is_string($guest['email'] ?? null)
                || ! is_string($guest['phone'] ?? null)
                || ! is_numeric($guest['adults'] ?? null)
            ) {
                throw new PaymentCheckoutUnavailable('This payment offer cannot be converted to a request.');
            }

            $attempts = $offer->attempts()->lockForUpdate()->get();
            if ($this->hasUnresolvedSuccess($attempts->modelKeys())) {
                throw new PaymentCheckoutUnavailable('The payment outcome must be reconciled before requesting a booking.');
            }

            $unclaimedAttempts = [];
            foreach ($attempts as $attempt) {
                $snapshot = $attempt->provider_snapshot ?? [];
                $unclaimedCreation = $attempt->state === PaymentAttempt::STATE_CREATED
                    && $attempt->provider_checkout_session_id === null
                    && ($snapshot['checkout_creation_started'] ?? null) === false;
                $definiteFailure = $attempt->state === PaymentAttempt::STATE_FAILED
                    && $attempt->provider_checkout_session_id === null
                    && $attempt->failed_at !== null
                    && ($snapshot['checkout_creation_started'] ?? null) === true;

                if ($unclaimedCreation) {
                    $unclaimedAttempts[] = $attempt;

                    continue;
                }

                if (! $definiteFailure) {
                    throw new PaymentCheckoutUnavailable('The payment outcome must be reconciled before requesting a booking.');
                }
            }

            $block = $offer->availability_block_id === null
                ? null
                : AvailabilityBlock::query()->whereKey($offer->availability_block_id)->lockForUpdate()->first();
            if (
                $block === null
                || $block->reason !== 'pending_payment'
                || $block->booking_id !== null
                || $block->booking_request_id !== null
                || $block->start_date->toDateString() !== $offer->checkin->toDateString()
                || $block->end_date->toDateString() !== $offer->checkout->toDateString()
                || ! $this->availabilityService->isAvailable(
                    $offer->checkin->toDateString(),
                    $offer->checkout->toDateString(),
                    ignoreBlockId: $block->id,
                )
            ) {
                throw new PaymentCheckoutUnavailable('The requested dates are no longer available.');
            }

            $adults = (int) $guest['adults'];
            $children = (int) ($guest['children'] ?? 0);
            $babies = (int) ($guest['babies'] ?? 0);
            $pets = (int) ($guest['pets'] ?? 0);
            $parkingRequested = (bool) ($guest['parking_requested'] ?? false);
            $quote = $this->pricingQuoteService->calculate(
                $offer->checkin->toDateString(),
                $offer->checkout->toDateString(),
                $adults + $children,
                $parkingRequested,
            );
            $request = BookingRequest::create([
                'first_name' => $guest['first_name'],
                'last_name' => $guest['last_name'],
                'email' => $guest['email'],
                'phone' => $guest['phone'],
                'checkin' => $offer->checkin,
                'checkout' => $offer->checkout,
                'adults' => $adults,
                'children' => $children,
                'babies' => $babies,
                'pets' => $pets,
                'parking_requested' => $parkingRequested,
                'message' => $guest['message'] ?? null,
                'newsletter' => (bool) ($guest['newsletter'] ?? false),
                'terms_accepted_at' => $offer->consented_at,
                'terms_snapshot' => $offer->terms_snapshot,
                'policy_snapshot' => $offer->policy_snapshot,
                'stripe_payment_eligible' => $this->paymentPolicySettings->current()['enabled'],
                'ip_address' => $offer->consent_ip_address,
                'user_agent' => $offer->consent_user_agent,
                'locale' => $offer->locale,
                'estimated_stay_amount' => $quote['available'] ? $quote['stay_cents'] / 100 : null,
                'estimated_cleaning_amount' => $quote['available'] ? $quote['cleaning_cents'] / 100 : null,
                'estimated_linen_amount' => $quote['available'] ? $quote['linen_cents'] / 100 : null,
                'estimated_parking_amount' => $quote['available'] && $parkingRequested
                    ? $quote['parking_cents'] / 100
                    : null,
                'estimated_total_amount' => $quote['available'] ? $quote['total_cents'] / 100 : null,
            ]);

            foreach ($unclaimedAttempts as $attempt) {
                $attempt->update(['state' => PaymentAttempt::STATE_CANCELLED]);
            }

            $block->update([
                'reason' => 'pending',
                'booking_request_id' => $request->id,
            ]);
            $offer->update([
                'booking_request_id' => $request->id,
                'state' => PaymentOffer::STATE_CANCELLED,
                'revoked_at' => now(),
            ]);

            return ['request' => $request, 'created' => true];
        });
    }

    /**
     * Create the first approved-request offer from the owner's reviewed booking total.
     *
     * @return array{offer: PaymentOffer, token: string}
     */
    public function createApprovedOffer(Booking $booking): array
    {
        if (! $this->paymentPolicySettings->current()['enabled']) {
            throw new LogicException('Stripe payments are not enabled.');
        }

        return $this->availabilityLockService->synchronize(function () use ($booking): array {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $booking->loadMissing('person');
            $request = $booking->booking_request_id === null
                ? null
                : BookingRequest::query()->whereKey($booking->booking_request_id)->lockForUpdate()->first();

            if (
                $request === null
                || ! $request->stripe_payment_eligible
                || $booking->source !== 'direct'
                || $booking->canceled_at !== null
                || $booking->income_paid
            ) {
                throw new LogicException('This booking is not eligible for an approved-request Stripe offer.');
            }

            $amountCents = $this->amountToCents($booking->income_amount);
            if ($amountCents === null || $amountCents <= 0) {
                throw ValidationException::withMessages([
                    'income_amount' => 'Inserisci un importo della prenotazione maggiore di zero prima di inviare il link.',
                ]);
            }

            $existingOffers = PaymentOffer::query()
                ->where('booking_id', $booking->id)
                ->where('flow', PaymentOffer::FLOW_APPROVED_REQUEST)
                ->lockForUpdate()
                ->get();

            $attemptIds = [];
            $unclaimedAttemptIds = [];
            foreach ($existingOffers as $existingOffer) {
                $attempts = $existingOffer->attempts()->lockForUpdate()->get();
                $attemptIds = array_merge($attemptIds, $attempts->modelKeys());

                if (in_array($existingOffer->state, [
                    PaymentOffer::STATE_PROCESSING,
                    PaymentOffer::STATE_PAID,
                    PaymentOffer::STATE_CONFLICT,
                ], true) || $attempts->contains(
                    fn (PaymentAttempt $attempt): bool => $attempt->state === PaymentAttempt::STATE_PAID,
                )) {
                    throw ValidationException::withMessages([
                        'payment_offer' => 'Non è possibile reinviare il link mentre un pagamento è in corso o richiede verifica. Riconcilia il pagamento prima di riprovare.',
                    ]);
                }

                foreach ($attempts->where('state', PaymentAttempt::STATE_CREATED) as $attempt) {
                    if (
                        ($attempt->provider_snapshot['checkout_creation_started'] ?? null) === false
                        && $attempt->provider_checkout_session_id === null
                    ) {
                        $unclaimedAttemptIds[] = $attempt->id;

                        continue;
                    }

                    throw ValidationException::withMessages([
                        'payment_offer' => 'Non è possibile reinviare il link mentre un pagamento è in corso o richiede verifica. Riconcilia il pagamento prima di riprovare.',
                    ]);
                }

                if ($attempts->contains(
                    fn (PaymentAttempt $attempt): bool => in_array($attempt->state, [
                        PaymentAttempt::STATE_OPEN,
                        PaymentAttempt::STATE_PROCESSING,
                        PaymentAttempt::STATE_UNCERTAIN,
                    ], true),
                )) {
                    throw ValidationException::withMessages([
                        'payment_offer' => 'Non è possibile reinviare il link mentre un pagamento è in corso o richiede verifica. Riconcilia il pagamento prima di riprovare.',
                    ]);
                }
            }

            if ($this->hasUnresolvedSuccess($attemptIds)) {
                throw ValidationException::withMessages([
                    'payment_offer' => 'Non è possibile reinviare il link mentre un pagamento è in corso o richiede verifica. Riconcilia il pagamento prima di riprovare.',
                ]);
            }

            if ($unclaimedAttemptIds !== []) {
                PaymentAttempt::query()->whereKey($unclaimedAttemptIds)->update([
                    'state' => PaymentAttempt::STATE_CANCELLED,
                ]);
            }

            foreach ($existingOffers as $existingOffer) {
                if (
                    $existingOffer->state !== PaymentOffer::STATE_CANCELLED
                    || $existingOffer->revoked_at === null
                ) {
                    $existingOffer->update([
                        'state' => PaymentOffer::STATE_CANCELLED,
                        'revoked_at' => $existingOffer->revoked_at ?? now(),
                    ]);
                }
            }

            $locale = in_array($request->locale, (array) config('routes.locales', []), true)
                ? $request->locale
                : 'it';
            $policy = $this->paymentPolicySettings->snapshot();
            $termsSnapshot = $request->terms_snapshot;
            $acceptedCancellationDays = is_array($request->policy_snapshot)
                ? ($request->policy_snapshot['free_cancellation_days'] ?? null)
                : null;
            if (
                is_array($termsSnapshot)
                && is_string($termsSnapshot['version'] ?? null)
                && is_array($termsSnapshot['sections'] ?? null)
                && ($termsSnapshot['locale'] ?? null) === $locale
                && is_numeric($acceptedCancellationDays)
            ) {
                $policy['free_cancellation_days'] = (int) $acceptedCancellationDays;
            } else {
                $termsSnapshot = $this->bookingTermsSnapshotService->create(
                    $locale,
                    $policy['free_cancellation_days'],
                );
            }

            $token = Str::random(64);
            $offer = PaymentOffer::create([
                'booking_id' => $booking->id,
                'booking_request_id' => $request->id,
                'flow' => PaymentOffer::FLOW_APPROVED_REQUEST,
                'state' => PaymentOffer::STATE_OPEN,
                'public_token_hash' => hash('sha256', $token),
                'idempotency_key' => (string) Str::uuid(),
                'checkin' => $booking->checkin,
                'checkout' => $booking->checkout,
                'amount_cents' => $amountCents,
                'currency' => 'EUR',
                'locale' => $locale,
                'guest_snapshot' => [
                    'first_name' => $request->first_name,
                    'last_name' => $request->last_name,
                    'email' => $booking->person?->email ?: $request->email,
                    'phone' => $booking->person?->phone ?: $request->phone,
                    'adults' => $booking->adults,
                    'children' => $booking->children,
                    'babies' => $booking->babies,
                    'pets' => $booking->pets,
                    'parking_requested' => $request->parking_requested,
                ],
                'price_snapshot' => [
                    'amount_cents' => $amountCents,
                    'cleaning_cents' => $this->amountToCents($booking->cleaning_amount),
                    'linen_cents' => $this->amountToCents($booking->linen_amount),
                    'parking_cents' => $this->amountToCents($booking->parking_amount),
                    'income_includes_cleaning' => $booking->income_includes_cleaning,
                    'income_includes_linen' => $booking->income_includes_linen,
                    'income_includes_parking' => $booking->income_includes_parking,
                    'reviewed_at' => now()->toIso8601String(),
                ],
                'policy_snapshot' => $policy,
                'terms_snapshot' => $termsSnapshot,
                'consented_at' => $request->terms_accepted_at,
                'consent_ip_address' => $request->ip_address,
                'consent_user_agent' => $request->user_agent,
            ]);

            return ['offer' => $offer->fresh(['booking.person', 'booking.bookingRequest']), 'token' => $token];
        });
    }

    public function markApprovedOfferSent(int $offerId, Carbon $sentAt): PaymentOffer
    {
        return $this->availabilityLockService->synchronize(function () use ($offerId, $sentAt): PaymentOffer {
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();

            if (
                $offer->flow !== PaymentOffer::FLOW_APPROVED_REQUEST
                || $offer->state !== PaymentOffer::STATE_OPEN
                || $offer->sent_at !== null
                || $offer->revoked_at !== null
                || $offer->attempts()->exists()
            ) {
                throw new LogicException('This approved-request offer cannot be marked as sent.');
            }

            $booking = $offer->booking()->lockForUpdate()->first();
            if (
                $booking === null
                || $booking->canceled_at !== null
                || $booking->income_paid
                || ! $this->matchesCurrentBooking($offer)
            ) {
                throw new LogicException('The approved booking changed before its payment offer could be sent.');
            }

            $offer->update([
                'sent_at' => $sentAt,
                'indicative_deadline_at' => $sentAt->copy()->addHours(
                    (int) ($offer->policy_snapshot['approved_payment_period_hours'] ?? 48),
                ),
            ]);
            $booking->update(['confirmation_sent_at' => $sentAt]);

            return $offer->fresh();
        });
    }

    public function startAttempt(int $offerId): PaymentAttempt
    {
        return $this->availabilityLockService->synchronize(function () use ($offerId): PaymentAttempt {
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            $activeAttempt = $offer->attempts()
                ->whereIn('state', self::ACTIVE_ATTEMPT_STATES)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($offer->flow === PaymentOffer::FLOW_DIRECT) {
                if ($offer->hold_expires_at === null || $offer->hold_expires_at->isPast()) {
                    if ($activeAttempt?->state === PaymentAttempt::STATE_PROCESSING
                        || $activeAttempt?->state === PaymentAttempt::STATE_UNCERTAIN) {
                        return $activeAttempt;
                    }

                    throw new PaymentCheckoutUnavailable('The direct-payment hold has expired.');
                }

                if ($offer->availability_block_id === null) {
                    throw new LogicException('The direct-payment availability hold is missing.');
                }
            } elseif ($offer->flow === PaymentOffer::FLOW_APPROVED_REQUEST) {
                if ($offer->sent_at === null || ! $this->matchesCurrentBooking($offer)) {
                    throw new PaymentCheckoutUnavailable('The approved booking no longer matches its payment offer.');
                }
            } else {
                throw new LogicException('Unsupported payment offer flow.');
            }

            if ($activeAttempt !== null) {
                if (
                    $activeAttempt->state === PaymentAttempt::STATE_CREATED
                    && ! $this->assertOfferAvailability($offer)
                ) {
                    throw ValidationException::withMessages([
                        'checkin' => __('app.booking_dates_unavailable'),
                    ]);
                }

                return $activeAttempt;
            }

            if ($offer->state !== PaymentOffer::STATE_OPEN) {
                throw new PaymentCheckoutUnavailable('A payment attempt can only start for an open offer.');
            }

            if (! $this->assertOfferAvailability($offer)) {
                throw ValidationException::withMessages([
                    'checkin' => __('app.booking_dates_unavailable'),
                ]);
            }

            $attemptNumber = $offer->attempts()->count() + 1;
            $provider = $this->paymentGateway->providerName();

            return PaymentAttempt::create([
                'payment_offer_id' => $offer->id,
                'provider' => $provider,
                'state' => PaymentAttempt::STATE_CREATED,
                'provider_idempotency_key' => hash('sha256', "{$provider}:offer:{$offer->id}:attempt:{$attemptNumber}"),
                'livemode' => $this->paymentGateway->isLiveMode(),
                'amount_cents' => $offer->amount_cents,
                'currency' => $offer->currency,
                'checkout_expires_at' => $offer->hold_expires_at,
                'provider_snapshot' => ['checkout_creation_started' => false],
            ]);
        });
    }

    public function findByPublicToken(string $token): PaymentOffer
    {
        return PaymentOffer::query()
            ->where('public_token_hash', hash('sha256', $token))
            ->firstOrFail();
    }

    public function markAttemptOpen(
        int $attemptId,
        string $checkoutSessionId,
        DateTimeInterface $expiresAt,
        ?string $paymentId = null,
    ): PaymentAttempt {
        if ($checkoutSessionId === '' || mb_strlen($checkoutSessionId) > 255) {
            throw new LogicException('A valid provider checkout session ID is required.');
        }

        return $this->availabilityLockService->synchronize(function () use (
            $attemptId,
            $checkoutSessionId,
            $expiresAt,
            $paymentId,
        ): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if (in_array($attempt->state, [
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_PAID,
            ], true)
                && $attempt->provider_checkout_session_id === $checkoutSessionId) {
                return $attempt;
            }

            if (! in_array($attempt->state, [PaymentAttempt::STATE_CREATED, PaymentAttempt::STATE_UNCERTAIN], true)) {
                throw new LogicException('Only a newly created attempt can be opened.');
            }

            $expiry = Carbon::instance($expiresAt);

            if ($expiry->isPast() || $expiry->gt(now()->addHours(24))) {
                throw new LogicException('A checkout session must expire within the supported provider window.');
            }

            $attempt->update([
                'state' => PaymentAttempt::STATE_OPEN,
                'provider_checkout_session_id' => $checkoutSessionId,
                'provider_payment_id' => $paymentId,
                'checkout_expires_at' => $expiry,
            ]);

            if ($offer->flow === PaymentOffer::FLOW_DIRECT) {
                $offer->update(['hold_expires_at' => $expiry]);
            }
            if ($offer->state === PaymentOffer::STATE_PROCESSING) {
                $offer->update(['state' => PaymentOffer::STATE_OPEN]);
            }

            return $attempt->fresh();
        });
    }

    public function markAttemptUncertain(int $attemptId, ?string $failureCode = null): PaymentAttempt
    {
        return $this->availabilityLockService->synchronize(function () use ($attemptId, $failureCode): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if (in_array($attempt->state, [PaymentAttempt::STATE_UNCERTAIN, PaymentAttempt::STATE_PROCESSING], true)) {
                return $attempt;
            }

            if (! in_array($attempt->state, [PaymentAttempt::STATE_CREATED, PaymentAttempt::STATE_OPEN], true)) {
                throw new LogicException('This payment attempt cannot become uncertain from its current state.');
            }

            $attempt->update([
                'state' => PaymentAttempt::STATE_UNCERTAIN,
                'processing_at' => now(),
                'failure_code' => $failureCode,
            ]);
            $offer->update(['state' => PaymentOffer::STATE_PROCESSING]);

            return $attempt->fresh();
        });
    }

    public function claimCheckoutCreation(int $attemptId): bool
    {
        return $this->availabilityLockService->synchronize(function () use ($attemptId): bool {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);
            $snapshot = $attempt->provider_snapshot ?? [];
            if (
                $attempt->state !== PaymentAttempt::STATE_CREATED
                || ($snapshot['checkout_creation_started'] ?? false)
                || $offer->state !== PaymentOffer::STATE_OPEN
                || $offer->revoked_at !== null
                || ($offer->flow === PaymentOffer::FLOW_DIRECT
                    && ($offer->hold_expires_at === null || $offer->hold_expires_at->isPast()))
            ) {
                return false;
            }

            $snapshot['checkout_creation_started'] = true;
            $attempt->update(['provider_snapshot' => $snapshot]);

            return true;
        });
    }

    public function recordUncertainSession(int $attemptId, string $sessionId): PaymentAttempt
    {
        if ($sessionId === '' || mb_strlen($sessionId) > 255) {
            throw new LogicException('A valid provider checkout session ID is required.');
        }

        return $this->availabilityLockService->synchronize(function () use ($attemptId, $sessionId): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);
            if ($attempt->provider_checkout_session_id !== null && $attempt->provider_checkout_session_id !== $sessionId) {
                throw new LogicException('The payment attempt already has a different provider session.');
            }
            if (! in_array($attempt->state, [PaymentAttempt::STATE_CREATED, PaymentAttempt::STATE_UNCERTAIN], true)) {
                throw new LogicException('This payment attempt cannot record an uncertain session.');
            }

            $attempt->update([
                'provider_checkout_session_id' => $sessionId,
                'state' => PaymentAttempt::STATE_UNCERTAIN,
                'processing_at' => now(),
            ]);
            $offer->update(['state' => PaymentOffer::STATE_PROCESSING]);

            return $attempt->fresh();
        });
    }

    public function markAttemptExpired(int $attemptId): PaymentAttempt
    {
        return $this->availabilityLockService->synchronize(function () use ($attemptId): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if ($attempt->state === PaymentAttempt::STATE_EXPIRED) {
                return $attempt;
            }

            if (! in_array($attempt->state, [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_UNCERTAIN,
            ], true)) {
                throw new LogicException('Only a non-processing checkout can be marked expired.');
            }

            $attempt->update([
                'state' => PaymentAttempt::STATE_EXPIRED,
                'last_reconciled_at' => now(),
            ]);
            $this->reopenOfferIfNoActiveAttempts($offer);

            return $attempt->fresh();
        });
    }

    public function markAttemptProcessing(int $attemptId): PaymentAttempt
    {
        return $this->availabilityLockService->synchronize(function () use ($attemptId): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if ($attempt->state === PaymentAttempt::STATE_PROCESSING || $attempt->state === PaymentAttempt::STATE_PAID) {
                return $attempt;
            }

            if (! in_array($attempt->state, [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_UNCERTAIN,
            ], true)) {
                throw new LogicException('This payment attempt cannot enter processing from its current state.');
            }

            $attempt->update([
                'state' => PaymentAttempt::STATE_PROCESSING,
                'processing_at' => now(),
            ]);
            $offer->update(['state' => PaymentOffer::STATE_PROCESSING]);

            return $attempt->fresh();
        });
    }

    public function markAttemptFailed(int $attemptId, ?string $failureCode = null): PaymentAttempt
    {
        return $this->availabilityLockService->synchronize(function () use ($attemptId, $failureCode): PaymentAttempt {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if ($attempt->state === PaymentAttempt::STATE_FAILED) {
                return $attempt;
            }

            if (! in_array($attempt->state, [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_UNCERTAIN,
            ], true)) {
                throw new LogicException('A processing or terminal payment attempt requires reconciliation.');
            }

            $attempt->update([
                'state' => PaymentAttempt::STATE_FAILED,
                'failed_at' => now(),
                'failure_code' => $failureCode,
            ]);
            $this->reopenOfferIfNoActiveAttempts($offer);

            return $attempt->fresh();
        });
    }

    public function cancelOffer(int $offerId): PaymentOffer
    {
        return $this->availabilityLockService->synchronize(function () use ($offerId): PaymentOffer {
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();

            if ($offer->state === PaymentOffer::STATE_CANCELLED) {
                return $offer;
            }

            if (in_array($offer->state, [
                PaymentOffer::STATE_PAID,
                PaymentOffer::STATE_EXPIRED,
                PaymentOffer::STATE_CONFLICT,
            ], true)) {
                throw new LogicException('A paid, expired, or conflicted offer cannot be cancelled.');
            }

            $attempts = $offer->attempts()->lockForUpdate()->get();

            if ($this->hasUnresolvedSuccess($attempts->modelKeys()) || $attempts->contains(fn (PaymentAttempt $attempt): bool => in_array(
                $attempt->state,
                [
                    PaymentAttempt::STATE_OPEN,
                    PaymentAttempt::STATE_PROCESSING,
                    PaymentAttempt::STATE_UNCERTAIN,
                ],
                true,
            ) || ($attempt->state === PaymentAttempt::STATE_CREATED
                && ($attempt->provider_snapshot['checkout_creation_started'] ?? null) !== false))) {
                throw new LogicException('An open or uncertain payment attempt must be reconciled before cancellation.');
            }

            foreach ($attempts->where('state', PaymentAttempt::STATE_CREATED) as $attempt) {
                $attempt->update(['state' => PaymentAttempt::STATE_CANCELLED]);
            }

            if ($offer->flow === PaymentOffer::FLOW_DIRECT && $offer->availability_block_id !== null) {
                AvailabilityBlock::query()->whereKey($offer->availability_block_id)->delete();
            }

            $offer->update([
                'state' => PaymentOffer::STATE_CANCELLED,
                'revoked_at' => now(),
            ]);

            return $offer->fresh();
        });
    }

    public function cancelApprovedBooking(
        int $bookingId,
        int $actorUserId,
        bool $confirmPaymentRisk = false,
    ): ApprovedBookingCancellationOutcome {
        $preparation = $this->availabilityLockService->synchronize(function () use (
            $bookingId,
            $confirmPaymentRisk,
        ): array|ApprovedBookingCancellationOutcome {
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            $offers = PaymentOffer::query()
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->get();
            if (
                $booking->canceled_at !== null
                && $offers->every(fn (PaymentOffer $offer): bool => $offer->state === PaymentOffer::STATE_CANCELLED)
            ) {
                $attemptsRemain = PaymentAttempt::query()
                    ->whereIn('payment_offer_id', $offers->modelKeys())
                    ->whereIn('state', self::ACTIVE_ATTEMPT_STATES)
                    ->exists();

                return $attemptsRemain
                    ? ApprovedBookingCancellationOutcome::CANCELLED_WITH_PAYMENT_RISK
                    : ApprovedBookingCancellationOutcome::CANCELLED;
            }

            $attemptsToExpire = [];
            $attemptStates = [];
            $unclaimedAttempts = [];
            $riskAttemptIds = [];

            foreach ($offers as $offer) {
                if ($offer->state === PaymentOffer::STATE_CONFLICT) {
                    return ApprovedBookingCancellationOutcome::BLOCKED;
                }

                $attempts = $offer->attempts()->lockForUpdate()->get();
                if ($this->hasUnresolvedSuccess($attempts->modelKeys())) {
                    return ApprovedBookingCancellationOutcome::BLOCKED;
                }
                if (
                    $offer->state === PaymentOffer::STATE_PROCESSING
                    && ! $attempts->contains(fn (PaymentAttempt $attempt): bool => in_array(
                        $attempt->state,
                        self::ACTIVE_ATTEMPT_STATES,
                        true,
                    ))
                ) {
                    return ApprovedBookingCancellationOutcome::BLOCKED;
                }
                if (
                    $offer->state === PaymentOffer::STATE_PAID
                    && $attempts->contains(fn (PaymentAttempt $attempt): bool => in_array(
                        $attempt->state,
                        self::ACTIVE_ATTEMPT_STATES,
                        true,
                    ))
                ) {
                    return ApprovedBookingCancellationOutcome::BLOCKED;
                }

                foreach ($attempts as $attempt) {
                    $attemptStates[$attempt->id] = $attempt->state;
                    if ($attempt->state === PaymentAttempt::STATE_PAID) {
                        if ($offer->state !== PaymentOffer::STATE_PAID) {
                            return ApprovedBookingCancellationOutcome::BLOCKED;
                        }

                        continue;
                    }

                    if (! in_array($attempt->state, self::ACTIVE_ATTEMPT_STATES, true)) {
                        continue;
                    }

                    $snapshot = $attempt->provider_snapshot ?? [];
                    $unclaimedCreation = $attempt->state === PaymentAttempt::STATE_CREATED
                        && ($snapshot['checkout_creation_started'] ?? null) === false
                        && $attempt->provider_checkout_session_id === null;
                    if ($unclaimedCreation) {
                        $unclaimedAttempts[] = $attempt->id;

                        continue;
                    }

                    $isPotentiallyInFlight = in_array($attempt->state, [
                        PaymentAttempt::STATE_PROCESSING,
                        PaymentAttempt::STATE_UNCERTAIN,
                    ], true) || (
                        $attempt->provider_checkout_session_id === null
                        && ! $unclaimedCreation
                    );
                    if ($isPotentiallyInFlight && ! $confirmPaymentRisk) {
                        return ApprovedBookingCancellationOutcome::CONFIRMATION_REQUIRED;
                    }

                    if ($attempt->provider_checkout_session_id !== null) {
                        $attemptsToExpire[$attempt->id] = $attempt;
                    } else {
                        $riskAttemptIds[] = $attempt->id;
                    }
                }
            }

            foreach ($unclaimedAttempts as $attemptId) {
                PaymentAttempt::query()->whereKey($attemptId)->update([
                    'state' => PaymentAttempt::STATE_CANCELLED,
                ]);
            }

            foreach ($attemptsToExpire as $attempt) {
                $attempt->update([
                    'state' => PaymentAttempt::STATE_PROCESSING,
                    'processing_at' => now(),
                    'failure_code' => self::OWNER_CANCELLATION_PENDING,
                ]);
                $offers->firstWhere('id', $attempt->payment_offer_id)?->update([
                    'state' => PaymentOffer::STATE_PROCESSING,
                ]);
                $attemptsToExpire[$attempt->id] = $attempt->fresh();
            }

            foreach ($riskAttemptIds as $attemptId) {
                $attempt = PaymentAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
                $attempt->update(['failure_code' => self::OWNER_CANCELLATION_PENDING]);
                $offers->firstWhere('id', $attempt->payment_offer_id)?->update([
                    'state' => PaymentOffer::STATE_PROCESSING,
                ]);
            }

            return [
                'attempts_to_expire' => $attemptsToExpire,
                'attempt_states' => $attemptStates,
            ];
        });

        if ($preparation instanceof ApprovedBookingCancellationOutcome) {
            return $preparation;
        }

        $providerResults = [];
        $confirmedStatuses = [];
        foreach ($preparation['attempts_to_expire'] as $attempt) {
            try {
                $status = $this->paymentGateway->expireCheckout($attempt);
            } catch (PaymentGatewayException $exception) {
                Log::warning('Owner requested cancellation while the Stripe payment status is uncertain.', [
                    'booking_id' => $bookingId,
                    'payment_offer_id' => $attempt->payment_offer_id,
                    'payment_attempt_id' => $attempt->id,
                    'provider_code' => $exception->providerCode,
                ]);
                $providerResults[$attempt->id] = 'unavailable';
                if (! $confirmPaymentRisk) {
                    return ApprovedBookingCancellationOutcome::CONFIRMATION_REQUIRED;
                }

                continue;
            }

            if ($status === PaymentStatus::SUCCEEDED) {
                return ApprovedBookingCancellationOutcome::PAYMENT_SUCCEEDED;
            }

            $providerResults[$attempt->id] = $status->value;
            if (in_array($status, [
                PaymentStatus::EXPIRED,
                PaymentStatus::FAILED,
                PaymentStatus::CANCELLED,
            ], true)) {
                $confirmedStatuses[$attempt->id] = $status;
            } elseif (! $confirmPaymentRisk) {
                return ApprovedBookingCancellationOutcome::CONFIRMATION_REQUIRED;
            }
        }

        return $this->availabilityLockService->synchronize(function () use (
            $bookingId,
            $actorUserId,
            $confirmPaymentRisk,
            $preparation,
            $providerResults,
            $confirmedStatuses,
        ): ApprovedBookingCancellationOutcome {
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            $offers = PaymentOffer::query()
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->get();
            $attempts = PaymentAttempt::query()
                ->whereIn('payment_offer_id', $offers->modelKeys())
                ->lockForUpdate()
                ->get();

            if ($this->hasUnresolvedSuccess($attempts->modelKeys())) {
                return ApprovedBookingCancellationOutcome::BLOCKED;
            }
            if ($attempts->contains(fn (PaymentAttempt $attempt): bool => (
                $attempt->state === PaymentAttempt::STATE_PAID
                && ($preparation['attempt_states'][$attempt->id] ?? null) !== PaymentAttempt::STATE_PAID
            ))) {
                return ApprovedBookingCancellationOutcome::PAYMENT_SUCCEEDED;
            }

            foreach ($confirmedStatuses as $attemptId => $status) {
                $attempt = $attempts->firstWhere('id', $attemptId);
                $offer = $attempt === null ? null : $offers->firstWhere('id', $attempt->payment_offer_id);
                if (
                    $attempt === null
                    || $offer === null
                    || $attempt->state === PaymentAttempt::STATE_PAID
                    || $offer->state === PaymentOffer::STATE_PAID
                    || $offer->state === PaymentOffer::STATE_CONFLICT
                ) {
                    return ApprovedBookingCancellationOutcome::BLOCKED;
                }

                $attempt->update([
                    'state' => $status === PaymentStatus::FAILED
                        ? PaymentAttempt::STATE_FAILED
                        : PaymentAttempt::STATE_EXPIRED,
                    'failed_at' => $status === PaymentStatus::FAILED ? now() : $attempt->failed_at,
                    'last_reconciled_at' => now(),
                    'failure_code' => null,
                ]);
            }

            $riskRemains = false;
            $auditAttempts = [];
            foreach ($attempts as $attempt) {
                $beforeState = $preparation['attempt_states'][$attempt->id] ?? $attempt->state;
                $auditAttempts[] = [
                    'attempt_id' => $attempt->id,
                    'state_before_cancellation' => $beforeState,
                    'state_after_cancellation' => $attempt->state,
                    'provider_status' => $providerResults[$attempt->id] ?? null,
                ];
                $riskRemains = $riskRemains || in_array($attempt->state, self::ACTIVE_ATTEMPT_STATES, true);
            }

            foreach ($offers as $offer) {
                if (in_array($offer->state, [
                    PaymentOffer::STATE_PAID,
                    PaymentOffer::STATE_CONFLICT,
                    PaymentOffer::STATE_EXPIRED,
                ], true)) {
                    continue;
                }

                $offerAttempts = $attempts->where('payment_offer_id', $offer->id);
                $offer->update([
                    'state' => PaymentOffer::STATE_CANCELLED,
                    'revoked_at' => $offer->revoked_at ?? now(),
                    'cancellation_confirmed_by' => $actorUserId,
                    'cancellation_confirmed_at' => now(),
                    'cancellation_snapshot' => [
                        'risk_confirmed' => $confirmPaymentRisk,
                        'risk_remains' => $riskRemains,
                        'attempts' => $auditAttempts,
                        'offer_state_before_cancellation' => $offer->getOriginal('state'),
                        'attempts_for_offer' => $offerAttempts->modelKeys(),
                    ],
                ]);
            }

            if ($booking->canceled_at === null) {
                $booking->update(['canceled_at' => now()]);
            }

            return $riskRemains
                ? ApprovedBookingCancellationOutcome::CANCELLED_WITH_PAYMENT_RISK
                : ApprovedBookingCancellationOutcome::CANCELLED;
        });
    }

    public function releaseExpiredDirectHold(int $offerId, bool $providerConfirmsNoPayment): bool
    {
        return $this->availabilityLockService->synchronize(function () use ($offerId, $providerConfirmsNoPayment): bool {
            $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();

            if (
                $offer->flow !== PaymentOffer::FLOW_DIRECT
                || $offer->hold_expires_at === null
                || $offer->hold_expires_at->isFuture()
                || in_array($offer->state, [
                    PaymentOffer::STATE_PAID,
                    PaymentOffer::STATE_CANCELLED,
                    PaymentOffer::STATE_EXPIRED,
                    PaymentOffer::STATE_CONFLICT,
                ], true)
            ) {
                return false;
            }

            $attempts = $offer->attempts()->lockForUpdate()->get();

            if ($attempts->contains(fn (PaymentAttempt $attempt): bool => $attempt->state === PaymentAttempt::STATE_PAID)) {
                return false;
            }

            if ($this->hasUnresolvedSuccess($attempts->modelKeys())) {
                return false;
            }

            $unresolvedAttempts = $attempts->filter(fn (PaymentAttempt $attempt): bool => in_array($attempt->state, [
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_UNCERTAIN,
            ], true) || ($attempt->state === PaymentAttempt::STATE_CREATED
                && ($attempt->provider_snapshot['checkout_creation_started'] ?? null) !== false));

            if ($unresolvedAttempts->isNotEmpty() && ! $providerConfirmsNoPayment) {
                return false;
            }

            foreach ($attempts->whereIn('state', [
                PaymentAttempt::STATE_CREATED,
                PaymentAttempt::STATE_OPEN,
                PaymentAttempt::STATE_PROCESSING,
                PaymentAttempt::STATE_UNCERTAIN,
            ]) as $attempt) {
                $attempt->update([
                    'state' => PaymentAttempt::STATE_EXPIRED,
                    'last_reconciled_at' => now(),
                ]);
            }

            if ($offer->availability_block_id !== null) {
                AvailabilityBlock::query()->whereKey($offer->availability_block_id)->delete();
            }

            $offer->update([
                'state' => PaymentOffer::STATE_EXPIRED,
                'revoked_at' => now(),
            ]);

            return true;
        });
    }

    public function finalizeVerifiedPayment(
        int $attemptId,
        int $amountCents,
        string $currency,
        DateTimeInterface $paidAt,
    ): ?Booking {
        return $this->availabilityLockService->synchronize(function () use ($attemptId, $amountCents, $currency, $paidAt): ?Booking {
            [$offer, $attempt] = $this->lockOfferAndAttempt($attemptId);

            if (
                $amountCents !== $offer->amount_cents
                || $amountCents !== $attempt->amount_cents
                || strtoupper($currency) !== $offer->currency
                || strtoupper($currency) !== $attempt->currency
            ) {
                throw new LogicException('The verified payment does not match the authorized offer amount and currency.');
            }

            if ($attempt->state === PaymentAttempt::STATE_PAID) {
                return $offer->booking_id === null ? null : Booking::withTrashed()->find($offer->booking_id);
            }

            $paidAt = Carbon::instance($paidAt)->setTimezone(config('app.timezone'));
            $previousAttemptState = $attempt->state;
            $attempt->update([
                'state' => PaymentAttempt::STATE_PAID,
                'paid_at' => $paidAt,
            ]);

            if (in_array($previousAttemptState, [
                PaymentAttempt::STATE_FAILED,
                PaymentAttempt::STATE_CANCELLED,
                PaymentAttempt::STATE_EXPIRED,
            ], true)) {
                $offer->update([
                    'state' => PaymentOffer::STATE_CONFLICT,
                    'completed_at' => now(),
                ]);

                return null;
            }

            if (
                $offer->revoked_at !== null
                || ($offer->state !== PaymentOffer::STATE_OPEN
                && $offer->state !== PaymentOffer::STATE_PROCESSING
                )
            ) {
                $offer->update([
                    'state' => PaymentOffer::STATE_CONFLICT,
                    'completed_at' => now(),
                ]);

                return null;
            }

            if ($this->externalCalendarConflictService->recordForOffer($offer, $attempt)) {
                $offer->update([
                    'state' => PaymentOffer::STATE_CONFLICT,
                    'completed_at' => now(),
                ]);

                return null;
            }

            if (! $this->assertOfferAvailability($offer)) {
                $offer->update([
                    'state' => PaymentOffer::STATE_CONFLICT,
                    'completed_at' => now(),
                ]);

                return null;
            }

            if ($offer->flow === PaymentOffer::FLOW_DIRECT) {
                $block = $offer->availability_block_id === null
                    ? null
                    : AvailabilityBlock::query()->whereKey($offer->availability_block_id)->lockForUpdate()->first();

                if ($block === null || $block->reason !== 'pending_payment') {
                    $offer->update([
                        'state' => PaymentOffer::STATE_CONFLICT,
                        'completed_at' => now(),
                    ]);

                    return null;
                }

                $guest = $offer->guest_snapshot ?? [];
                $person = $this->bookingCreationService->findOrCreatePerson([
                    'first_name' => $guest['first_name'],
                    'last_name' => $guest['last_name'],
                    'email' => $guest['email'] ?? null,
                    'phone' => $guest['phone'] ?? null,
                ], (bool) ($guest['newsletter'] ?? false));
                $price = $offer->price_snapshot ?? [];

                $booking = Booking::create([
                    'person_id' => $person->id,
                    'checkin' => $offer->checkin,
                    'checkout' => $offer->checkout,
                    'adults' => $guest['adults'],
                    'children' => $guest['children'] ?? 0,
                    'babies' => $guest['babies'] ?? 0,
                    'pets' => $guest['pets'] ?? 0,
                    'source' => 'direct',
                    'locale' => $offer->locale,
                    'notes' => $guest['message'] ?? null,
                    'income_amount' => $this->centsToAmount($offer->amount_cents),
                    'income_paid' => true,
                    'income_paid_at' => $paidAt->toDateString(),
                    'income_includes_cleaning' => true,
                    'income_includes_linen' => true,
                    'income_includes_parking' => false,
                    'parking_paid' => false,
                    'cleaning_amount' => $this->centsToAmount($price['cleaning_cents'] ?? null),
                    'linen_amount' => $this->centsToAmount($price['linen_cents'] ?? null),
                    'parking_amount' => ($price['parking_requested'] ?? false)
                        ? $this->centsToAmount($price['parking_cents'] ?? null)
                        : null,
                    'cleaning_tax' => true,
                    'linen_tax' => true,
                    'income_tax' => true,
                ]);

                $block->update([
                    'reason' => 'booked',
                    'booking_id' => $booking->id,
                ]);
            } elseif ($offer->flow === PaymentOffer::FLOW_APPROVED_REQUEST) {
                $booking = $offer->booking_id === null
                    ? null
                    : Booking::query()->whereKey($offer->booking_id)->lockForUpdate()->first();

                if (
                    $booking === null
                    || $booking->canceled_at !== null
                    || $booking->checkin->toDateString() !== $offer->checkin->toDateString()
                    || $booking->checkout->toDateString() !== $offer->checkout->toDateString()
                    || $this->amountToCents($booking->income_amount) !== $offer->amount_cents
                ) {
                    $offer->update([
                        'state' => PaymentOffer::STATE_CONFLICT,
                        'completed_at' => now(),
                    ]);

                    return null;
                }

                $booking->update([
                    'income_paid' => true,
                    'income_paid_at' => $paidAt->toDateString(),
                ]);
            } else {
                throw new LogicException('Unsupported payment offer flow.');
            }

            $offer->update([
                'state' => PaymentOffer::STATE_PAID,
                'booking_id' => $booking->id,
                'completed_at' => now(),
            ]);
            $this->queueVerifiedPaymentNotifications($offer, $attempt, $booking);

            return $booking;
        });
    }

    private function queueVerifiedPaymentNotifications(
        PaymentOffer $offer,
        PaymentAttempt $attempt,
        Booking $booking,
    ): void {
        $booking->loadMissing('person');
        $locale = in_array($offer->locale, (array) config('routes.locales', []), true)
            ? $offer->locale
            : 'it';

        $this->queueFinalPaymentEmail(
            'stripe_guest_confirmation',
            $booking->person?->email,
            $offer,
            $attempt,
            $booking,
            ['locale' => $locale],
        );

        $paidAt = $attempt->paid_at?->copy()->setTimezone(config('app.timezone'))?->format('d/m/Y H:i') ?? 'non disponibile';
        $ownerMessage = implode("\n", [
            'Pagamento Stripe verificato per la prenotazione #'.$booking->id.'.',
            'Ospite: '.$booking->person?->full_name,
            'Soggiorno: '.$booking->checkin->format('d/m/Y').' – '.$booking->checkout->format('d/m/Y').'.',
            'Importo casa pagato online: € '.number_format($offer->amount_cents / 100, 2, ',', '.').'.',
            'Pagamento registrato il '.$paidAt.'.',
            'Apri la prenotazione: '.route('admin.bookings.show', $booking),
        ]);
        $this->queueFinalPaymentEmail(
            'stripe_owner_notice',
            User::paymentOwner()?->email,
            $offer,
            $attempt,
            $booking,
            [
                'subject' => 'Pagamento Stripe verificato — La Caracola',
                'message' => $ownerMessage,
                'locale' => $locale,
            ],
        );

        User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'host_keeper'))
            ->whereNotNull('email')
            ->orderBy('id')
            ->pluck('email')
            ->filter(fn (mixed $email): bool => is_string($email) && trim($email) !== '')
            ->unique()
            ->each(fn (string $email) => $this->queueFinalPaymentEmail(
                'stripe_host_keeper_summary',
                $email,
                $offer,
                $attempt,
                $booking,
                ['locale' => $locale],
            ));
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function queueFinalPaymentEmail(
        string $type,
        ?string $recipient,
        PaymentOffer $offer,
        PaymentAttempt $attempt,
        Booking $booking,
        array $payload,
    ): void {
        $recipient = $recipient === null ? null : trim($recipient);
        $recipient = $recipient === '' ? null : $recipient;
        $recipientKey = $recipient === null ? 'missing' : mb_strtolower($recipient);
        $idempotencyKey = 'stripe-final:'.hash(
            'sha256',
            implode(':', [(string) $attempt->id, $type, $recipientKey]),
        );

        PaymentNotificationOutbox::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'payment_offer_id' => $offer->id,
                'payment_attempt_id' => $attempt->id,
                'booking_id' => $booking->id,
                'notification_type' => $type,
                'channel' => 'email',
                'recipient' => $recipient,
                'state' => 'pending',
                'payload' => $payload,
                'available_at' => now(),
            ],
        );
    }

    /**
     * @return array{PaymentOffer, PaymentAttempt}
     */
    private function lockOfferAndAttempt(int $attemptId): array
    {
        $offerId = PaymentAttempt::query()->whereKey($attemptId)->value('payment_offer_id');

        if ($offerId === null) {
            throw new LogicException('The payment attempt does not exist.');
        }

        $offer = PaymentOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
        $attempt = PaymentAttempt::query()
            ->whereKey($attemptId)
            ->where('payment_offer_id', $offer->id)
            ->lockForUpdate()
            ->firstOrFail();

        return [$offer, $attempt];
    }

    /** @param list<int> $attemptIds */
    private function hasUnresolvedSuccess(array $attemptIds): bool
    {
        return PaymentEventInbox::query()
            ->whereIn('payment_attempt_id', $attemptIds)
            ->whereIn('state', ['received', 'review'])
            ->where('normalized_payload->status', PaymentStatus::SUCCEEDED->value)
            ->exists();
    }

    private function assertOfferAvailability(PaymentOffer $offer): bool
    {
        return $this->availabilityService->isAvailable(
            $offer->checkin->toDateString(),
            $offer->checkout->toDateString(),
            ignoreBookingId: $offer->booking_id,
            ignoreBlockId: $offer->availability_block_id,
        );
    }

    public function matchesCurrentBooking(PaymentOffer $offer): bool
    {
        if ($offer->flow !== PaymentOffer::FLOW_APPROVED_REQUEST) {
            return true;
        }

        $booking = $offer->booking_id === null
            ? null
            : Booking::query()->whereKey($offer->booking_id)->first();

        return $booking !== null
            && $booking->canceled_at === null
            && $booking->checkin->toDateString() === $offer->checkin->toDateString()
            && $booking->checkout->toDateString() === $offer->checkout->toDateString()
            && $this->amountToCents($booking->income_amount) === $offer->amount_cents;
    }

    private function reopenOfferIfNoActiveAttempts(PaymentOffer $offer): void
    {
        if (
            $offer->state === PaymentOffer::STATE_PROCESSING
            && ! $offer->attempts()->whereIn('state', self::ACTIVE_ATTEMPT_STATES)->exists()
        ) {
            $offer->update(['state' => PaymentOffer::STATE_OPEN]);
        }
    }

    private function centsToAmount(?int $cents): ?string
    {
        return $cents === null ? null : number_format($cents / 100, 2, '.', '');
    }

    private function amountToCents(mixed $amount): ?int
    {
        return $amount === null ? null : (int) round((float) $amount * 100);
    }
}
