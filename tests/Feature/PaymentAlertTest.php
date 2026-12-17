<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\BookingPaymentReceivedMail;
use App\Mail\PaymentOperationsAlertMail;
use App\Mail\StripeBookingHostKeeperMail;
use App\Models\Booking;
use App\Models\ExternalCalendarProvider;
use App\Models\PaymentAttempt;
use App\Models\PaymentConflict;
use App\Models\PaymentEventInbox;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\PaymentOfferService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PaymentAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Setting::set('stripe_processing_alert_minutes', '15');
        config(['services.telegram.token' => '']);
        Mail::fake();
    }

    public function test_stale_payment_alert_respects_configured_threshold_and_is_deduplicated(): void
    {
        $owner = $this->createOwner();
        $attempt = $this->createProcessingAttempt(now()->subMinutes(14));

        $this->artisan('payments:alerts')->assertSuccessful();
        $this->assertDatabaseCount('payment_notification_outbox', 0);

        $attempt->update(['processing_at' => now()->subMinutes(16)]);
        $this->artisan('payments:alerts')->assertSuccessful();
        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertDatabaseCount('payment_notification_outbox', 1);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'payment_attempt_id' => $attempt->id,
            'channel' => 'email',
            'recipient' => $owner->email,
            'state' => 'sent',
            'delivery_attempts' => 1,
        ]);
        Mail::assertSent(PaymentOperationsAlertMail::class, 1);
        Mail::assertSent(PaymentOperationsAlertMail::class, fn (PaymentOperationsAlertMail $mail): bool => str_contains(
            $mail->render(),
            'Pagamento in elaborazione oltre la soglia',
        ));
        Http::assertNothingSent();
    }

    public function test_failed_telegram_delivery_is_visible_and_can_be_retried(): void
    {
        $this->createOwner(['telegram_chat_id' => 'telegram-chat-123']);
        $attempt = $this->createProcessingAttempt(now()->subMinutes(20));
        config(['services.telegram.token' => 'local-test-token']);
        Http::fakeSequence('api.telegram.org/*')
            ->push(['ok' => false], 500)
            ->push(['ok' => true], 200);

        $this->artisan('payments:alerts')->assertSuccessful();
        $notification = PaymentNotificationOutbox::query()
            ->where('payment_attempt_id', $attempt->id)
            ->where('channel', 'telegram')
            ->firstOrFail();

        $this->assertSame('failed', $notification->state);
        $this->assertSame('telegram_delivery_failed', $notification->last_error);
        $this->assertSame(1, $notification->delivery_attempts);
        $this->assertTrue($notification->available_at->isFuture());

        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
        ]);
        $this->actingAs($admin)
            ->get(route('admin.payment-alerts.index'))
            ->assertOk()
            ->assertSee('Consegne notifiche da controllare')
            ->assertSee('telegram_delivery_failed')
            ->assertSee('Riprova consegna');

        $this->post(route('admin.payment-alerts.retry', $notification))
            ->assertSessionHas('success');
        $this->assertSame('pending', $notification->fresh()->state);

        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertSame('sent', $notification->fresh()->state);
        $this->assertSame(2, $notification->fresh()->delivery_attempts);
    }

    public function test_cancelled_booking_with_a_processing_payment_sends_an_immediate_owner_alert(): void
    {
        $this->createOwner();
        $attempt = $this->createProcessingAttempt(now());
        $attempt->offer->update([
            'state' => PaymentOffer::STATE_CANCELLED,
            'revoked_at' => now(),
            'cancellation_snapshot' => ['risk_remains' => true],
        ]);

        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertDatabaseHas('payment_notification_outbox', [
            'payment_attempt_id' => $attempt->id,
            'notification_type' => 'cancelled_payment_at_risk',
            'channel' => 'email',
            'state' => 'sent',
        ]);
        Mail::assertSent(PaymentOperationsAlertMail::class, 1);
        $this->assertFalse($attempt->offer->booking->fresh()->income_paid);
    }

    public function test_provider_reconciliation_errors_are_queued_and_remain_visible_to_accounting_users(): void
    {
        $this->createOwner();
        $attempt = $this->createProcessingAttempt(now());
        $attempt->update([
            'provider_snapshot' => [
                'reconciliation_error' => [
                    'code' => 'provider_unavailable',
                    'at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $this->artisan('payments:alerts')->assertSuccessful();
        $this->assertDatabaseHas('payment_notification_outbox', [
            'payment_attempt_id' => $attempt->id,
            'notification_type' => 'payment_reconciliation_error',
            'channel' => 'email',
        ]);

        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
        ]);
        $this->actingAs($admin)
            ->get(route('admin.payment-alerts.index'))
            ->assertOk()
            ->assertSee('provider_unavailable');
    }

    public function test_external_calendar_conflict_alerts_are_deduplicated_and_owner_can_resolve_them(): void
    {
        $owner = $this->createOwner([
            'telegram_chat_id' => 'telegram-calendar-owner',
            'telegram_notifications_enabled' => true,
        ]);
        [$booking, $offer, $attempt] = $this->createApprovedPaymentContext();
        $offer->update(['state' => PaymentOffer::STATE_CONFLICT]);
        $attempt->update(['state' => PaymentAttempt::STATE_PAID]);
        $provider = ExternalCalendarProvider::factory()->create(['key' => 'airbnb']);
        $conflict = PaymentConflict::create([
            'payment_offer_id' => $offer->id,
            'payment_attempt_id' => $attempt->id,
            'booking_id' => $booking->id,
            'external_calendar_provider_id' => $provider->id,
            'conflict_key' => hash('sha256', 'external-calendar-conflict'),
            'state' => PaymentConflict::STATE_OPEN,
            'external_event_uid' => 'airbnb-reservation-42',
            'external_start_date' => '2030-07-20',
            'external_end_date' => '2030-07-23',
            'detected_at' => now(),
        ]);
        PaymentEventInbox::create([
            'payment_attempt_id' => $attempt->id,
            'provider' => 'stripe',
            'provider_event_id' => 'evt-calendar-conflict',
            'event_type' => 'payment_intent.succeeded',
            'state' => 'review',
            'normalized_payload' => [],
            'received_at' => now(),
            'last_error' => 'payment_conflict',
        ]);
        config(['services.telegram.token' => 'local-test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        $this->artisan('payments:alerts')->assertSuccessful();
        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertDatabaseCount('payment_notification_outbox', 2);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'notification_type' => 'external_calendar_conflict',
            'channel' => 'email',
        ]);
        $this->assertDatabaseMissing('payment_notification_outbox', [
            'notification_type' => 'payment_conflict',
        ]);
        $this->assertDatabaseMissing('payment_notification_outbox', [
            'notification_type' => 'payment_event_review',
        ]);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'notification_type' => 'external_calendar_conflict',
            'channel' => 'email',
            'recipient' => $owner->email,
            'state' => 'sent',
        ]);
        $this->assertDatabaseHas('payment_notification_outbox', [
            'notification_type' => 'external_calendar_conflict',
            'channel' => 'telegram',
            'recipient' => 'telegram-calendar-owner',
            'state' => 'sent',
        ]);
        Mail::assertSent(PaymentOperationsAlertMail::class, fn (PaymentOperationsAlertMail $mail): bool => $mail->hasTo($owner->email)
            && str_contains($mail->render(), 'airbnb-reservation-42'));
        Http::assertSentCount(1);

        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
        ]);
        $this->actingAs($admin)
            ->get(route('admin.payment-alerts.index'))
            ->assertOk()
            ->assertSee('Conflitti con calendari esterni')
            ->assertSee('airbnb-reservation-42')
            ->assertSee('Segna come risolto');

        $this->post(route('admin.payment-alerts.external-conflicts.resolve', $conflict), [
            'resolution_note' => 'Verificato con il portale; date riallineate.',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('payment_conflicts', [
            'id' => $conflict->id,
            'state' => PaymentConflict::STATE_RESOLVED,
            'resolution_note' => 'Verificato con il portale; date riallineate.',
            'resolved_by' => $admin->id,
        ]);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->actingAs($admin)
            ->get(route('admin.payment-alerts.index'))
            ->assertSee('Nessun conflitto con calendari esterni aperto.')
            ->assertDontSee('airbnb-reservation-42');
    }

    public function test_verified_approved_payment_sends_one_localized_message_to_each_recipient(): void
    {
        $owner = $this->createOwner();
        $keeperRole = Role::query()->where('name', 'host_keeper')->firstOrFail();
        $keepers = collect([
            User::factory()->create(['role_id' => $keeperRole->id, 'email' => 'keeper-one@example.test']),
            User::factory()->create(['role_id' => $keeperRole->id, 'email' => 'keeper-two@example.test']),
        ]);
        [$booking, $offer, $attempt] = $this->createApprovedPaymentContext();
        $service = app(PaymentOfferService::class);

        $confirmedBooking = $service->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now()->subMinute(),
        );
        $repeatedBooking = $service->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now()->subMinute(),
        );

        $this->assertTrue($booking->is($confirmedBooking));
        $this->assertTrue($booking->is($repeatedBooking));
        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertDatabaseCount('payment_notification_outbox', 4);
        $this->assertSame(1, PaymentNotificationOutbox::query()
            ->where('notification_type', 'stripe_guest_confirmation')
            ->where('state', 'sent')
            ->count());
        $this->assertSame(1, PaymentNotificationOutbox::query()
            ->where('notification_type', 'stripe_owner_notice')
            ->where('state', 'sent')
            ->count());
        $this->assertSame(2, PaymentNotificationOutbox::query()
            ->where('notification_type', 'stripe_host_keeper_summary')
            ->where('state', 'sent')
            ->count());
        $this->assertNotNull($booking->fresh()->payment_received_sent_at);

        Mail::assertSent(BookingPaymentReceivedMail::class, function (BookingPaymentReceivedMail $mail) use ($booking): bool {
            return $mail->hasTo('stripe-guest@example.test')
                && $mail->hasBcc(config('apartment.email'))
                && $mail->booking->is($booking)
                && $mail->paymentOffer?->amount_cents === 65025
                && str_contains($mail->render(), 'Payment received, booking confirmed');
        });
        Mail::assertSent(PaymentOperationsAlertMail::class, function (PaymentOperationsAlertMail $mail) use ($owner): bool {
            return $mail->hasTo($owner->email)
                && str_contains($mail->render(), '€ 650,25');
        });
        Mail::assertSent(StripeBookingHostKeeperMail::class, 2);

        foreach ($keepers as $keeper) {
            Mail::assertSent(StripeBookingHostKeeperMail::class, fn (StripeBookingHostKeeperMail $mail): bool => $mail->hasTo($keeper->email)
                && $mail->booking->is($booking));
        }

        $hostKeeperMail = new StripeBookingHostKeeperMail($booking);
        $hostKeeperHtml = $hostKeeperMail->render();
        $this->assertStringNotContainsString('650.25', $hostKeeperHtml);
        $this->assertStringNotContainsString('650,25', $hostKeeperHtml);

        foreach (['it', 'en', 'fr', 'de'] as $locale) {
            $guestHtml = (new BookingPaymentReceivedMail($booking, $offer, $attempt->fresh()))
                ->locale($locale)
                ->render();
            $hostKeeperHtml = (new StripeBookingHostKeeperMail($booking))
                ->locale($locale)
                ->render();

            $this->assertStringContainsString(__('app.stripe_payment_confirmation_title', [], $locale), $guestHtml);
            $this->assertStringContainsString(__('app.stripe_host_keeper_title', [], $locale), $hostKeeperHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_google_maps', [], $locale), $guestHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_apple_maps', [], $locale), $guestHtml);
            $this->assertStringContainsString(__('app.booking_payment_received_mail_openstreetmap', [], $locale), $guestHtml);
            $this->assertStringContainsString('€ '.match ($locale) {
                'en' => '650.25',
                default => '650,25',
            }, $guestHtml);
        }
    }

    public function test_failed_guest_confirmation_delivery_is_retryable_without_repeating_the_payment(): void
    {
        [$booking, $offer, $attempt] = $this->createApprovedPaymentContext();
        app(PaymentOfferService::class)->finalizeVerifiedPayment(
            $attempt->id,
            $offer->amount_cents,
            'EUR',
            now(),
        );
        $notification = PaymentNotificationOutbox::query()
            ->where('notification_type', 'stripe_guest_confirmation')
            ->firstOrFail();

        $mailManager = app('mail.manager');
        $pendingMail = \Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('locale')->once()->with('en')->andReturnSelf();
        $pendingMail->shouldReceive('send')->once()->andThrow(new TransportException('SMTP unavailable.'));
        Mail::shouldReceive('to')
            ->once()
            ->with('stripe-guest@example.test')
            ->andReturn($pendingMail);

        $this->artisan('payments:alerts')->assertSuccessful();
        $this->assertSame('failed', $notification->fresh()->state);
        $this->assertSame('email_delivery_failed', $notification->fresh()->last_error);
        $this->assertSame(1, $notification->fresh()->delivery_attempts);
        $this->assertNull($booking->fresh()->payment_received_sent_at);

        $notification->update(['available_at' => now()->subMinute()]);
        $this->assertTrue($notification->fresh()->available_at->lte(now()));
        Mail::swap($mailManager);
        Mail::fake();
        $this->artisan('payments:alerts')->assertSuccessful();

        $this->assertSame(2, $notification->fresh()->delivery_attempts, (string) $notification->fresh()->last_error);
        $this->assertSame('sent', $notification->fresh()->state, (string) $notification->fresh()->last_error);
        $this->assertNotNull($booking->fresh()->payment_received_sent_at);
        $this->assertTrue($booking->fresh()->income_paid);
        Mail::assertSent(BookingPaymentReceivedMail::class, fn (BookingPaymentReceivedMail $mail): bool => $mail->hasTo('stripe-guest@example.test'));
    }

    private function createOwner(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::query()->where('name', 'host_owner')->value('id'),
            'payment_enabled' => true,
        ], $attributes));
    }

    /**
     * @return array{Booking, PaymentOffer, PaymentAttempt}
     */
    private function createApprovedPaymentContext(): array
    {
        $person = Person::create([
            'first_name' => 'Stripe',
            'last_name' => 'Guest',
            'email' => 'stripe-guest@example.test',
            'phone' => '3331234567',
            'phone_prefix' => '+39',
        ]);
        $booking = Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-20',
            'checkout' => '2030-07-23',
            'adults' => 2,
            'source' => 'form',
            'locale' => 'en',
            'income_amount' => '650.25',
            'income_paid' => false,
        ]);
        $offer = PaymentOffer::create([
            'booking_id' => $booking->id,
            'flow' => PaymentOffer::FLOW_APPROVED_REQUEST,
            'state' => PaymentOffer::STATE_OPEN,
            'public_token_hash' => hash('sha256', Str::random(64)),
            'idempotency_key' => (string) Str::uuid(),
            'checkin' => $booking->checkin,
            'checkout' => $booking->checkout,
            'amount_cents' => 65025,
            'currency' => 'EUR',
            'locale' => 'en',
            'policy_snapshot' => [],
            'sent_at' => now(),
        ]);
        $attempt = PaymentAttempt::create([
            'payment_offer_id' => $offer->id,
            'provider' => 'stripe',
            'state' => PaymentAttempt::STATE_PROCESSING,
            'provider_idempotency_key' => (string) Str::uuid(),
            'livemode' => false,
            'amount_cents' => 65025,
            'currency' => 'EUR',
            'processing_at' => now(),
        ]);

        return [$booking, $offer, $attempt];
    }

    private function createProcessingAttempt(Carbon $processingAt): PaymentAttempt
    {
        $person = Person::create(['first_name' => 'Test', 'last_name' => 'Guest']);
        $booking = Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-20',
            'checkout' => '2030-07-23',
            'adults' => 2,
            'source' => 'direct',
            'income_amount' => '650.25',
            'income_paid' => false,
        ]);
        $offer = PaymentOffer::create([
            'booking_id' => $booking->id,
            'flow' => PaymentOffer::FLOW_APPROVED_REQUEST,
            'state' => PaymentOffer::STATE_PROCESSING,
            'public_token_hash' => hash('sha256', Str::random(64)),
            'idempotency_key' => (string) Str::uuid(),
            'checkin' => $booking->checkin,
            'checkout' => $booking->checkout,
            'amount_cents' => 65025,
            'currency' => 'EUR',
            'locale' => 'it',
            'policy_snapshot' => [],
            'sent_at' => now(),
        ]);

        return PaymentAttempt::create([
            'payment_offer_id' => $offer->id,
            'provider' => 'stripe',
            'state' => PaymentAttempt::STATE_PROCESSING,
            'provider_idempotency_key' => (string) Str::uuid(),
            'livemode' => false,
            'amount_cents' => 65025,
            'currency' => 'EUR',
            'processing_at' => $processingAt,
        ]);
    }
}
