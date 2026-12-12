<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AvailabilityBlock;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentEventInbox;
use App\Models\PaymentOffer;
use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_local_webhook_test';

    private PaymentOffer $offer;

    private PaymentAttempt $attempt;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.mode' => 'test',
            'services.stripe.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        $person = Person::create([
            'first_name' => 'Anna',
            'last_name' => 'Guest',
            'email' => 'anna@example.test',
        ]);
        $booking = Booking::create([
            'person_id' => $person->id,
            'checkin' => '2030-07-20',
            'checkout' => '2030-07-23',
            'adults' => 2,
            'source' => 'direct',
            'locale' => 'it',
            'income_amount' => '650.25',
            'income_paid' => false,
        ]);
        $this->offer = PaymentOffer::create([
            'booking_id' => $booking->id,
            'flow' => PaymentOffer::FLOW_APPROVED_REQUEST,
            'state' => PaymentOffer::STATE_OPEN,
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
        $this->attempt = PaymentAttempt::create([
            'payment_offer_id' => $this->offer->id,
            'provider' => 'stripe',
            'state' => PaymentAttempt::STATE_OPEN,
            'provider_checkout_session_id' => 'cs_test_checkout',
            'provider_payment_id' => 'pi_test_checkout',
            'provider_idempotency_key' => (string) Str::uuid(),
            'livemode' => false,
            'amount_cents' => 65025,
            'currency' => 'EUR',
        ]);
    }

    public function test_signed_event_is_durably_recorded_once_without_confirming_payment(): void
    {
        Log::spy();
        $event = $this->checkoutEvent('evt_checkout');
        $event['data']['object']['customer_details'] = ['email' => 'private@example.test'];
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        $this->sendSigned($payload)->assertOk();
        $this->sendSigned($payload)->assertOk();

        $this->assertDatabaseCount('payment_event_inbox', 1);
        $inbox = PaymentEventInbox::query()->firstOrFail();
        $this->assertSame('received', $inbox->state);
        $this->assertSame($this->attempt->id, $inbox->payment_attempt_id);
        $this->assertSame('succeeded', $inbox->normalized_payload['status']);
        $this->assertSame(65025, $inbox->normalized_payload['amount_cents']);
        $this->assertSame($event['created'], $inbox->provider_created_at->getTimestamp());
        Log::shouldNotHaveReceived('error');
        $this->assertStringNotContainsString('private@example.test', json_encode($inbox->normalized_payload, JSON_THROW_ON_ERROR));
        $this->assertUnchangedPayment();
    }

    public function test_invalid_signature_and_signed_malformed_payload_are_rejected(): void
    {
        $payload = json_encode($this->checkoutEvent('evt_tampered'), JSON_THROW_ON_ERROR);
        $signature = $this->signature($payload);

        $this->postRaw($payload.' ', $signature)->assertStatus(400);
        $this->sendSigned('{invalid')->assertStatus(400);
        $this->sendSigned('null')->assertStatus(400);
        $this->sendSigned('{}')->assertStatus(400);
        $event = $this->checkoutEvent('evt_missing_mode');
        unset($event['livemode']);
        $this->sendSigned(json_encode($event, JSON_THROW_ON_ERROR))->assertStatus(400);
        $this->assertDatabaseCount('payment_event_inbox', 0);
        $this->assertUnchangedPayment();
    }

    public function test_valid_direct_checkout_event_keeps_its_hold_until_finalization(): void
    {
        $block = AvailabilityBlock::create([
            'start_date' => $this->offer->checkin,
            'end_date' => $this->offer->checkout,
            'reason' => 'pending_payment',
        ]);
        $this->offer->update([
            'flow' => PaymentOffer::FLOW_DIRECT,
            'booking_id' => null,
            'availability_block_id' => $block->id,
            'hold_expires_at' => now()->addMinutes(30),
        ]);

        $this->sendSigned(json_encode($this->checkoutEvent('evt_direct'), JSON_THROW_ON_ERROR))->assertOk();

        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_direct',
            'state' => 'received',
            'payment_attempt_id' => $this->attempt->id,
        ]);
        $this->assertDatabaseHas('availability_blocks', ['id' => $block->id, 'reason' => 'pending_payment']);
        $this->assertNull($this->offer->fresh()->booking_id);
        $this->assertSame(PaymentOffer::STATE_OPEN, $this->offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_OPEN, $this->attempt->fresh()->state);
    }

    public function test_duplicate_event_keeps_its_instant_during_daylight_saving_transition(): void
    {
        Log::spy();
        $event = $this->checkoutEvent('evt_dst');
        $event['created'] = (new \DateTimeImmutable('2020-10-25T01:30:00+00:00'))->getTimestamp();
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        $this->sendSigned($payload)->assertOk();
        $this->sendSigned($payload)->assertOk();

        $inbox = PaymentEventInbox::query()->where('provider_event_id', 'evt_dst')->firstOrFail();
        $this->assertSame($event['created'], $inbox->normalized_payload['occurred_at_epoch']);
        $this->assertSame($event['created'], $inbox->provider_created_at->getTimestamp());
        Log::shouldNotHaveReceived('error');
    }

    public function test_duplicate_event_tolerates_database_json_key_reordering(): void
    {
        Log::spy();
        $payload = json_encode($this->checkoutEvent('evt_key_order'), JSON_THROW_ON_ERROR);
        $this->sendSigned($payload)->assertOk();
        $inbox = PaymentEventInbox::query()->where('provider_event_id', 'evt_key_order')->firstOrFail();
        $stored = $inbox->normalized_payload;
        $stored['details'] = array_reverse($stored['details'], true);
        $inbox->update(['normalized_payload' => array_reverse($stored, true)]);

        $this->sendSigned($payload)->assertOk();

        $this->assertDatabaseCount('payment_event_inbox', 1);
        Log::shouldNotHaveReceived('error');
    }

    public function test_signed_mismatches_are_quarantined_without_confirming_payment(): void
    {
        $cases = [
            'mode_mismatch' => ['livemode', true],
            'account_mismatch' => ['account', 'acct_other'],
            'amount_mismatch' => ['data.object.amount_total', 65026],
            'currency_mismatch' => ['data.object.currency', 'usd'],
            'attempt_mismatch' => ['data.object.metadata.payment_attempt_id', '999999'],
            'offer_mismatch' => ['data.object.metadata.payment_offer_id', '999999'],
            'session_mismatch' => ['data.object.id', 'cs_other'],
            'payment_mismatch' => ['data.object.payment_intent', 'pi_other'],
            'payment_status_mismatch' => ['data.object.status', 'expired'],
            'unsupported_event' => ['data.object.object', 'payment_intent'],
        ];

        foreach ($cases as $name => [$path, $value]) {
            $event = $this->checkoutEvent('evt_'.$name);
            data_set($event, $path, $value);

            $this->sendSigned(json_encode($event, JSON_THROW_ON_ERROR))->assertOk();
            $inbox = PaymentEventInbox::query()->where('provider_event_id', 'evt_'.$name)->firstOrFail();
            $this->assertSame('review', $inbox->state, $name);
            $this->assertNotNull($inbox->last_error, $name);
        }

        $this->assertDatabaseCount('payment_event_inbox', count($cases));
        $this->assertUnchangedPayment();
    }

    public function test_unpaid_checkout_completion_is_recorded_as_processing_not_success(): void
    {
        $event = $this->checkoutEvent('evt_pending');
        $event['data']['object']['payment_status'] = 'unpaid';

        $this->sendSigned(json_encode($event, JSON_THROW_ON_ERROR))->assertOk();

        $inbox = PaymentEventInbox::query()->where('provider_event_id', 'evt_pending')->firstOrFail();
        $this->assertSame('received', $inbox->state);
        $this->assertSame('processing', $inbox->normalized_payload['status']);
        $this->assertUnchangedPayment();
    }

    public function test_reordered_events_and_reused_event_ids_do_not_change_payment_or_overwrite_inbox(): void
    {
        $intent = $this->checkoutEvent('evt_intent');
        $intent['type'] = 'payment_intent.succeeded';
        $intent['data']['object'] = [
            'id' => 'pi_test_checkout',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 65025,
            'amount_received' => 65025,
            'currency' => 'eur',
            'metadata' => [
                'payment_offer_id' => (string) $this->offer->id,
                'payment_attempt_id' => (string) $this->attempt->id,
            ],
        ];
        $checkout = $this->checkoutEvent('evt_session');

        $this->sendSigned(json_encode($intent, JSON_THROW_ON_ERROR))->assertOk();
        $this->sendSigned(json_encode($checkout, JSON_THROW_ON_ERROR))->assertOk();
        $checkout['data']['object']['amount_total'] = 1;
        $this->sendSigned(json_encode($checkout, JSON_THROW_ON_ERROR))->assertOk();

        $this->assertDatabaseCount('payment_event_inbox', 2);
        $this->assertSame('received', PaymentEventInbox::query()->where('provider_event_id', 'evt_intent')->value('state'));
        $stored = PaymentEventInbox::query()->where('provider_event_id', 'evt_session')->firstOrFail();
        $this->assertSame('received', $stored->state);
        $this->assertSame(65025, $stored->normalized_payload['amount_cents']);
        $this->assertUnchangedPayment();
    }

    public function test_unidentified_provider_payment_and_partial_receipt_require_review(): void
    {
        $intent = $this->checkoutEvent('evt_partial');
        $intent['type'] = 'payment_intent.succeeded';
        $intent['data']['object'] = [
            'id' => 'pi_test_checkout',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 65025,
            'amount_received' => 100,
            'currency' => 'eur',
            'metadata' => [
                'payment_offer_id' => (string) $this->offer->id,
                'payment_attempt_id' => (string) $this->attempt->id,
            ],
        ];
        $this->sendSigned(json_encode($intent, JSON_THROW_ON_ERROR))->assertOk();
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_partial',
            'state' => 'review',
            'last_error' => 'payment_status_mismatch',
        ]);

        $this->attempt->update(['provider_payment_id' => null]);
        $intent['id'] = 'evt_unidentified';
        $intent['data']['object']['amount_received'] = 65025;
        $this->sendSigned(json_encode($intent, JSON_THROW_ON_ERROR))->assertOk();
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_unidentified',
            'state' => 'review',
            'last_error' => 'payment_mismatch',
        ]);
        $this->assertUnchangedPayment();
    }

    public function test_event_arriving_before_provider_session_is_saved_stays_in_review_on_retry(): void
    {
        $this->attempt->update(['provider_checkout_session_id' => null]);
        $event = $this->checkoutEvent('evt_early');
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        $this->sendSigned($payload)->assertOk();
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_early',
            'state' => 'review',
            'last_error' => 'session_mismatch',
        ]);
        $this->attempt->update(['provider_checkout_session_id' => 'cs_test_checkout']);
        $this->sendSigned($payload)->assertOk();

        $this->assertDatabaseCount('payment_event_inbox', 1);
        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_early',
            'state' => 'review',
        ]);
        $this->assertUnchangedPayment();
    }

    public function test_late_success_for_a_cancelled_offer_is_quarantined(): void
    {
        $this->offer->update(['state' => PaymentOffer::STATE_CANCELLED, 'revoked_at' => now()]);
        $this->attempt->update(['state' => PaymentAttempt::STATE_EXPIRED]);

        $this->sendSigned(json_encode($this->checkoutEvent('evt_late'), JSON_THROW_ON_ERROR))->assertOk();

        $this->assertDatabaseHas('payment_event_inbox', [
            'provider_event_id' => 'evt_late',
            'state' => 'review',
            'last_error' => 'state_mismatch',
        ]);
        $this->assertSame(PaymentOffer::STATE_CANCELLED, $this->offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_EXPIRED, $this->attempt->fresh()->state);
        $this->assertFalse($this->offer->booking->fresh()->income_paid);
    }

    public function test_missing_configuration_and_storage_failure_are_not_acknowledged(): void
    {
        $payload = json_encode($this->checkoutEvent('evt_storage'), JSON_THROW_ON_ERROR);
        config(['services.stripe.webhook_secret' => null]);
        $this->sendSigned($payload)->assertStatus(503);
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET, 'services.stripe.mode' => 'invalid']);
        $this->sendSigned($payload)->assertStatus(503);
        config(['services.stripe.mode' => 'test']);
        Schema::drop('payment_event_inbox');

        $this->sendSigned($payload)->assertStatus(500);
        $this->assertUnchangedPayment();
    }

    /** @return array<string, mixed> */
    private function checkoutEvent(string $id): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'created' => time(),
            'livemode' => false,
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_checkout',
                    'object' => 'checkout.session',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'amount_total' => 65025,
                    'currency' => 'eur',
                    'payment_intent' => 'pi_test_checkout',
                    'metadata' => [
                        'payment_offer_id' => (string) $this->offer->id,
                        'payment_attempt_id' => (string) $this->attempt->id,
                    ],
                ],
            ],
        ];
    }

    private function signature(string $payload): string
    {
        $timestamp = time();
        $hash = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        return "t={$timestamp},v1={$hash}";
    }

    private function sendSigned(string $payload): TestResponse
    {
        return $this->postRaw($payload, $this->signature($payload));
    }

    private function postRaw(string $payload, string $signature): TestResponse
    {
        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
    }

    private function assertUnchangedPayment(): void
    {
        $this->assertSame(PaymentOffer::STATE_OPEN, $this->offer->fresh()->state);
        $this->assertSame(PaymentAttempt::STATE_OPEN, $this->attempt->fresh()->state);
        $this->assertFalse($this->offer->booking->fresh()->income_paid);
    }
}
