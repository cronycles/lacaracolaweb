<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\BookingPaymentReceivedMail;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\ExternalCalendarEvent;
use App\Models\ExternalCalendarProvider;
use App\Models\PaymentAttempt;
use App\Models\PaymentConflict;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\PricingRule;
use App\Models\Setting;
use App\Services\Payments\PaymentOfferService;
use App\Services\PricingQuoteService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class PaymentOfferServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'apartment.booking.hide_price_from' => null,
            'apartment.booking.parking_fee_per_day' => 15,
        ]);
        Setting::set('stripe_enabled', '1');
        Setting::set('pricing_cleaning_fee', '100');
        Setting::set('pricing_linen_fee_per_person', '20');
    }

    public function test_direct_offer_snapshots_server_price_terms_policy_and_consent(): void
    {
        $this->addPricingRule();
        $input = $this->bookingInput(['total_cents' => 1, 'parking_requested' => '1']);
        $expectedQuote = app(PricingQuoteService::class)->calculate('2030-07-10', '2030-07-13', 2, true);

        $created = app(PaymentOfferService::class)->createDirectOffer(
            $input,
            '203.0.113.12',
            str_repeat('u', 600),
        );
        $offer = $created['offer'];

        $this->assertSame(PaymentOffer::FLOW_DIRECT, $offer->flow);
        $this->assertSame(PaymentOffer::STATE_OPEN, $offer->state);
        $this->assertSame($expectedQuote['total_cents'], $offer->amount_cents);
        $this->assertSame($expectedQuote['total_cents'], $offer->price_snapshot['amount_cents']);
        $this->assertSame($expectedQuote['parking_cents'], $offer->price_snapshot['parking_cents']);
        $this->assertNotSame($offer->amount_cents, $offer->price_snapshot['parking_cents']);
        $this->assertSame(hash('sha256', $created['token']), $offer->public_token_hash);
        $this->assertDatabaseMissing('payment_offers', ['public_token_hash' => $created['token']]);
        $this->assertSame(48, $offer->policy_snapshot['approved_payment_period_hours']);
        $this->assertSame('it', $offer->terms_snapshot['locale']);
        $this->assertNotEmpty($offer->terms_snapshot['sections']);
        $sections = array_map(function (array $section): array {
            ksort($section, SORT_STRING);

            return $section;
        }, $offer->terms_snapshot['sections']);
        $this->assertSame(
            hash(
                'sha256',
                json_encode(
                    $sections,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ),
            ),
            $offer->terms_snapshot['version'],
        );
        $this->assertSame('203.0.113.12', $offer->consent_ip_address);
        $this->assertSame(str_repeat('u', 500), $offer->consent_user_agent);
        $this->assertNotNull($offer->consented_at);
        $this->assertNotNull($offer->hold_expires_at);
        $this->assertSame('pending_payment', $offer->availabilityBlock->reason);
    }

    public function test_direct_offer_requires_explicit_terms_consent(): void
    {
        $this->addPricingRule();

        try {
            app(PaymentOfferService::class)->createDirectOffer(
                $this->bookingInput(['accepted_terms' => '0']),
                null,
                null,
            );
            $this->fail('An offer must not be created without explicit terms consent.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('accepted_terms', $exception->errors());
        }

        $this->assertDatabaseCount('payment_offers', 0);
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    public function test_direct_offer_is_unavailable_without_a_server_side_price(): void
    {
        try {
            app(PaymentOfferService::class)->createDirectOffer($this->bookingInput(), null, null);
            $this->fail('An offer must not be created without a valid server-side price.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('checkin', $exception->errors());
            $this->assertSame(__('app.booking_price_unavailable'), $exception->errors()['checkin'][0]);
        }

        $this->assertDatabaseCount('payment_offers', 0);
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    public function test_direct_offer_creation_is_disabled_until_policy_activation(): void
    {
        Setting::set('stripe_enabled', '0');
        $this->addPricingRule();

        $this->expectException(LogicException::class);
        app(PaymentOfferService::class)->createDirectOffer($this->bookingInput(), null, null);
    }

    public function test_attempt_creation_is_idempotent_and_failed_attempts_can_be_retried(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);

        $first = $service->startAttempt($offer->id);
        $repeated = $service->startAttempt($offer->id);

        $this->assertSame($first->id, $repeated->id);
        $this->assertSame($offer->amount_cents, $first->amount_cents);
        $this->assertSame('EUR', $first->currency);
        $this->assertSame(1, PaymentAttempt::count());

        $service->markAttemptFailed($first->id, 'declined');
        $retry = $service->startAttempt($offer->id);

        $this->assertNotSame($first->id, $retry->id);
        $this->assertSame(2, PaymentAttempt::count());
    }

    public function test_starting_a_new_attempt_rechecks_availability(): void
    {
        $offer = $this->createOffer();
        $person = Person::create(['first_name' => 'Other', 'last_name' => 'Guest']);
        Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-12',
            'checkout' => '2030-07-15',
            'adults' => 2,
            'source' => 'direct',
        ]);

        try {
            app(PaymentOfferService::class)->startAttempt($offer->id);
            $this->fail('A new payment attempt must recheck the requested dates.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('checkin', $exception->errors());
        }

        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_checkout_creation_is_claimed_only_once(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);

        $this->assertTrue($service->claimCheckoutCreation($attempt->id));
        $this->assertFalse($service->claimCheckoutCreation($attempt->id));
        $this->assertSame(PaymentAttempt::STATE_CREATED, $attempt->fresh()->state);
    }

    public function test_checkout_creation_cannot_be_claimed_after_the_direct_hold_expires(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);
        $offer->update(['hold_expires_at' => now()->subSecond()]);

        $this->assertFalse($service->claimCheckoutCreation($attempt->id));
        $this->assertFalse($attempt->fresh()->provider_snapshot['checkout_creation_started']);
    }

    public function test_open_or_processing_attempt_prevents_cancellation_and_hold_release(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);
        $service->markAttemptOpen($attempt->id, 'cs_test_open', $offer->hold_expires_at);
        $service->markAttemptProcessing($attempt->id);

        try {
            $service->cancelOffer($offer->id);
            $this->fail('An unresolved payment attempt must prevent cancellation.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('reconciled', $exception->getMessage());
        }

        Carbon::setTestNow($offer->hold_expires_at->copy()->addSecond());

        try {
            $this->assertFalse($service->releaseExpiredDirectHold($offer->id, false));
            $this->assertDatabaseCount('availability_blocks', 1);
            $this->assertTrue($service->releaseExpiredDirectHold($offer->id, true));
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(PaymentOffer::STATE_EXPIRED, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_EXPIRED, $attempt->fresh()->state);
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    public function test_cancelling_a_direct_offer_revokes_its_token_and_releases_its_hold(): void
    {
        $offer = $this->createOffer();

        $cancelled = app(PaymentOfferService::class)->cancelOffer($offer->id);

        $this->assertSame(PaymentOffer::STATE_CANCELLED, $cancelled->state);
        $this->assertNotNull($cancelled->revoked_at);
        $this->assertDatabaseCount('availability_blocks', 0);
        $this->assertDatabaseCount('payment_offers', 1);
    }

    public function test_verified_direct_payment_converts_once_and_reuses_the_matching_guest(): void
    {
        $offer = $this->createOffer(['newsletter' => '0']);
        $existingPerson = Person::create([
            'first_name' => 'Existing',
            'last_name' => 'Guest',
            'email' => 'mario@example.test',
        ]);
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);
        $service->markAttemptOpen($attempt->id, 'cs_test_paid', $offer->hold_expires_at);
        $service->markAttemptProcessing($attempt->id);
        $paidAt = now()->subMinute();

        $booking = $service->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            $paidAt,
        );
        $repeated = $service->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            $paidAt,
        );

        $this->assertNotNull($booking);
        $this->assertSame($booking->id, $repeated?->id);
        $this->assertSame(1, Booking::count());
        $this->assertSame(1, Person::count());
        $this->assertSame($existingPerson->id, $booking->person_id);
        $this->assertFalse($existingPerson->fresh()->newsletter_subscribed);
        $this->assertSame('2030-07-10', $booking->checkin->toDateString());
        $this->assertSame(number_format($offer->amount_cents / 100, 2, '.', ''), $booking->income_amount);
        $this->assertTrue($booking->income_paid);
        $this->assertSame($paidAt->toDateString(), $booking->income_paid_at->toDateString());
        $this->assertTrue($booking->income_includes_cleaning);
        $this->assertTrue($booking->income_includes_linen);
        $this->assertFalse($booking->income_includes_parking);
        $this->assertFalse($booking->parking_paid);
        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame('booked', $booking->availabilityBlock->reason);
        $this->assertDatabaseCount('payment_notification_outbox', 2);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'payment_attempt_id' => $attempt->id,
            'notification_type' => 'stripe_guest_confirmation',
            'recipient' => 'mario@example.test',
            'state' => 'pending',
        ]);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'payment_attempt_id' => $attempt->id,
            'notification_type' => 'stripe_owner_notice',
            'recipient' => null,
            'state' => 'pending',
        ]);

        Mail::fake();
        config(['services.telegram.token' => '']);
        $this->artisan('payments:alerts')->assertSuccessful();
        Mail::assertSent(BookingPaymentReceivedMail::class, fn (BookingPaymentReceivedMail $mail): bool => $mail->hasTo('mario@example.test')
            && $mail->paymentOffer?->amount_cents === $offer->amount_cents);
    }

    public function test_amount_mismatch_does_not_finalize_a_payment_attempt(): void
    {
        $offer = $this->createOffer();
        $attempt = app(PaymentOfferService::class)->startAttempt($offer->id);

        try {
            app(PaymentOfferService::class)->finalizeVerifiedPayment(
                $attempt->id,
                $offer->amount_cents - 1,
                'EUR',
                now(),
            );
            $this->fail('An amount mismatch must not be accepted.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }

        $this->assertSame(PaymentAttempt::STATE_CREATED, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_OPEN, $offer->fresh()->state);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_payment_date_uses_the_application_timezone(): void
    {
        config(['app.timezone' => 'Europe/Rome']);
        $offer = $this->createOffer();
        $attempt = app(PaymentOfferService::class)->startAttempt($offer->id);

        $booking = app(PaymentOfferService::class)->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            new \DateTimeImmutable('2030-07-10T22:30:00+00:00'),
        );

        $this->assertSame('2030-07-11', $booking->income_paid_at->toDateString());
    }

    public function test_late_success_from_a_failed_attempt_is_quarantined_without_conversion(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);
        $service->markAttemptFailed($attempt->id, 'declined');

        $booking = $service->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now(),
        );

        $this->assertNull($booking);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_CONFLICT, $offer->fresh()->state);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('availability_blocks', 1);
        $this->assertSame(0, PaymentNotificationOutbox::query()->count());
    }

    public function test_verified_payment_with_a_new_availability_conflict_is_recorded_without_conversion(): void
    {
        $offer = $this->createOffer();
        $attempt = app(PaymentOfferService::class)->startAttempt($offer->id);
        $person = Person::create(['first_name' => 'Other', 'last_name' => 'Guest']);
        Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-12',
            'checkout' => '2030-07-15',
            'adults' => 2,
            'source' => 'direct',
        ]);

        $booking = app(PaymentOfferService::class)->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now(),
        );

        $this->assertNull($booking);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_CONFLICT, $offer->fresh()->state);
        $this->assertNull($offer->fresh()->booking_id);
        $this->assertSame('pending_payment', AvailabilityBlock::firstOrFail()->reason);
        $this->assertSame(1, Booking::count());
        $this->assertSame(0, PaymentNotificationOutbox::query()->count());
    }

    public function test_verified_payment_with_an_external_calendar_conflict_is_quarantined_for_owner_review(): void
    {
        $offer = $this->createOffer();
        $attempt = app(PaymentOfferService::class)->startAttempt($offer->id);
        $provider = ExternalCalendarProvider::factory()->create(['key' => 'airbnb']);
        $event = ExternalCalendarEvent::factory()->create([
            'external_calendar_provider_id' => $provider->id,
            'external_uid' => 'airbnb-reservation-2030',
            'start_date' => '2030-07-12',
            'end_date' => '2030-07-15',
        ]);

        $booking = app(PaymentOfferService::class)->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now(),
        );

        $this->assertNull($booking);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_CONFLICT, $offer->fresh()->state);
        $this->assertDatabaseHas('payment_conflicts', [
            'payment_offer_id' => $offer->id,
            'payment_attempt_id' => $attempt->id,
            'external_calendar_event_id' => $event->id,
            'external_event_uid' => 'airbnb-reservation-2030',
            'state' => PaymentConflict::STATE_OPEN,
        ]);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('payment_notification_outbox', 0);
    }

    public function test_failed_or_abandoned_direct_attempt_does_not_queue_final_communications(): void
    {
        $offer = $this->createOffer();
        $service = app(PaymentOfferService::class);
        $attempt = $service->startAttempt($offer->id);
        $service->markAttemptFailed($attempt->id, 'declined');

        $this->assertSame(0, PaymentNotificationOutbox::query()->count());
    }

    private function createOffer(array $overrides = []): PaymentOffer
    {
        $this->addPricingRule();

        return app(PaymentOfferService::class)
            ->createDirectOffer($this->bookingInput($overrides), '203.0.113.12', 'Payment offer test')['offer'];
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

    /** @param array<string, mixed> $overrides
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
