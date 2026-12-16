<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentStatus;
use App\Services\Payments\StripePaymentGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Tests\Fakes\Payments\FakeStripeHttpClient;
use Tests\TestCase;

class StripePaymentGatewayTest extends TestCase
{
    private FakeStripeHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'apartment.name' => 'La Caracola',
            'services.stripe.mode' => 'test',
        ]);
        $this->http = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->http);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());

        parent::tearDown();
    }

    public function test_embedded_checkout_uses_only_the_persisted_eur_amount_and_attempt_idempotency_key(): void
    {
        $offer = $this->offer();
        $attempt = $this->attempt($offer);
        $expiresAt = now()->addMinutes(30)->timestamp;
        $this->http->responses[] = [
            'id' => 'cs_test_embedded',
            'object' => 'checkout.session',
            'client_secret' => 'cs_test_embedded_secret',
            'status' => 'open',
            'payment_status' => 'unpaid',
            'expires_at' => $expiresAt,
            'payment_intent' => 'pi_test_embedded',
        ];
        $gateway = new StripePaymentGateway(new StripeClient([
            'api_key' => 'sk_test_local',
            'max_network_retries' => 0,
        ]));

        $session = $gateway->createCheckout(
            $offer,
            $attempt,
            'https://example.test/it/pagamento/token?session_id={CHECKOUT_SESSION_ID}',
        );

        $request = $this->http->requests[0];
        $params = $request['params'];

        $this->assertSame('POST', strtoupper($request['method']));
        $this->assertStringEndsWith('/v1/checkout/sessions', $request['url']);
        $this->assertSame('embedded', $params['ui_mode']);
        $this->assertSame('payment', $params['mode']);
        $this->assertSame('if_required', $params['redirect_on_completion']);
        $this->assertSame(40250, $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('eur', $params['line_items'][0]['price_data']['currency']);
        $this->assertSame(1, $params['line_items'][0]['quantity']);
        $this->assertGreaterThanOrEqual(now()->addMinutes(30)->timestamp, $params['expires_at']);
        $this->assertLessThanOrEqual(now()->addMinutes(32)->timestamp, $params['expires_at']);
        $this->assertSame((string) $attempt->id, $params['metadata']['payment_attempt_id']);
        $this->assertSame((string) $offer->id, $params['metadata']['payment_offer_id']);
        $this->assertSame(
            'https://example.test/it/pagamento/token?session_id={CHECKOUT_SESSION_ID}',
            $params['return_url'],
        );
        $this->assertContains('Idempotency-Key: '.$attempt->provider_idempotency_key, $request['headers']);
        $this->assertSame('cs_test_embedded', $session->sessionId);
        $this->assertSame('cs_test_embedded_secret', $session->clientSecret);
        $this->assertSame(PaymentStatus::OPEN, $session->status);
    }

    public function test_verified_notification_is_normalized_to_provider_independent_event_data(): void
    {
        $secret = 'whsec_local_test';
        config(['services.stripe.webhook_secret' => $secret]);
        $timestamp = now()->timestamp;
        $payload = json_encode([
            'id' => 'evt_test_checkout',
            'object' => 'event',
            'created' => $timestamp,
            'livemode' => false,
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_embedded',
                    'object' => 'checkout.session',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'amount_total' => 40250,
                    'currency' => 'eur',
                    'payment_intent' => 'pi_test_embedded',
                    'metadata' => [
                        'payment_offer_id' => '12',
                        'payment_attempt_id' => '34',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local']));

        $event = $gateway->verifyNotification($payload, "t={$timestamp},v1={$signature}");

        $this->assertSame('evt_test_checkout', $event->providerEventId);
        $this->assertSame(PaymentStatus::SUCCEEDED, $event->status);
        $this->assertSame(12, $event->offerId);
        $this->assertSame(34, $event->attemptId);
        $this->assertSame('cs_test_embedded', $event->checkoutSessionId);
        $this->assertSame('pi_test_embedded', $event->paymentId);
        $this->assertSame(40250, $event->amountCents);
        $this->assertSame('EUR', $event->currency);
        $this->assertFalse($event->livemode);
    }

    public function test_invalid_notification_signature_is_rejected(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_local_test']);
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local']));

        $this->expectException(PaymentGatewayException::class);
        $gateway->verifyNotification(
            '{"id":"evt_tampered","object":"event","type":"checkout.session.completed","data":{"object":{}}}',
            't=1,v1=invalid',
        );
    }

    public function test_signed_malformed_notification_is_rejected_as_a_gateway_error(): void
    {
        $secret = 'whsec_local_test';
        config(['services.stripe.webhook_secret' => $secret]);
        $timestamp = now()->timestamp;
        $payload = '{invalid-json';
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local']));

        $this->expectException(PaymentGatewayException::class);
        $gateway->verifyNotification($payload, "t={$timestamp},v1={$signature}");
    }

    public function test_reconciliation_checks_expanded_stripe_payment_and_captured_charge(): void
    {
        $offer = $this->offer();
        $attempt = $this->attempt($offer);
        $attempt->provider_checkout_session_id = 'cs_test_embedded';
        $attempt->provider_payment_id = 'pi_test_embedded';
        $this->http->responses[] = $this->stripePaymentSession('complete', 'paid', 'succeeded');
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $snapshot = $gateway->inspectAttempt($attempt);

        $this->assertSame(PaymentStatus::SUCCEEDED, $snapshot->status);
        $this->assertSame(40250, $snapshot->amountCents);
        $this->assertSame('pi_test_embedded', $snapshot->paymentId);
        $this->assertSame(1700000000, $snapshot->paidAt?->getTimestamp());
        $this->assertSame(['payment_intent.latest_charge'], $this->http->requests[0]['params']['expand']);
    }

    public function test_financial_snapshot_verifies_fee_refund_and_dispute_history(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->provider_payment_id = 'pi_test_embedded';
        $metadata = ['payment_offer_id' => '12', 'payment_attempt_id' => '34'];
        $this->http->responses = [
            [
                'id' => 'pi_test_embedded',
                'object' => 'payment_intent',
                'status' => 'succeeded',
                'livemode' => false,
                'amount' => 40250,
                'amount_received' => 40250,
                'currency' => 'eur',
                'metadata' => $metadata,
                'latest_charge' => [
                    'id' => 'ch_test_embedded',
                    'object' => 'charge',
                    'payment_intent' => 'pi_test_embedded',
                    'paid' => true,
                    'captured' => true,
                    'livemode' => false,
                    'amount' => 40250,
                    'currency' => 'eur',
                    'created' => 1700000000,
                    'balance_transaction' => [
                        'id' => 'txn_test_embedded',
                        'object' => 'balance_transaction',
                        'amount' => 40250,
                        'fee' => 1200,
                        'net' => 39050,
                        'currency' => 'eur',
                    ],
                ],
            ],
            [
                'object' => 'list',
                'data' => [[
                    'id' => 're_test_embedded',
                    'object' => 'refund',
                    'charge' => 'ch_test_embedded',
                    'status' => 'succeeded',
                    'amount' => 5000,
                    'currency' => 'eur',
                    'reason' => 'requested_by_customer',
                    'created' => 1700000100,
                ]],
                'has_more' => false,
                'url' => '/v1/refunds',
            ],
            [
                'object' => 'list',
                'data' => [[
                    'id' => 'dp_test_embedded',
                    'object' => 'dispute',
                    'charge' => 'ch_test_embedded',
                    'status' => 'needs_response',
                    'amount' => 40250,
                    'currency' => 'eur',
                    'reason' => 'fraudulent',
                    'created' => 1700000200,
                ]],
                'has_more' => false,
                'url' => '/v1/disputes',
            ],
        ];
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $snapshot = $gateway->inspectFinancials($attempt);

        $this->assertSame('ch_test_embedded', $snapshot->chargeId);
        $this->assertSame(40250, $snapshot->grossAmountCents);
        $this->assertSame(1200, $snapshot->feeCents);
        $this->assertSame(39050, $snapshot->netCents);
        $this->assertSame(1700000000, $snapshot->paidAt->getTimestamp());
        $this->assertSame('re_test_embedded', $snapshot->refunds[0]['id']);
        $this->assertSame(5000, $snapshot->refunds[0]['amount_cents']);
        $this->assertSame('dp_test_embedded', $snapshot->disputes[0]['id']);
        $this->assertCount(3, $this->http->requests);
        $this->assertStringEndsWith('/v1/payment_intents/pi_test_embedded', $this->http->requests[0]['url']);
        $this->assertSame(['latest_charge.balance_transaction'], $this->http->requests[0]['params']['expand']);
    }

    public function test_expired_session_with_processing_intent_does_not_confirm_safe_expiry(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->provider_checkout_session_id = 'cs_test_embedded';
        $attempt->provider_payment_id = 'pi_test_embedded';
        $this->http->responses[] = $this->stripePaymentSession('expired', 'unpaid', 'processing');
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $this->assertSame(PaymentStatus::UNKNOWN, $gateway->inspectAttempt($attempt)->status);
    }

    public function test_open_session_with_processing_intent_is_not_expired(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->provider_checkout_session_id = 'cs_test_embedded';
        $attempt->provider_payment_id = 'pi_test_embedded';
        $this->http->responses[] = $this->stripePaymentSession('open', 'unpaid', 'processing');
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $this->assertSame(PaymentStatus::PROCESSING, $gateway->inspectAttempt($attempt, expireOpen: true)->status);
        $this->assertCount(1, $this->http->requests);
    }

    public function test_payment_intent_can_recover_an_unrecorded_checkout_session(): void
    {
        $attempt = $this->attempt($this->offer());
        $this->http->responses[] = [
            'object' => 'list',
            'data' => [['id' => 'cs_test_embedded', 'object' => 'checkout.session']],
            'has_more' => false,
            'url' => '/v1/checkout/sessions',
        ];
        $this->http->responses[] = $this->stripePaymentSession('complete', 'paid', 'succeeded');
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $snapshot = $gateway->inspectAttempt($attempt, paymentId: 'pi_test_embedded');

        $this->assertSame('cs_test_embedded', $snapshot->sessionId);
        $this->assertSame(PaymentStatus::SUCCEEDED, $snapshot->status);
        $this->assertSame('pi_test_embedded', $this->http->requests[0]['params']['payment_intent']);
    }

    public function test_claimed_creation_recovers_a_missing_session_by_attempt_metadata(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->created_at = now()->subMinutes(5);
        $attempt->provider_snapshot = ['checkout_creation_started' => true];
        $this->http->responses[] = [
            'object' => 'list',
            'data' => [[
                'id' => 'cs_test_embedded',
                'object' => 'checkout.session',
                'metadata' => ['payment_offer_id' => '12', 'payment_attempt_id' => '34'],
            ]],
            'has_more' => false,
            'url' => '/v1/checkout/sessions',
        ];
        $this->http->responses[] = $this->stripePaymentSession('complete', 'paid', 'succeeded');
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $snapshot = $gateway->inspectAttempt($attempt);

        $this->assertSame('cs_test_embedded', $snapshot->sessionId);
        $this->assertSame(PaymentStatus::SUCCEEDED, $snapshot->status);
        $this->assertSame($attempt->created_at->getTimestamp() - 60, $this->http->requests[0]['params']['created']['gte']);
    }

    public function test_session_recovery_does_not_choose_between_duplicate_matching_sessions(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->created_at = now()->subMinutes(5);
        $attempt->provider_snapshot = ['checkout_creation_started' => true];
        $metadata = ['payment_offer_id' => '12', 'payment_attempt_id' => '34'];
        $this->http->responses[] = [
            'object' => 'list',
            'data' => [
                ['id' => 'cs_first', 'object' => 'checkout.session', 'metadata' => $metadata],
                ['id' => 'cs_second', 'object' => 'checkout.session', 'metadata' => $metadata],
            ],
            'has_more' => false,
            'url' => '/v1/checkout/sessions',
        ];
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $this->expectException(PaymentGatewayException::class);
        $gateway->inspectAttempt($attempt);
    }

    public function test_reconciliation_rejects_mismatched_stripe_metadata(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->provider_checkout_session_id = 'cs_test_embedded';
        $response = $this->stripePaymentSession('complete', 'paid', 'succeeded');
        $response['metadata']['payment_attempt_id'] = '999';
        $this->http->responses[] = $response;
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $this->expectException(PaymentGatewayException::class);
        $gateway->inspectAttempt($attempt);
    }

    public function test_expired_direct_hold_invalidates_an_open_session_before_reporting_expiry(): void
    {
        $attempt = $this->attempt($this->offer());
        $attempt->provider_checkout_session_id = 'cs_test_embedded';
        $open = $this->stripePaymentSession('open', 'unpaid', 'requires_payment_method');
        $open['payment_intent'] = null;
        $expired = $open;
        $expired['status'] = 'expired';
        $this->http->responses = [$open, $expired, $expired];
        $gateway = new StripePaymentGateway(new StripeClient(['api_key' => 'sk_test_local', 'max_network_retries' => 0]));

        $snapshot = $gateway->inspectAttempt($attempt, expireOpen: true);

        $this->assertSame(PaymentStatus::EXPIRED, $snapshot->status);
        $this->assertStringEndsWith('/v1/checkout/sessions/cs_test_embedded/expire', $this->http->requests[1]['url']);
        $this->assertSame('POST', strtoupper($this->http->requests[1]['method']));
        $this->assertSame('GET', strtoupper($this->http->requests[2]['method']));
    }

    /** @return array<string, mixed> */
    private function stripePaymentSession(string $status, string $paymentStatus, string $intentStatus): array
    {
        $metadata = ['payment_offer_id' => '12', 'payment_attempt_id' => '34'];

        return [
            'id' => 'cs_test_embedded', 'object' => 'checkout.session', 'mode' => 'payment',
            'status' => $status, 'payment_status' => $paymentStatus, 'livemode' => false,
            'amount_total' => 40250, 'currency' => 'eur', 'expires_at' => 1800000000, 'metadata' => $metadata,
            'payment_intent' => [
                'id' => 'pi_test_embedded', 'object' => 'payment_intent', 'status' => $intentStatus,
                'livemode' => false, 'amount' => 40250, 'amount_received' => 40250, 'currency' => 'eur',
                'metadata' => $metadata,
                'latest_charge' => [
                    'id' => 'ch_test_embedded', 'object' => 'charge', 'paid' => true,
                    'captured' => true, 'created' => 1700000000,
                ],
            ],
        ];
    }

    private function offer(): PaymentOffer
    {
        $offer = new PaymentOffer([
            'flow' => PaymentOffer::FLOW_DIRECT,
            'amount_cents' => 40250,
            'currency' => 'EUR',
            'locale' => 'it',
            'checkin' => '2030-07-10',
            'checkout' => '2030-07-13',
            'guest_snapshot' => ['email' => 'guest@example.test'],
            'policy_snapshot' => ['direct_hold_minutes' => 30],
        ]);
        $offer->setAttribute('id', 12);

        return $offer;
    }

    private function attempt(PaymentOffer $offer): PaymentAttempt
    {
        $attempt = new PaymentAttempt([
            'payment_offer_id' => $offer->id,
            'provider' => 'stripe',
            'state' => PaymentAttempt::STATE_CREATED,
            'provider_idempotency_key' => str_repeat('a', 64),
            'livemode' => false,
            'amount_cents' => $offer->amount_cents,
            'currency' => $offer->currency,
        ]);
        $attempt->setAttribute('id', 34);

        return $attempt;
    }
}
