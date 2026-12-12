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
