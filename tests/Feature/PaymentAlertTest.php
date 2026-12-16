<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\PaymentOperationsAlertMail;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentNotificationOutbox;
use App\Models\PaymentOffer;
use App\Models\Person;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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

    private function createOwner(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::query()->where('name', 'host_owner')->value('id'),
            'payment_enabled' => true,
        ], $attributes));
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
