<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\BookingRequestMail;
use App\Mail\BookingRequestPendingMail;
use App\Models\AvailabilityBlock;
use App\Models\BookingRequest;
use App\Models\PricingRule;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BookingLegalConsentTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(): array
    {
        return [
            'checkin' => now()->addDays(10)->format('Y-m-d'),
            'checkout' => now()->addDays(15)->format('Y-m-d'),
            'adults' => 2,
            'children' => 0,
            'babies' => 1,
            'pets' => 1,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'phone' => '333 1234567',
            'phone_prefix' => '+39',
            'message' => 'Test message',
        ];
    }

    public function test_request_without_accepted_terms_is_rejected(): void
    {
        Mail::fake();

        $this->postJson(route('it.booking.request'), $this->validPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['accepted_terms']);

        $this->assertDatabaseCount('booking_requests', 0);
        Mail::assertNothingSent();
    }

    public function test_request_with_too_soon_checkin_is_rejected(): void
    {
        Mail::fake();

        $payload = array_merge($this->validPayload(), [
            'checkin' => now()->addDays(6)->format('Y-m-d'),
            'checkout' => now()->addDays(11)->format('Y-m-d'),
            'accepted_terms' => '1',
        ]);

        $this->postJson(route('it.booking.request'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['checkin']);

        $this->assertDatabaseCount('booking_requests', 0);
        Mail::assertNothingSent();
    }

    public function test_request_with_accepted_terms_creates_booking_request_with_consent_proof(): void
    {
        Mail::fake();
        Setting::set('stripe_free_cancellation_days', '23');

        $payload = $this->validPayload() + ['accepted_terms' => '1'];

        $this->postJson(route('it.booking.request'), $payload, ['User-Agent' => 'PHPUnit-Agent'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseCount('booking_requests', 1);

        $bookingRequest = BookingRequest::first();
        $this->assertNotNull($bookingRequest->terms_accepted_at);
        $this->assertSame('mario.rossi@example.com', $bookingRequest->email);
        $this->assertNotEmpty($bookingRequest->user_agent);
        $this->assertSame(1, $bookingRequest->babies);
        $this->assertSame(1, $bookingRequest->pets);
        $this->assertSame('it', $bookingRequest->terms_snapshot['locale']);
        $this->assertNotEmpty($bookingRequest->terms_snapshot['version']);
        $this->assertStringContainsString('23 giorni', $bookingRequest->terms_snapshot['sections'][4]['text']);
        $this->assertSame(23, $bookingRequest->policy_snapshot['free_cancellation_days']);

        $block = AvailabilityBlock::where('booking_request_id', $bookingRequest->id)->first();

        $this->assertNotNull($block);
        $this->assertSame('pending', $block->reason);
        $this->assertSame($bookingRequest->checkin->format('Y-m-d'), $block->start_date->format('Y-m-d'));
        $this->assertSame($bookingRequest->checkout->format('Y-m-d'), $block->end_date->format('Y-m-d'));
    }

    public function test_pending_request_dates_are_exposed_as_unavailable_on_the_home_calendar(): void
    {
        Mail::fake();

        $payload = $this->validPayload() + ['accepted_terms' => '1'];
        $this->postJson(route('it.booking.request'), $payload)->assertOk();

        $request = BookingRequest::first();
        $response = $this->get(route('it.home'));

        $response->assertViewHas('unavailableDates', function (array $dates) use ($request): bool {
            return in_array($request->checkin->format('Y-m-d'), $dates, true)
                && in_array($request->checkout->copy()->subDay()->format('Y-m-d'), $dates, true)
                && ! in_array($request->checkout->format('Y-m-d'), $dates, true);
        });
    }

    public function test_request_rejects_adults_and_children_above_apartment_capacity(): void
    {
        Mail::fake();

        $payload = array_merge($this->validPayload(), [
            'adults' => 6,
            'children' => 1,
            'accepted_terms' => '1',
        ]);

        $this->postJson(route('it.booking.request'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['children']);

        $this->assertDatabaseCount('booking_requests', 0);
        Mail::assertNothingSent();
    }

    public function test_infants_and_pets_do_not_count_towards_apartment_capacity(): void
    {
        Mail::fake();

        $payload = array_merge($this->validPayload(), [
            'adults' => 6,
            'children' => 0,
            'babies' => 3,
            'pets' => 3,
            'accepted_terms' => '1',
        ]);

        $this->postJson(route('it.booking.request'), $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseCount('booking_requests', 1);
    }

    public function test_successful_request_sends_owner_and_guest_emails(): void
    {
        Mail::fake();

        $payload = $this->validPayload() + ['accepted_terms' => '1'];

        $this->postJson(route('it.booking.request'), $payload)->assertOk();

        Mail::assertSent(BookingRequestMail::class, function (BookingRequestMail $mail) {
            return $mail->hasTo(config('apartment.email'));
        });

        Mail::assertSent(BookingRequestPendingMail::class, function (BookingRequestPendingMail $mail) {
            return $mail->hasTo('mario.rossi@example.com');
        });
    }

    public function test_terms_page_renders_for_every_locale(): void
    {
        Setting::set('stripe_free_cancellation_days', '23');
        $cancellationPhrases = [
            'it' => '23 giorni',
            'en' => '23 days',
            'fr' => '23 jours',
            'de' => '23 Tage',
        ];

        foreach (['it', 'en', 'fr', 'de'] as $locale) {
            $this->get(route("{$locale}.terms"))
                ->assertStatus(200)
                ->assertSee($cancellationPhrases[$locale]);
        }
    }

    public function test_successful_request_stores_the_server_computed_price_estimate(): void
    {
        Mail::fake();

        // Recurring rule covering the whole year: 100€/night.
        PricingRule::create([
            'start_month' => 1,
            'start_day' => 1,
            'end_month' => 12,
            'end_day' => 31,
            'price_per_night' => 10000,
        ]);

        $payload = $this->validPayload() + ['accepted_terms' => '1'];

        $this->postJson(route('it.booking.request'), $payload)->assertOk();

        $bookingRequest = BookingRequest::first();

        // 5 nights × 100€ = 500€ stay (no length discount below 7 nights) + config cleaning/linen
        // fees, plus the default 21% tax gross-up on cleaning+linen (150€ × 0.21 = 31.50€), folded
        // into the stay portion and rounded to the nearest €5: 500 + 31.50 = 531.50 → stay absorbs
        // the -1.50€ rounding delta down to 680.00€ total, i.e. 530.00€ stay.
        $cleaningFee = (float) config('apartment.booking.cleaning_fee', 0);
        $linenFee = ((float) config('apartment.booking.linen_fee_per_person', 0)) * 2;

        $this->assertSame('530.00', $bookingRequest->estimated_stay_amount);
        $this->assertSame(number_format($cleaningFee, 2, '.', ''), $bookingRequest->estimated_cleaning_amount);
        $this->assertSame(number_format($linenFee, 2, '.', ''), $bookingRequest->estimated_linen_amount);
        $this->assertSame('680.00', $bookingRequest->estimated_total_amount);
    }

    public function test_successful_request_adds_the_requested_parking_to_the_server_computed_estimate(): void
    {
        Mail::fake();

        PricingRule::create([
            'start_month' => 1,
            'start_day' => 1,
            'end_month' => 12,
            'end_day' => 31,
            'price_per_night' => 10000,
        ]);

        $payload = $this->validPayload() + [
            'accepted_terms' => '1',
            'parking_requested' => '1',
        ];

        $this->postJson(route('it.booking.request'), $payload)->assertOk();

        $bookingRequest = BookingRequest::first();
        $parkingAmount = (float) config('apartment.booking.parking_fee_per_day', 0) * 5;

        $this->assertTrue($bookingRequest->parking_requested);
        $this->assertSame(number_format($parkingAmount, 2, '.', ''), $bookingRequest->estimated_parking_amount);
        // Parking is never part of the taxed/total amount (paid locally in cash).
        $this->assertSame('680.00', $bookingRequest->estimated_total_amount);
    }
}
