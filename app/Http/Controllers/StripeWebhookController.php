<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentWebhookService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentWebhookService $webhook): Response
    {
        try {
            $webhook->receive($request->getContent(), (string) $request->header('Stripe-Signature', ''));
        } catch (PaymentGatewayException $exception) {
            Log::warning('Stripe webhook verification failed.', ['provider_code' => $exception->providerCode]);

            return response('', $exception->providerCode === 'invalid_notification' ? 400 : 503);
        }

        return response('', 200);
    }
}
