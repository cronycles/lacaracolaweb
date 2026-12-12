<?php

declare(strict_types=1);

namespace Tests\Fakes\Payments;

use Stripe\HttpClient\ClientInterface;

class FakeStripeHttpClient implements ClientInterface
{
    /**
     * @var list<array{
     *     method: string,
     *     url: string,
     *     headers: list<string>,
     *     params: array<string, mixed>
     * }>
     */
    public array $requests = [];

    /** @var list<array<string, mixed>> */
    public array $responses = [];

    public function request(
        $method,
        $absUrl,
        $headers,
        $params,
        $hasFile,
        $apiMode = 'v1',
        $maxNetworkRetries = null,
    ): array {
        $this->requests[] = [
            'method' => (string) $method,
            'url' => (string) $absUrl,
            'headers' => $headers,
            'params' => $params,
        ];

        return [
            json_encode(array_shift($this->responses) ?? [], JSON_THROW_ON_ERROR),
            200,
            ['request-id' => 'req_fake'],
        ];
    }
}
