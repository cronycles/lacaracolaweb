<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\PricingRule;
use App\Models\Setting;
use App\Services\Payments\GatewayCheckoutSession;
use App\Services\Payments\GatewayPaymentSnapshot;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentOfferService;
use App\Services\Payments\PaymentStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fakes\Payments\FakePaymentGateway;
use Tests\TestCase;

class PaymentCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'apartment.booking.hide_price_from' => null,
            'apartment.booking.parking_fee_per_day' => 15,
            'services.stripe.key' => 'pk_test_payment_checkout',
        ]);
        Setting::set('stripe_enabled', '1');
        Setting::set('pricing_cleaning_fee', '100');
        Setting::set('pricing_linen_fee_per_person', '20');

        $this->gateway = new FakePaymentGateway;
        $this->app->instance(PaymentGatewayInterface::class, $this->gateway);
    }

    public function test_private_localized_checkout_uses_only_the_hashed_offer_token(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer(
            $this->directInput(),
            '203.0.113.12',
            'Checkout test',
        );
        $offer = $created['offer'];
        $url = route('it.payment.show', ['token' => $created['token']]);

        $response = $this->get($url.'?session_id=cs_untrusted_browser_value')
            ->assertOk()
            ->assertSee('lang="it"', false)
            ->assertSee(__('app.payment_checkout_title'))
            ->assertDontSee('cs_secret_fake_')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertDatabaseHas('payment_offers', [
            'id' => $offer->id,
            'public_token_hash' => hash('sha256', $created['token']),
        ]);
        $this->assertDatabaseMissing('payment_offers', [
            'id' => $offer->id,
            'public_token_hash' => $created['token'],
        ]);

        $this->get(route('en.payment.show', ['token' => $created['token']]))
            ->assertRedirect(route('it.payment.show', ['token' => $created['token']]))
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->get(route('it.payment.show', ['token' => str_repeat('x', 64)]))
            ->assertNotFound();
    }

    public function test_checkout_pending_and_confirmed_labels_are_localized_for_all_supported_locales(): void
    {
        foreach (['it', 'en', 'fr', 'de'] as $locale) {
            $created = $this->createApprovedOffer(locale: $locale);
            $url = route($locale.'.payment.show', ['token' => $created['token']]);

            $created['offer']->update(['state' => PaymentOffer::STATE_PROCESSING]);
            $this->get($url)
                ->assertOk()
                ->assertSee(__('app.payment_checkout_pending', [], $locale));

            $created['offer']->update(['state' => PaymentOffer::STATE_PAID]);
            $this->get($url)
                ->assertOk()
                ->assertSee(__('app.payment_checkout_paid', [], $locale));
        }
    }

    public function test_open_checkout_exposes_a_localized_accessible_payment_region(): void
    {
        foreach (['it', 'en', 'fr', 'de'] as $locale) {
            $created = $this->createApprovedOffer(locale: $locale);

            $this->get(route($locale.'.payment.show', ['token' => $created['token']]))
                ->assertOk()
                ->assertSee('aria-labelledby="payment-checkout-heading"', false)
                ->assertSee(
                    'id="stripe-checkout" role="region" aria-label="'.__('app.payment_checkout_form_label', [], $locale).'"',
                    false,
                )
                ->assertSee('role="status" aria-live="polite" aria-atomic="true"', false)
                ->assertSee('aria-describedby="payment-checkout-status"', false)
                ->assertDontSee('id="payment-checkout-fallback"');
        }
    }

    public function test_direct_checkout_fallback_is_localized_and_hidden_until_startup_fails(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);

        $this->get(route('it.payment.show', ['token' => $created['token']]))
            ->assertOk()
            ->assertSee('id="payment-checkout-fallback" class="payment-checkout__fallback" role="region"', false)
            ->assertSee('aria-live="polite" hidden', false)
            ->assertSee(__('app.payment_checkout_fallback_intro'), false)
            ->assertSee(__('app.payment_checkout_fallback_action'), false);
    }

    public function test_private_checkout_does_not_send_the_bearer_url_to_analytics(): void
    {
        config([
            'app.env' => 'production',
            'analytics.gtm.container_id' => 'GTM-PAYMENT-TEST',
            'analytics.ga4.measurement_id' => 'G-PAYMENT-TEST',
        ]);
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);

        $this->get(route('it.payment.show', ['token' => $created['token']]))
            ->assertOk()
            ->assertDontSee('googletagmanager.com')
            ->assertDontSee('gtag/js')
            ->assertDontSee('rel="canonical"')
            ->assertDontSee('og:url');
    }

    public function test_direct_and_approved_offers_share_the_gateway_and_charge_their_server_amount(): void
    {
        $this->addPricingRule();
        $direct = app(PaymentOfferService::class)->createDirectOffer(
            $this->directInput(['parking_requested' => '1']),
            null,
            null,
        );
        $approved = $this->createApprovedOffer();

        foreach ([$direct, $approved] as $index => $created) {
            $offer = $created['offer'];
            $response = $this->postJson(
                route($offer->locale.'.payment.session', ['token' => $created['token']]),
                [],
            )->assertOk()->assertJson([
                'status' => 'ready',
                'client_secret' => 'cs_secret_fake_'.PaymentAttempt::query()
                    ->where('payment_offer_id', $offer->id)
                    ->value('id'),
            ])->assertJsonMissingPath('session_id');

            $attempt = PaymentAttempt::query()->where('payment_offer_id', $offer->id)->firstOrFail();
            $gatewayCall = $this->gateway->created[$index];

            $this->assertSame($offer->flow, $gatewayCall['flow']);
            $this->assertSame($offer->amount_cents, $gatewayCall['amount_cents']);
            $this->assertSame('EUR', $gatewayCall['currency']);
            $this->assertSame($attempt->provider_idempotency_key, $gatewayCall['idempotency_key']);
            $this->assertSame('fake', $attempt->provider);
            $this->assertSame(PaymentAttempt::STATE_OPEN, $attempt->fresh()->state);
            $this->assertSame('EUR', $response->json('status') === 'ready' ? $attempt->currency : null);
        }
    }

    public function test_repeated_checkout_start_reuses_the_existing_session_and_attempt(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);
        $url = route('it.payment.session', ['token' => $created['token']]);

        $this->postJson($url, [])->assertOk();
        $this->postJson($url, [])->assertOk();

        $this->assertCount(1, $this->gateway->created);
        $this->assertSame(1, $this->gateway->retrievalCalls);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_expired_approved_checkout_waits_for_reconciliation_before_recreation(): void
    {
        $created = $this->createApprovedOffer(now()->subHours(50));
        $url = route('it.payment.session', ['token' => $created['token']]);

        $this->postJson($url, [])->assertOk();
        $firstAttempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        $this->gateway->retrievalOverrides[$firstAttempt->id] = new GatewayCheckoutSession(
            'cs_fake_'.$firstAttempt->id,
            null,
            PaymentStatus::EXPIRED,
            now()->subSecond()->toDateTimeImmutable(),
        );

        $this->postJson($url, [])->assertStatus(503);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertSame(PaymentAttempt::STATE_UNCERTAIN, $firstAttempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $created['offer']->fresh()->state);
        $this->assertFalse($created['offer']->booking->fresh()->income_paid);

        $this->gateway->snapshots[$firstAttempt->id] = new GatewayPaymentSnapshot(
            'fake', null, false, $created['offer']->id, $firstAttempt->id, 'cs_fake_'.$firstAttempt->id,
            null, $firstAttempt->amount_cents, 'EUR', PaymentStatus::EXPIRED,
            now()->subSecond()->toDateTimeImmutable(), null,
        );
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->postJson($url, [])->assertOk();
        $this->assertDatabaseCount('payment_attempts', 2);
        $this->assertSame(PaymentAttempt::STATE_EXPIRED, $firstAttempt->fresh()->state);
    }

    public function test_approved_offer_cannot_charge_a_price_that_no_longer_matches_the_booking(): void
    {
        $created = $this->createApprovedOffer();
        $created['offer']->booking->update(['income_amount' => '700.00']);
        $url = route('it.payment.session', ['token' => $created['token']]);

        $this->get(route('it.payment.show', ['token' => $created['token']]))
            ->assertOk()
            ->assertSee(__('app.payment_checkout_unavailable'))
            ->assertDontSee('id="stripe-checkout"', false);

        $this->postJson($url, [])->assertStatus(410)->assertJson(['status' => 'unavailable']);

        $this->assertDatabaseCount('payment_attempts', 0);
        $this->assertCount(0, $this->gateway->created);
    }

    public function test_definite_checkout_failure_can_retry_with_a_new_attempt(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->gateway->nextCreateException = new PaymentGatewayException(
            'Fake rejection.',
            false,
            'invalid_request',
        );

        $this->postJson($url, [])
            ->assertStatus(502)
            ->assertJsonPath('fallback_available', true);
        $firstAttempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        $this->assertSame(PaymentAttempt::STATE_FAILED, $firstAttempt->state);

        $this->postJson($url, [])->assertOk();

        $attempts = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertNotSame($attempts[0]->provider_idempotency_key, $attempts[1]->provider_idempotency_key);
    }

    public function test_uncertain_checkout_creation_does_not_create_another_session(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->gateway->nextCreateException = new PaymentGatewayException(
            'Fake timeout.',
            true,
            'connection_error',
        );

        $this->postJson($url, [])
            ->assertStatus(503)
            ->assertJsonPath('fallback_available', false);
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        $this->assertSame(PaymentAttempt::STATE_UNCERTAIN, $attempt->state);

        $this->postJson($url, [])->assertStatus(503);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertCount(1, $this->gateway->created);
        $this->assertSame(PaymentAttempt::STATE_UNCERTAIN, $attempt->fresh()->state);
    }

    public function test_retrieved_open_session_recovers_an_uncertain_attempt(): void
    {
        $this->addPricingRule();
        $created = app(PaymentOfferService::class)->createDirectOffer($this->directInput(), null, null);
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->postJson($url, [])->assertOk();
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        app(PaymentOfferService::class)->markAttemptUncertain($attempt->id, 'checkout_not_ready');
        $this->gateway->retrievalOverrides[$attempt->id] = new GatewayCheckoutSession(
            'cs_fake_'.$attempt->id,
            'cs_secret_fake_'.$attempt->id,
            PaymentStatus::OPEN,
            now()->addMinutes(30)->toDateTimeImmutable(),
        );

        $this->postJson($url, [])->assertOk()->assertJson(['status' => 'ready']);

        $this->assertSame(PaymentAttempt::STATE_OPEN, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_OPEN, $created['offer']->fresh()->state);
    }

    public function test_retrieval_error_never_treats_an_existing_session_as_a_definite_failure(): void
    {
        $created = $this->createApprovedOffer();
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->postJson($url, [])->assertOk();
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        $this->gateway->nextRetrieveException = new PaymentGatewayException('Rejected.', false, 'api_error');

        $this->postJson($url, [])->assertStatus(503);

        $this->assertSame(PaymentAttempt::STATE_UNCERTAIN, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $created['offer']->fresh()->state);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_retrieved_open_session_does_not_restart_a_processing_attempt(): void
    {
        $created = $this->createApprovedOffer();
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->postJson($url, [])->assertOk();
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        app(PaymentOfferService::class)->markAttemptProcessing($attempt->id);
        $this->gateway->retrievalOverrides[$attempt->id] = new GatewayCheckoutSession(
            'cs_fake_'.$attempt->id,
            'cs_secret_fake_'.$attempt->id,
            PaymentStatus::OPEN,
            now()->addMinutes(30)->toDateTimeImmutable(),
        );

        $this->postJson($url, [])->assertStatus(202)->assertJson(['status' => 'pending']);

        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $created['offer']->fresh()->state);
    }

    public function test_browser_return_never_confirms_an_unverified_payment(): void
    {
        $created = $this->createApprovedOffer();
        $url = route('it.payment.session', ['token' => $created['token']]);
        $this->postJson($url, [])->assertOk();
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $created['offer']->id)->firstOrFail();
        $this->gateway->retrievalOverrides[$attempt->id] = new GatewayCheckoutSession(
            'cs_fake_'.$attempt->id,
            null,
            PaymentStatus::SUCCEEDED,
            now()->addMinutes(10)->toDateTimeImmutable(),
            'pi_fake_'.$attempt->id,
        );

        $this->postJson($url, [])->assertStatus(202)->assertJson(['status' => 'pending']);

        $this->assertSame(PaymentOffer::STATE_PROCESSING, $created['offer']->fresh()->state);
        $this->assertFalse($created['offer']->booking->fresh()->income_paid);
        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);
    }

    private function createApprovedOffer(?Carbon $sentAt = null, string $locale = 'it'): array
    {
        $person = Person::create([
            'first_name' => 'Anna',
            'last_name' => 'Guest',
            'email' => 'anna-'.$locale.'@example.test',
        ]);
        $booking = Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-20',
            'checkout' => '2030-07-23',
            'adults' => 2,
            'source' => 'direct',
            'locale' => $locale,
            'income_amount' => '650.25',
            'income_paid' => false,
        ]);
        $token = Str::random(64);
        $offer = PaymentOffer::create([
            'booking_id' => $booking->id,
            'flow' => PaymentOffer::FLOW_APPROVED_REQUEST,
            'state' => PaymentOffer::STATE_OPEN,
            'public_token_hash' => hash('sha256', $token),
            'idempotency_key' => (string) Str::uuid(),
            'checkin' => $booking->checkin,
            'checkout' => $booking->checkout,
            'amount_cents' => 65025,
            'currency' => 'EUR',
            'locale' => $locale,
            'guest_snapshot' => ['email' => 'anna-'.$locale.'@example.test'],
            'price_snapshot' => ['amount_cents' => 65025, 'parking_requested' => false],
            'policy_snapshot' => [
                'approved_payment_period_hours' => 48,
                'direct_hold_minutes' => 30,
                'processing_alert_minutes' => 60,
                'free_cancellation_days' => 14,
            ],
            'terms_snapshot' => ['locale' => $locale, 'version' => 'test'],
            'sent_at' => $sentAt ?? now(),
            'indicative_deadline_at' => ($sentAt ?? now())->copy()->addHours(48),
        ]);

        return ['offer' => $offer, 'token' => $token];
    }

    private function addPricingRule(): void
    {
        PricingRule::create([
            'start_month' => 7,
            'start_day' => 10,
            'end_month' => 7,
            'end_day' => 12,
            'price_per_night' => 10000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function directInput(array $overrides = []): array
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
