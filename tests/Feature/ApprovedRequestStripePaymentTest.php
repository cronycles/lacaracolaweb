<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Mail\ApprovedBookingPaymentLinkMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingHostKeeperMail;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\Person;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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
