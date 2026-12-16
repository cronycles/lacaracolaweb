<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\PaymentOffer;
use App\Models\PricingRule;
use App\Models\Setting;
use App\Services\PricingQuoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\Payments\FakePaymentGateway;
use Tests\TestCase;

class DirectBookingPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'apartment.booking.hide_price_from' => null,
            'apartment.booking.parking_fee_per_day' => 15,
            'services.stripe.key' => 'pk_test_direct_booking',
        ]);
        Setting::set('booking_mode', 'direct');
        Setting::set('stripe_enabled', '1');
        Setting::set('pricing_cleaning_fee', '100');
        Setting::set('pricing_linen_fee_per_person', '20');
        $this->app->instance(PaymentGatewayInterface::class, new FakePaymentGateway);
    }

    public function test_direct_mode_form_posts_to_payment_and_request_mode_keeps_legacy_action(): void
    {
        foreach (['it', 'en', 'fr', 'de'] as $locale) {
            $this->get(route($locale.'.home'))
                ->assertOk()
                ->assertSee('action="'.route($locale.'.booking.direct').'"', false)
                ->assertSee('data-direct-payment="true"', false)
                ->assertSee(__('app.booking_direct_submit', [], $locale));
        }

        Setting::set('booking_mode', 'form');

        $this->get(route('it.home'))
            ->assertOk()
            ->assertSee('action="'.route('it.booking.request').'"', false)
            ->assertSee('data-direct-payment="false"', false)
            ->assertSee(__('app.booking_submit'));
    }

    public function test_direct_submission_uses_server_price_and_creates_only_a_temporary_hold(): void
    {
        $this->addPricingRule(10, 12);
        $expectedQuote = app(PricingQuoteService::class)->calculate('2030-07-10', '2030-07-13', 2, true);

        $response = $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['total_cents' => 1, 'parking_requested' => '1']),
            ['User-Agent' => 'Direct booking test'],
        )->assertCreated()
            ->assertJsonStructure(['redirect_url'])
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $redirectUrl = $response->json('redirect_url');
        $token = basename((string) parse_url($redirectUrl, PHP_URL_PATH));
        $offer = PaymentOffer::query()->firstOrFail();

        $this->assertSame(route('it.payment.show', ['token' => $token]), $redirectUrl);
        $this->assertSame(64, strlen($token));
        $this->assertSame(PaymentOffer::FLOW_DIRECT, $offer->flow);
        $this->assertSame($expectedQuote['total_cents'], $offer->amount_cents);
        $this->assertSame($expectedQuote['total_cents'], $offer->price_snapshot['amount_cents']);
        $this->assertSame(hash('sha256', $token), $offer->public_token_hash);
        $this->assertSame('Direct booking test', $offer->consent_user_agent);
        $this->assertNotNull($offer->consent_ip_address);
        $this->assertNotNull($offer->consented_at);
        $this->assertGreaterThanOrEqual(30 * 60 - 2, $offer->hold_expires_at->timestamp - time());
        $this->assertLessThanOrEqual(30 * 60, $offer->hold_expires_at->timestamp - time());
        $this->assertSame(0, Booking::query()->count());
        $this->assertSame(0, BookingRequest::query()->count());
        $this->assertDatabaseCount('payment_attempts', 0);
        $this->assertTrue(AvailabilityBlock::query()
            ->where('reason', 'pending_payment')
            ->whereDate('start_date', '2030-07-10')
            ->whereDate('end_date', '2030-07-13')
            ->exists());
        $this->get($redirectUrl)
            ->assertOk()
            ->assertSee(__('app.payment_checkout_title'));
    }

    public function test_direct_holds_use_the_configured_duration_for_new_offers_only(): void
    {
        $this->addPricingRule(10, 12);
        $this->addPricingRule(20, 22);

        $this->postJson(route('it.booking.direct'), $this->bookingInput())
            ->assertCreated();
        $firstOffer = PaymentOffer::query()->firstOrFail();
        $firstExpiry = $firstOffer->hold_expires_at->timestamp;
        $this->assertGreaterThanOrEqual(30 * 60 - 2, $firstExpiry - time());
        $this->assertLessThanOrEqual(30 * 60, $firstExpiry - time());

        Setting::set('stripe_direct_hold_minutes', '45');
        $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['checkin' => '2030-07-20', 'checkout' => '2030-07-23']),
        )->assertCreated();

        $secondOffer = PaymentOffer::query()->whereKeyNot($firstOffer->id)->firstOrFail();
        $this->assertSame($firstExpiry, $firstOffer->fresh()->hold_expires_at->timestamp);
        $this->assertGreaterThanOrEqual(45 * 60 - 2, $secondOffer->hold_expires_at->timestamp - time());
        $this->assertLessThanOrEqual(45 * 60, $secondOffer->hold_expires_at->timestamp - time());
    }

    public function test_direct_submission_rejects_missing_consent_capacity_and_stay_limits(): void
    {
        $this->addPricingRule(10, 12);
        $withoutConsent = $this->bookingInput();
        unset($withoutConsent['accepted_terms']);

        $this->postJson(route('it.booking.direct'), $withoutConsent)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accepted_terms');

        $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['adults' => 6, 'children' => 1]),
        )->assertUnprocessable()
            ->assertJsonValidationErrors('children');

        $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['checkout' => '2030-07-12']),
        )->assertUnprocessable()
            ->assertJsonValidationErrors('checkout')
            ->assertJsonPath('errors.checkout.0', __('app.error_min_nights', ['nights' => 3]));

        $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['checkout' => '2030-08-08']),
        )->assertUnprocessable()
            ->assertJsonValidationErrors('checkout')
            ->assertJsonPath('errors.checkout.0', __('app.error_max_nights', ['nights' => 28]));

        $this->assertDatabaseCount('payment_offers', 0);
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    public function test_direct_submission_rejects_unpriced_or_unavailable_dates_without_creating_a_hold(): void
    {
        $this->addPricingRule(10, 12);

        $this->postJson(
            route('it.booking.direct'),
            $this->bookingInput(['checkin' => '2030-08-01', 'checkout' => '2030-08-04']),
        )->assertUnprocessable()
            ->assertJsonValidationErrors('checkin');

        AvailabilityBlock::create([
            'start_date' => '2030-07-10',
            'end_date' => '2030-07-13',
            'reason' => 'owner',
        ]);

        $this->postJson(route('it.booking.direct'), $this->bookingInput())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkin');

        $this->assertDatabaseCount('payment_offers', 0);
        $this->assertDatabaseCount('availability_blocks', 1);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_overlapping_direct_submissions_create_only_one_offer_and_hold(): void
    {
        $this->addPricingRule(10, 12);

        $this->postJson(route('it.booking.direct'), $this->bookingInput())
            ->assertCreated();
        $this->postJson(route('it.booking.direct'), $this->bookingInput())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkin');

        $this->assertDatabaseCount('payment_offers', 1);
        $this->assertDatabaseCount('availability_blocks', 1);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_direct_mode_does_not_accept_legacy_owner_approved_requests(): void
    {
        $this->postJson(route('it.booking.request'), $this->bookingInput())
            ->assertNotFound();

        $this->assertDatabaseCount('booking_requests', 0);
        $this->assertDatabaseCount('payment_offers', 0);
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    private function addPricingRule(int $startDay, int $endDay): void
    {
        PricingRule::create([
            'start_month' => 7,
            'start_day' => $startDay,
            'end_month' => 7,
            'end_day' => $endDay,
            'price_per_night' => 10000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingInput(array $overrides = []): array
    {
        return array_merge([
            'checkin' => '2030-07-10',
            'checkout' => '2030-07-13',
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone' => '333 1234567',
            'phone_prefix' => '+39',
            'accepted_terms' => '1',
            'parking_requested' => '0',
            'newsletter' => '0',
        ], $overrides);
    }
}
