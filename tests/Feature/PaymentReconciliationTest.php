<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\BookingRequest;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\PaymentRefund;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Services\Payments\GatewayFinancialSnapshot;
use App\Services\Payments\GatewayPaymentSnapshot;
use App\Services\Payments\PaymentFinancialSyncService;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentOfferService;
use App\Services\Payments\PaymentStatus;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use Tests\Fakes\Payments\FakePaymentGateway;
use Tests\TestCase;

class PaymentReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.mode' => 'test', 'services.stripe.webhook_secret' => 'whsec_local_reconciliation']);
        $this->gateway = new FakePaymentGateway;
        $this->gateway->provider = 'stripe';
        $this->app->instance(PaymentGatewayInterface::class, $this->gateway);
    }

    public function test_verified_notification_finalizes_once_and_reordered_events_do_not_reverse_payment(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::SUCCEEDED);
        $event = $this->checkoutEvent($attempt, 'evt_success');

        $this->sendEvent($event);
        $this->sendEvent($event);
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertTrue($offer->booking->fresh()->income_paid);
        $this->assertDatabaseHas('payment_event_inbox', ['provider_event_id' => 'evt_success', 'state' => 'processed']);

        $event['id'] = 'evt_older_processing';
        $event['data']['object']['payment_status'] = 'unpaid';
        $this->sendEvent($event);
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('payment_event_inbox', 2);
    }

    public function test_reconciliation_recovers_a_missed_notification_and_converts_direct_hold_once(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::SUCCEEDED);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseHas('availability_blocks', [
            'id' => $offer->availability_block_id,
            'reason' => 'booked',
            'booking_id' => $offer->fresh()->booking_id,
        ]);
    }

    public function test_refund_event_reconciles_verified_fees_refunds_and_disputes_idempotently(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $paidAt = now()->subDays(3);
        $offer->booking->update([
            'income_includes_parking' => false,
            'parking_paid' => false,
            'cleaning_paid' => false,
            'linen_paid' => false,
        ]);
        $this->gateway->financialSnapshots[$attempt->id] = new GatewayFinancialSnapshot(
            'stripe',
            null,
            false,
            $attempt->id,
            'pi_'.$attempt->id,
            'ch_'.$attempt->id,
            $attempt->amount_cents,
            'EUR',
            now()->subDays(3)->toDateTimeImmutable(),
            1200,
            63825,
            [
                [
                    'id' => 're_partial_'.$attempt->id,
                    'status' => 'succeeded',
                    'amount_cents' => 12000,
                    'currency' => 'EUR',
                    'reason' => 'requested_by_customer',
                    'occurred_at' => now()->subDay()->timestamp,
                ],
                [
                    'id' => 're_remaining_'.$attempt->id,
                    'status' => 'succeeded',
                    'amount_cents' => 53025,
                    'currency' => 'EUR',
                    'reason' => 'requested_by_customer',
                    'occurred_at' => now()->subDay()->timestamp,
                ],
            ],
            [[
                'id' => 'dp_open_'.$attempt->id,
                'status' => 'needs_response',
                'amount_cents' => 20000,
                'currency' => 'EUR',
                'reason' => 'fraudulent',
                'opened_at' => now()->subDay()->timestamp,
                'closed_at' => null,
            ]],
        );
        $event = $this->refundEvent($attempt, 'evt_refund_update');
        $this->sendEvent($event);
        $this->sendEvent($event);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(1200, $attempt->fresh()->fee_cents);
        $this->assertSame(63825, $attempt->fresh()->net_cents);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertTrue($offer->booking->fresh()->income_paid);
        $this->assertSame('ch_'.$attempt->id, $attempt->fresh()->provider_snapshot['stripe_charge_id']);
        $this->assertDatabaseCount('payment_refunds', 2);
        $this->assertDatabaseHas('payment_refunds', [
            'provider_refund_id' => 're_partial_'.$attempt->id,
            'state' => 'succeeded',
            'amount_cents' => 12000,
        ]);
        $this->assertSame(65025, (int) PaymentRefund::query()->sum('amount_cents'));
        $this->assertDatabaseHas('payment_disputes', [
            'provider_dispute_id' => 'dp_open_'.$attempt->id,
            'state' => 'needs_response',
            'amount_cents' => 20000,
        ]);
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_refund_update',
            'state' => 'processed',
        ]);
        $this->assertFalse($offer->booking->fresh()->parking_paid);
        $this->assertFalse($offer->booking->fresh()->cleaning_paid);
        $this->assertFalse($offer->booking->fresh()->linen_paid);
    }

    public function test_unavailable_fee_and_net_are_kept_pending_not_recorded_as_zero(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $paidAt = now()->subMinute();
        $attempt->update(['state' => PaymentAttempt::STATE_PAID, 'paid_at' => $paidAt]);
        $offer->update(['state' => PaymentOffer::STATE_PAID]);
        $offer->booking->update(['income_paid' => true, 'income_paid_at' => $paidAt->toDateString()]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertNull($attempt->fresh()->fee_cents);
        $this->assertNull($attempt->fresh()->net_cents);
        $this->assertTrue($attempt->fresh()->provider_snapshot['fee_pending']);
        $this->assertTrue($attempt->fresh()->provider_snapshot['net_pending']);
        $this->assertNotNull($attempt->fresh()->provider_snapshot['financial_checked_at']);
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $this->actingAs($admin)
            ->get(route('admin.bookings.show', $offer->booking))
            ->assertOk()
            ->assertSee('In attesa dei dati commissione Stripe')
            ->assertSee('In attesa dei dati di liquidazione Stripe');
        $attempt->update(['fee_cents' => 1200, 'net_cents' => 63825]);
        app(PaymentFinancialSyncService::class)->synchronize($attempt->id);
        $this->assertSame(1200, $attempt->fresh()->fee_cents);
        $this->assertSame(63825, $attempt->fresh()->net_cents);
    }

    public function test_unavailable_provider_keeps_expired_hold_and_retry_releases_only_after_definitive_expiry(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $offer->update(['hold_expires_at' => now()->subMinute()]);
        $this->gateway->nextInspectException = new PaymentGatewayException('Unavailable.', true, 'connection_error');

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertDatabaseHas('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentAttempt::STATE_OPEN, $attempt->fresh()->state);

        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::PROCESSING);
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertDatabaseHas('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);

        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::EXPIRED);
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertDatabaseMissing('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentOffer::STATE_EXPIRED, $offer->fresh()->state);
    }

    public function test_created_attempt_without_a_session_cannot_release_an_expired_hold(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $offer->update(['hold_expires_at' => now()->subMinute()]);
        $attempt->update(['state' => PaymentAttempt::STATE_CREATED, 'provider_checkout_session_id' => null, 'provider_payment_id' => null]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertDatabaseHas('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentOffer::STATE_OPEN, $offer->fresh()->state);
    }

    public function test_unresolved_success_notification_prevents_expiry_and_a_second_attempt(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $offer->update(['hold_expires_at' => now()->subMinute()]);
        $this->sendEvent($this->checkoutEvent($attempt, 'evt_success_unresolved'));
        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::EXPIRED);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertDatabaseHas('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentAttempt::STATE_OPEN, $attempt->fresh()->state);
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_success_unresolved',
            'state' => 'received',
            'last_error' => 'unresolved_provider_state',
        ]);
    }

    public function test_unclaimed_checkout_can_release_an_expired_direct_hold(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $offer->update(['hold_expires_at' => now()->subMinute()]);
        $attempt->update([
            'state' => PaymentAttempt::STATE_CREATED,
            'provider_checkout_session_id' => null,
            'provider_payment_id' => null,
            'provider_snapshot' => ['checkout_creation_started' => false],
        ]);
        $blockId = $offer->availability_block_id;

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertDatabaseMissing('availability_blocks', ['id' => $blockId]);
        $this->assertSame(PaymentAttempt::STATE_EXPIRED, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_EXPIRED, $offer->fresh()->state);
    }

    public function test_early_signed_event_recovers_session_identity_and_late_success_is_quarantined(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $attempt->update(['provider_checkout_session_id' => null, 'provider_payment_id' => null]);
        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::SUCCEEDED);
        $this->sendEvent($this->checkoutEvent($attempt, 'evt_early'));
        $this->assertDatabaseHas('payment_event_inbox', ['provider_event_id' => 'evt_early', 'state' => 'review']);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertDatabaseHas('payment_event_inbox', ['provider_event_id' => 'evt_early', 'state' => 'processed']);

        [$lateOffer, $lateAttempt] = $this->approvedOffer('2030-08-20');
        $lateOffer->booking->update(['canceled_at' => now()]);
        $lateOffer->update(['state' => PaymentOffer::STATE_CANCELLED, 'revoked_at' => now()]);
        $lateAttempt->update(['state' => PaymentAttempt::STATE_EXPIRED]);
        $this->gateway->snapshots[$lateAttempt->id] = $this->snapshot($lateAttempt, PaymentStatus::SUCCEEDED);
        $this->sendEvent($this->checkoutEvent($lateAttempt, 'evt_late'));

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentOffer::STATE_CONFLICT, $lateOffer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $lateAttempt->fresh()->state);
        $this->assertFalse($lateOffer->booking->fresh()->income_paid);
        $this->assertDatabaseHas('payment_event_inbox', ['provider_event_id' => 'evt_late', 'state' => 'review', 'last_error' => 'payment_conflict']);
    }

    public function test_mismatched_provider_snapshot_never_finalizes(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $this->gateway->snapshots[$attempt->id] = new GatewayPaymentSnapshot(
            'stripe', null, false, $offer->id, $attempt->id, 'cs_'.$attempt->id, 'pi_'.$attempt->id,
            $attempt->amount_cents - 1, 'EUR', PaymentStatus::SUCCEEDED, now()->addHour()->toDateTimeImmutable(), now()->toDateTimeImmutable(),
        );
        $this->sendEvent($this->checkoutEvent($attempt, 'evt_mismatch'));

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertFalse($offer->booking->fresh()->income_paid);
        $this->assertSame(PaymentOffer::STATE_OPEN, $offer->fresh()->state);
        $this->assertDatabaseHas('payment_event_inbox', ['provider_event_id' => 'evt_mismatch', 'state' => 'review', 'last_error' => 'identity_mismatch']);
    }

    public function test_admin_cannot_cancel_or_delete_an_approved_booking_with_an_unresolved_payment(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $attempt->update(['state' => PaymentAttempt::STATE_UNCERTAIN]);
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)->patch(route('admin.bookings.cancel', $offer->booking))->assertSessionHas('error');
        $this->delete(route('admin.bookings.destroy', $offer->booking))->assertSessionHas('error');
        $this->put(route('admin.bookings.update', $offer->booking), [
            'person_id' => $offer->booking->person_id,
            'checkin' => '2030-07-21',
            'checkout' => '2030-07-24',
            'adults' => 2,
            'source' => 'direct',
            'checkin_reminder_enabled' => 1,
            'income_amount' => '650.25',
        ])->assertSessionHasErrors('checkin');
        $this->post(route('admin.bookings.send-payment-received', $offer->booking))->assertSessionHas('error');

        $this->assertNull($offer->booking->fresh()->canceled_at);
        $this->assertNull($offer->booking->fresh()->deleted_at);
        $this->assertSame('2030-07-20', $offer->booking->fresh()->checkin->toDateString());
        $this->assertFalse($offer->booking->fresh()->income_paid);
        $this->assertSame(PaymentAttempt::STATE_UNCERTAIN, $attempt->fresh()->state);

        $attempt->update(['state' => PaymentAttempt::STATE_PAID]);
        $offer->update(['state' => PaymentOffer::STATE_CONFLICT]);
        $this->patch(route('admin.bookings.cancel', $offer->booking))->assertSessionHas('error');
        $this->assertNull($offer->booking->fresh()->canceled_at);
    }

    public function test_admin_cancels_an_approved_booking_after_stripe_confirms_session_expiry(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        Mail::fake();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->get(route('admin.bookings.edit', $offer->booking))
            ->assertOk()
            ->assertSee('Nessuna email automatica all’ospite')
            ->assertSee('contattalo manualmente');

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('success');

        Mail::assertNothingSent();

        $this->assertSame([$attempt->id], $this->gateway->expired);
        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $offer->fresh()->state);
        $this->assertNotNull($offer->fresh()->revoked_at);
        $this->assertSame(PaymentAttempt::STATE_EXPIRED, $attempt->fresh()->state);
    }

    public function test_admin_cancels_and_revokes_an_approved_offer_without_a_checkout_attempt(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $attempt->delete();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('success');

        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $offer->fresh()->state);
        $this->assertNotNull($offer->fresh()->revoked_at);
        $this->assertSame([], $this->gateway->expired);
    }

    public function test_cancelling_a_paid_booking_keeps_the_verified_payment_and_does_not_issue_a_refund(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $attempt->update(['state' => PaymentAttempt::STATE_PAID, 'paid_at' => now()]);
        $offer->update(['state' => PaymentOffer::STATE_PAID, 'completed_at' => now()]);
        $offer->booking->update(['income_paid' => true, 'income_paid_at' => now()->toDateString()]);
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('success');

        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertTrue($offer->booking->fresh()->income_paid);
        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame([], $this->gateway->expired);
    }

    public function test_owner_must_explicitly_confirm_when_stripe_does_not_confirm_session_expiry(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $this->gateway->expireOverrides[$attempt->id] = PaymentStatus::PROCESSING;
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('error');

        $this->assertNull($offer->booking->fresh()->canceled_at);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);

        $this->gateway->expireOverrides[$attempt->id] = PaymentStatus::EXPIRED;
        $this->patch(route('admin.bookings.cancel', $offer->booking), ['confirm_payment_risk' => '1'])
            ->assertSessionHas('success');

        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $offer->fresh()->state);
    }

    public function test_owner_can_confirm_cancellation_risk_and_a_late_success_stays_unconfirmed_for_manual_refund(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $token = Str::random(64);
        $offer->update(['public_token_hash' => hash('sha256', $token)]);
        $this->gateway->expireOverrides[$attempt->id] = PaymentStatus::PROCESSING;
        Mail::fake();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('confirm_payment_risk_required', true);

        $this->get(route('admin.bookings.edit', $offer->booking))
            ->assertOk()
            ->assertSee('Confermo: cancella nonostante il rischio Stripe')
            ->assertSee('effettuare manualmente il rimborso')
            ->assertSee('Nessuna email automatica all’ospite')
            ->assertSee('contattalo manualmente');

        $this->patch(route('admin.bookings.cancel', $offer->booking), ['confirm_payment_risk' => '1'])
            ->assertSessionHas('warning');

        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertFalse($offer->booking->fresh()->income_paid);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);
        $this->assertSame($admin->id, $offer->fresh()->cancellation_confirmed_by);
        $this->assertTrue($offer->fresh()->cancellation_snapshot['risk_confirmed']);
        $this->assertTrue($offer->fresh()->cancellation_snapshot['risk_remains']);
        $this->assertSame('processing', $offer->fresh()->cancellation_snapshot['attempts'][0]['provider_status']);
        Mail::assertNothingSent();

        $this->gateway->snapshots[$attempt->id] = $this->snapshot($attempt, PaymentStatus::SUCCEEDED);
        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
        $this->assertSame(PaymentOffer::STATE_CONFLICT, $offer->fresh()->state);
        $this->assertNotNull($offer->booking->fresh()->canceled_at);
        $this->assertFalse($offer->booking->fresh()->income_paid);
        Mail::assertNothingSent();

        $this->actingAs($admin)
            ->get(route('admin.bookings.show', $offer->booking))
            ->assertOk()
            ->assertSee('Pagamento Stripe ricevuto dopo la cancellazione')
            ->assertSee('avvia manualmente il rimborso')
            ->assertSee('non è stata confermata');

        $this->get(route('it.payment.show', ['token' => $token]))
            ->assertOk()
            ->assertSee(__('app.payment_checkout_unavailable'));
        $this->post(route('it.payment.session', ['token' => $token]))->assertStatus(410);
    }

    public function test_payment_audit_and_attempt_survive_deletion_of_the_booking_request(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $attempt->update(['state' => PaymentAttempt::STATE_PROCESSING]);
        $request = BookingRequest::create([
            'first_name' => 'Anna',
            'last_name' => 'Guest',
            'email' => 'anna@example.test',
            'checkin' => '2030-07-20',
            'checkout' => '2030-07-23',
            'adults' => 2,
            'terms_accepted_at' => now(),
            'locale' => 'it',
        ]);
        $offer->update(['booking_request_id' => $request->id]);
        $this->gateway->expireOverrides[$attempt->id] = PaymentStatus::PROCESSING;
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('confirm_payment_risk_required', true);
        $this->patch(route('admin.bookings.cancel', $offer->booking), ['confirm_payment_risk' => '1'])
            ->assertSessionHas('warning');

        $request->delete();

        $this->assertNull($offer->fresh()->booking_request_id);
        $this->assertSame($admin->id, $offer->fresh()->cancellation_confirmed_by);
        $this->assertTrue($offer->fresh()->cancellation_snapshot['risk_confirmed']);
        $this->assertDatabaseHas('payment_offers', ['id' => $offer->id]);
        $this->assertDatabaseHas('payment_attempts', ['id' => $attempt->id, 'payment_offer_id' => $offer->id]);
    }

    public function test_admin_cancellation_does_not_release_booking_when_stripe_is_unavailable(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $this->gateway->nextExpireException = new PaymentGatewayException(
            'Fake timeout.',
            true,
            'connection_error',
        );
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('error');

        $this->assertNull($offer->booking->fresh()->canceled_at);
        $this->assertSame(PaymentOffer::STATE_PROCESSING, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PROCESSING, $attempt->fresh()->state);
        $this->assertSame('owner_cancellation_pending', $attempt->fresh()->failure_code);
    }

    public function test_concurrent_verified_payment_prevents_booking_cancellation(): void
    {
        [$offer, $attempt] = $this->approvedOffer();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = User::factory()->create(['role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $this->gateway->duringExpire = function (PaymentAttempt $expiringAttempt): void {
            app(PaymentOfferService::class)->finalizeVerifiedPayment(
                $expiringAttempt->id,
                $expiringAttempt->amount_cents,
                $expiringAttempt->currency,
                now(),
            );
        };

        $this->actingAs($admin)
            ->patch(route('admin.bookings.cancel', $offer->booking))
            ->assertSessionHas('error');

        $this->assertNull($offer->booking->fresh()->canceled_at);
        $this->assertTrue($offer->booking->fresh()->income_paid);
        $this->assertSame(PaymentOffer::STATE_PAID, $offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_PAID, $attempt->fresh()->state);
    }

    public function test_unresolved_success_prevents_manual_release_even_after_the_attempt_became_terminal(): void
    {
        [$offer, $attempt] = $this->directOffer();
        $attempt->update(['state' => PaymentAttempt::STATE_FAILED]);
        $this->sendEvent($this->checkoutEvent($attempt, 'evt_terminal_success'));

        try {
            app(PaymentOfferService::class)->cancelOffer($offer->id);
            $this->fail('A success requiring review must prevent cancellation.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('reconciled', $exception->getMessage());
        }

        $this->assertDatabaseHas('availability_blocks', ['id' => $offer->availability_block_id]);
        $this->assertSame(PaymentOffer::STATE_OPEN, $offer->fresh()->state);
    }

    /** @return array{PaymentOffer, PaymentAttempt} */
    private function approvedOffer(string $checkin = '2030-07-20'): array
    {
        $person = Person::create(['first_name' => 'Anna', 'last_name' => 'Guest']);
        $booking = Booking::create([
            'person_id' => $person->id, 'checkin' => $checkin, 'checkout' => date('Y-m-d', strtotime($checkin.' +3 days')),
            'adults' => 2, 'source' => 'direct', 'income_amount' => '650.25', 'income_paid' => false,
        ]);
        $offer = PaymentOffer::create([
            'booking_id' => $booking->id, 'flow' => PaymentOffer::FLOW_APPROVED_REQUEST, 'state' => PaymentOffer::STATE_OPEN,
            'public_token_hash' => hash('sha256', Str::random(64)), 'idempotency_key' => (string) Str::uuid(),
            'checkin' => $booking->checkin, 'checkout' => $booking->checkout, 'amount_cents' => 65025,
            'currency' => 'EUR', 'locale' => 'it', 'policy_snapshot' => [], 'sent_at' => now(),
        ]);

        return [$offer, $this->attempt($offer)];
    }

    /** @return array{PaymentOffer, PaymentAttempt} */
    private function directOffer(): array
    {
        $block = AvailabilityBlock::create(['start_date' => '2030-09-10', 'end_date' => '2030-09-13', 'reason' => 'pending_payment']);
        $offer = PaymentOffer::create([
            'availability_block_id' => $block->id, 'flow' => PaymentOffer::FLOW_DIRECT, 'state' => PaymentOffer::STATE_OPEN,
            'public_token_hash' => hash('sha256', Str::random(64)), 'idempotency_key' => (string) Str::uuid(),
            'checkin' => '2030-09-10', 'checkout' => '2030-09-13', 'amount_cents' => 65025, 'currency' => 'EUR',
            'locale' => 'it', 'policy_snapshot' => [], 'price_snapshot' => [],
            'guest_snapshot' => ['first_name' => 'Direct', 'last_name' => 'Guest', 'adults' => 2],
            'hold_expires_at' => now()->addMinutes(30),
        ]);

        return [$offer, $this->attempt($offer)];
    }

    private function attempt(PaymentOffer $offer): PaymentAttempt
    {
        $attempt = PaymentAttempt::create([
            'payment_offer_id' => $offer->id, 'provider' => 'stripe', 'state' => PaymentAttempt::STATE_OPEN,
            'provider_idempotency_key' => (string) Str::uuid(), 'livemode' => false, 'amount_cents' => 65025, 'currency' => 'EUR',
        ]);
        $attempt->update(['provider_checkout_session_id' => 'cs_'.$attempt->id, 'provider_payment_id' => 'pi_'.$attempt->id]);

        return $attempt;
    }

    private function snapshot(PaymentAttempt $attempt, PaymentStatus $status): GatewayPaymentSnapshot
    {
        return new GatewayPaymentSnapshot(
            'stripe', null, false, $attempt->payment_offer_id, $attempt->id, 'cs_'.$attempt->id, 'pi_'.$attempt->id,
            65025, 'EUR', $status, now()->addMinutes(30)->toDateTimeImmutable(),
            $status === PaymentStatus::SUCCEEDED ? now()->subMinute()->toDateTimeImmutable() : null,
        );
    }

    /** @return array<string, mixed> */
    private function checkoutEvent(PaymentAttempt $attempt, string $id): array
    {
        return [
            'id' => $id, 'object' => 'event', 'created' => time(), 'livemode' => false, 'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_'.$attempt->id, 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid',
                'amount_total' => 65025, 'currency' => 'eur', 'payment_intent' => 'pi_'.$attempt->id,
                'metadata' => ['payment_offer_id' => (string) $attempt->payment_offer_id, 'payment_attempt_id' => (string) $attempt->id],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function refundEvent(PaymentAttempt $attempt, string $id): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'created' => time(),
            'livemode' => false,
            'type' => 'refund.updated',
            'data' => ['object' => [
                'id' => 're_partial_'.$attempt->id,
                'object' => 'refund',
                'status' => 'succeeded',
                'amount' => 12000,
                'currency' => 'eur',
                'payment_intent' => 'pi_'.$attempt->id,
                'charge' => 'ch_'.$attempt->id,
                'created' => time() - 60,
                'metadata' => [],
            ]],
        ];
    }

    /** @param array<string, mixed> $event */
    private function sendEvent(array $event): void
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_local_reconciliation');
        $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload)->assertOk();
    }
}
