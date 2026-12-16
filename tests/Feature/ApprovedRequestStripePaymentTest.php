<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Mail\ApprovedBookingPaymentLinkMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingHostKeeperMail;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\PaymentOfferService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Fakes\Payments\FakePaymentGateway;
use Tests\TestCase;

class ApprovedRequestStripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->admin = User::factory()->create([
            'role_id' => Role::where('name', 'super_admin')->firstOrFail()->id,
        ]);
        $this->app->instance(PaymentGatewayInterface::class, new FakePaymentGateway);
        Setting::set('stripe_enabled', '1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_new_public_requests_snapshot_stripe_eligibility(): void
    {
        Mail::fake();

        $this->postJson(route('it.booking.request'), [
            'checkin' => now()->addDays(20)->toDateString(),
            'checkout' => now()->addDays(24)->toDateString(),
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone_prefix' => '+39',
            'phone' => '3331234567',
            'accepted_terms' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertTrue(BookingRequest::firstOrFail()->stripe_payment_eligible);
    }

    public function test_approved_offer_inherits_consent_snapshots_after_cancellation_policy_changes(): void
    {
        Mail::fake();
        Setting::set('stripe_free_cancellation_days', '23');

        $this->postJson(route('en.booking.request'), [
            'checkin' => now()->addDays(30)->toDateString(),
            'checkout' => now()->addDays(34)->toDateString(),
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone_prefix' => '+39',
            'phone' => '3331234567',
            'accepted_terms' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $request = BookingRequest::firstOrFail();
        $acceptedTerms = $request->terms_snapshot;
        $this->assertStringContainsString('23 days', $acceptedTerms['sections'][4]['text']);

        Setting::set('stripe_free_cancellation_days', '5');

        $this->actingAs($this->admin)
            ->post(route('admin.booking-requests.confirm', $request))
            ->assertRedirect();

        $booking = Booking::where('booking_request_id', $request->id)->firstOrFail();
        $booking->update(['income_amount' => '650.00']);
        $created = app(PaymentOfferService::class)->createApprovedOffer($booking);

        $this->assertSame($acceptedTerms, $created['offer']->terms_snapshot);
        $this->assertSame(23, $created['offer']->policy_snapshot['free_cancellation_days']);
        $this->assertSame(
            $booking->checkin->copy()->subDays(23)->toDateString(),
            (new BookingConfirmedMail($booking))->freeCancellationDate->toDateString(),
        );
    }

    public function test_admin_reviews_amount_and_sends_a_localized_stripe_offer(): void
    {
        Mail::fake();
        User::factory()->create([
            'role_id' => Role::where('name', 'host_keeper')->firstOrFail()->id,
            'email' => 'keeper@example.test',
        ]);
        $booking = $this->approveRequest([
            'locale' => 'fr',
            'estimated_total_amount' => 650,
            'estimated_cleaning_amount' => 100,
            'estimated_linen_amount' => 50,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.bookings.edit', $booking))
            ->assertOk()
            ->assertSee('Verifica o modifica l’importo della prenotazione');

        $this->put(route('admin.bookings.update', $booking), $this->bookingUpdateData($booking, [
            'income_amount' => '777.55',
        ]))->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.bookings.show', $booking));

        $this->post(route('admin.bookings.send-confirmation', $booking))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('payment_offers', 0);

        $this->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $offer = $booking->paymentOffers()->firstOrFail();
        $this->assertSame(77755, $offer->amount_cents);
        $this->assertSame('fr', $offer->locale);
        $this->assertNotNull($offer->sent_at);
        $this->assertEquals(48, $offer->sent_at->diffInHours($offer->indicative_deadline_at));
        $this->assertSame('booked', $booking->availabilityBlock->fresh()->reason);
        $this->assertNotNull($booking->fresh()->confirmation_sent_at);

        Mail::assertSent(ApprovedBookingPaymentLinkMail::class, function (ApprovedBookingPaymentLinkMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('mario@example.test')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->offer->amount_cents === 77755
                && str_contains($html, 'Votre réservation est en attente de paiement')
                && str_contains($html, 'Le paiement est nécessaire avant la confirmation définitive')
                && str_contains($html, '777,55 €')
                && str_contains($html, 'ne sera pas annulée automatiquement')
                && str_contains($html, '/fr/paiement/');
        });
        Mail::assertNotSent(BookingConfirmedMail::class);
        Mail::assertNotSent(BookingHostKeeperMail::class);
        $this->assertFalse($booking->fresh()->income_paid);
    }

    public function test_approved_payment_link_email_localizes_amount_parking_period_and_link(): void
    {
        Mail::fake();

        $formattedAmounts = [
            'it' => '1.234,50',
            'en' => '1,234.50',
            'fr' => '1 234,50',
            'de' => '1.234,50',
        ];
        $formattedParkingAmounts = [
            'it' => '30,00',
            'en' => '30.00',
            'fr' => '30,00',
            'de' => '30,00',
        ];
        $dateOffset = 0;

        foreach ($formattedAmounts as $locale => $formattedAmount) {
            $daysFromNow = 30 + ($dateOffset++ * 7);
            $booking = $this->approveRequest([
                'locale' => $locale,
                'checkin' => now()->addDays($daysFromNow)->toDateString(),
                'checkout' => now()->addDays($daysFromNow + 4)->toDateString(),
                'estimated_total_amount' => 1234.50,
            ]);
            $booking->update([
                'income_amount' => '1234.50',
                'parking_amount' => '30.00',
                'income_includes_parking' => false,
            ]);

            $this->actingAs($this->admin)
                ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
                ->assertRedirect();

            $mail = Mail::sent(ApprovedBookingPaymentLinkMail::class)->last();
            $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $mail);
            $html = $mail->render();
            $this->assertStringContainsString(__('app.approved_payment_link_title', [], $locale), $html);
            $this->assertStringContainsString($formattedAmount.' €', $html);
            $this->assertStringContainsString($formattedParkingAmounts[$locale].' €', $html);
            $this->assertStringContainsString(__('app.approved_payment_link_parking', [], $locale), $html);
            $deadline = $mail->paymentDeadline->copy()->locale($locale)->translatedFormat('d F Y \\a\\l\\l\\e H:i');
            $this->assertStringContainsString(__('app.approved_payment_link_deadline', [
                'deadline' => $deadline,
            ], $locale), $html);
            $this->assertStringContainsString(__('app.approved_payment_link_deadline_note', [], $locale), $html);
            $this->assertStringContainsString('/'.$locale.'/'.config('routes.slugs.'.$locale.'.payment').'/', $mail->paymentUrl);
            $this->assertSame($locale, $mail->locale);
        }
    }

    public function test_expired_indicative_period_does_not_cancel_booking_or_release_dates(): void
    {
        Mail::fake();
        Setting::set('stripe_approved_payment_period_hours', '1');
        $booking = $this->approveRequest(['estimated_total_amount' => 650]);

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $offer = $booking->paymentOffers()->firstOrFail();
        Carbon::setTestNow($offer->indicative_deadline_at->copy()->addSecond());

        $this->get(route('admin.bookings.show', $booking))
            ->assertOk()
            ->assertSee('Periodo indicativo scaduto')
            ->assertSee('date ancora bloccate');

        $booking->refresh();
        $this->assertNull($booking->canceled_at);
        $this->assertSame('booked', $booking->availabilityBlock->fresh()->reason);
        $this->assertSame('open', $offer->fresh()->state);
    }

    public function test_resending_revokes_the_previous_link_and_starts_a_new_indicative_period(): void
    {
        Mail::fake();
        $booking = $this->approveRequest();

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $previousOffer = $booking->paymentOffers()->firstOrFail();
        $previousMail = Mail::sent(ApprovedBookingPaymentLinkMail::class)->first();
        $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $previousMail);
        $previousToken = $this->paymentToken($previousMail->paymentUrl);
        $this->actingAs($this->admin)
            ->get(route('admin.bookings.show', $booking))
            ->assertOk()
            ->assertSee('Reinvia link di pagamento');

        Carbon::setTestNow($previousOffer->sent_at->copy()->addHours(12));
        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $replacement = $booking->paymentOffers()->latest('id')->firstOrFail();
        $replacementMail = Mail::sent(ApprovedBookingPaymentLinkMail::class)->last();
        $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $replacementMail);
        $replacementToken = $this->paymentToken($replacementMail->paymentUrl);

        $this->assertNotSame($previousOffer->id, $replacement->id);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $previousOffer->fresh()->state);
        $this->assertNotNull($previousOffer->fresh()->revoked_at);
        $this->assertNotSame($previousOffer->public_token_hash, $replacement->public_token_hash);
        $this->assertTrue($replacement->sent_at->greaterThan($previousOffer->sent_at));
        $this->assertEquals(
            $replacement->sent_at->copy()->addHours(48)->timestamp,
            $replacement->indicative_deadline_at->timestamp,
        );

        $this->postJson(route('it.payment.session', ['token' => $previousToken]))
            ->assertStatus(410);
        $this->postJson(route('it.payment.session', ['token' => $replacementToken]))
            ->assertOk()
            ->assertJson(['status' => 'ready']);
    }

    public function test_resend_is_blocked_while_a_payment_attempt_is_in_flight(): void
    {
        Mail::fake();
        $booking = $this->approveRequest();
        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $offer = $booking->paymentOffers()->firstOrFail();
        $attempt = app(PaymentOfferService::class)->startAttempt($offer->id);
        app(PaymentOfferService::class)->markAttemptProcessing($attempt->id);

        $this->actingAs($this->admin)
            ->get(route('admin.bookings.show', $booking))
            ->assertOk()
            ->assertSee('Il reinvio è sospeso')
            ->assertDontSee('Reinvia link di pagamento');

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertSessionHasErrors('payment_offer');

        $this->assertDatabaseCount('payment_offers', 1);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $offer->fresh()->state);
        Mail::assertSent(ApprovedBookingPaymentLinkMail::class, 1);
    }

    public function test_in_flight_payment_offer_survives_booking_mode_change(): void
    {
        Mail::fake();
        $booking = $this->approveRequest();

        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $mail = Mail::sent(ApprovedBookingPaymentLinkMail::class)->first();
        $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $mail);
        $token = $this->paymentToken($mail->paymentUrl);

        $this->postJson(route('it.payment.session', ['token' => $token]))
            ->assertOk()
            ->assertJson(['status' => 'ready']);

        $offer = $booking->paymentOffers()->firstOrFail();
        $attempt = PaymentAttempt::query()->where('payment_offer_id', $offer->id)->firstOrFail();
        $offerState = $offer->fresh()->state;
        $attemptState = $attempt->fresh()->state;
        $sessionId = $attempt->provider_checkout_session_id;
        $this->assertNotNull($sessionId);

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update'), [
                'booking_mode' => 'external',
                'booking_external_url' => 'https://booking.example.test/apartment',
            ])
            ->assertRedirect();

        $this->assertSame($offerState, $offer->fresh()->state);
        $this->assertSame($attemptState, $attempt->fresh()->state);
        $this->assertSame($attempt->id, $offer->attempts()->firstOrFail()->id);
        $this->assertSame($sessionId, $attempt->fresh()->provider_checkout_session_id);
        $this->postJson(route('it.payment.session', ['token' => $token]))
            ->assertOk()
            ->assertJson(['status' => 'ready']);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_ambiguous_mail_failure_leaves_no_payable_link_and_retry_revokes_the_old_token(): void
    {
        $booking = $this->approveRequest();
        $failedMail = null;
        $mailManager = app('mail.manager');
        Mail::swap(new class($failedMail)
        {
            private mixed $capturedMail;

            public function __construct(mixed &$capturedMail)
            {
                $this->capturedMail = &$capturedMail;
            }

            public function to(string $recipient): self
            {
                return $this;
            }

            public function locale(string $locale): self
            {
                return $this;
            }

            public function send(mixed $mail): void
            {
                $this->capturedMail = $mail;

                throw new RuntimeException('Mail transport timed out.');
            }
        });

        $mailFailure = null;
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->admin)
                ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1]);
        } catch (RuntimeException $exception) {
            $mailFailure = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $mailFailure);
        $this->assertSame('Mail transport timed out.', $mailFailure->getMessage());
        $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $failedMail);
        $unsentOffer = $booking->paymentOffers()->firstOrFail();
        $this->assertNull($unsentOffer->sent_at);
        $this->assertNull($unsentOffer->indicative_deadline_at);
        $unsentToken = $this->paymentToken($failedMail->paymentUrl);
        $this->postJson(route('it.payment.session', ['token' => $unsentToken]))
            ->assertStatus(410);
        $this->actingAs($this->admin)
            ->get(route('admin.bookings.show', $booking))
            ->assertOk()
            ->assertSee('Link preparato ma invio non confermato')
            ->assertSee('Riprova invio');

        Mail::swap($mailManager);
        Mail::fake();
        $this->actingAs($this->admin)
            ->post(route('admin.bookings.send-confirmation', $booking), ['confirm_amount_reviewed' => 1])
            ->assertRedirect();

        $replacement = $booking->paymentOffers()->latest('id')->firstOrFail();
        $replacementMail = Mail::sent(ApprovedBookingPaymentLinkMail::class)->first();
        $this->assertInstanceOf(ApprovedBookingPaymentLinkMail::class, $replacementMail);
        $replacementToken = $this->paymentToken($replacementMail->paymentUrl);

        $this->assertSame(PaymentOffer::STATE_CANCELLED, $unsentOffer->fresh()->state);
        $this->assertNotNull($unsentOffer->fresh()->revoked_at);
        $this->postJson(route('it.payment.session', ['token' => $unsentToken]))
            ->assertStatus(410);
        $this->postJson(route('it.payment.session', ['token' => $replacementToken]))
            ->assertOk()
            ->assertJson(['status' => 'ready']);
    }

    public function test_pre_activation_manual_and_imported_bookings_keep_bank_transfer_email(): void
    {
        Mail::fake();
        $ownerRole = Role::where('name', 'host_owner')->firstOrFail();
        User::factory()->create([
            'role_id' => $ownerRole->id,
            'payment_enabled' => true,
        ]);

        $preActivation = $this->approveRequest(['stripe_payment_eligible' => false]);
        $manual = $this->createManualBooking('direct');
        $imported = $this->createManualBooking('interhome');

        foreach ([$preActivation, $manual, $imported] as $booking) {
            $this->actingAs($this->admin)
                ->post(route('admin.bookings.send-confirmation', $booking))
                ->assertRedirect();
        }

        Mail::assertSent(BookingConfirmedMail::class, 3);
        Mail::assertNotSent(ApprovedBookingPaymentLinkMail::class);
        $this->assertDatabaseCount('payment_offers', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function approveRequest(array $overrides = []): Booking
    {
        $request = BookingRequest::create(array_merge([
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone' => '+39 3331234567',
            'checkin' => now()->addDays(30)->toDateString(),
            'checkout' => now()->addDays(34)->toDateString(),
            'adults' => 2,
            'children' => 0,
            'babies' => 0,
            'pets' => 0,
            'terms_accepted_at' => now(),
            'locale' => 'it',
            'stripe_payment_eligible' => true,
            'estimated_total_amount' => 650,
            'estimated_cleaning_amount' => 100,
            'estimated_linen_amount' => 50,
        ], $overrides));

        $this->actingAs($this->admin)
            ->post(route('admin.booking-requests.confirm', $request))
            ->assertRedirect();

        return Booking::where('booking_request_id', $request->id)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingUpdateData(Booking $booking, array $overrides = []): array
    {
        return array_merge([
            'person_id' => $booking->person_id,
            'checkin' => $booking->checkin->toDateString(),
            'checkout' => $booking->checkout->toDateString(),
            'adults' => $booking->adults,
            'children' => $booking->children,
            'babies' => $booking->babies,
            'pets' => $booking->pets,
            'source' => 'direct',
            'checkin_reminder_enabled' => 1,
            'income_amount' => $booking->income_amount,
            'cleaning_amount' => $booking->cleaning_amount,
            'linen_amount' => $booking->linen_amount,
            'parking_amount' => $booking->parking_amount,
            'income_paid' => 0,
            'cleaning_paid' => 0,
            'linen_paid' => 0,
            'parking_paid' => 0,
            'income_includes_cleaning' => 1,
            'income_includes_linen' => 1,
            'income_includes_parking' => 0,
        ], $overrides);
    }

    private function paymentToken(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertIsString($path);
        $token = basename($path);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $token);

        return $token;
    }

    private function createManualBooking(string $source): Booking
    {
        $person = Person::create([
            'first_name' => ucfirst($source),
            'last_name' => 'Guest',
            'email' => $source.'@example.test',
        ]);

        return Booking::create([
            'person_id' => $person->id,
            'checkin' => now()->addDays(40)->toDateString(),
            'checkout' => now()->addDays(44)->toDateString(),
            'adults' => 2,
            'source' => $source,
        ]);
    }
}
