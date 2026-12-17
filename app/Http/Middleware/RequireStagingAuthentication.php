<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireStagingAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('staging.enabled', false)) {
            return $next($request);
        }

        if (! $request->isSecure()) {
            return response('Staging requires HTTPS.', 400, ['Cache-Control' => 'no-store']);
        }

        if (strtolower($request->getHost()) !== 'stage.lacaracolaandora.com') {
            return response('Staging is available only on its configured host.', 400, ['Cache-Control' => 'no-store']);
        }

        // The Stripe controller still verifies the raw-body signature before accepting this request.
        if ($request->isMethod('POST') && $request->path() === 'api/stripe/webhook') {
            return $next($request);
        }

        $expectedUsername = config('staging.auth.username');
        $expectedPassword = config('staging.auth.password');
        $username = $request->getUser();
        $password = $request->getPassword();

        if (is_string($expectedUsername) && is_string($expectedPassword)
            && is_string($username) && is_string($password)
            && hash_equals($expectedUsername, $username)
            && hash_equals($expectedPassword, $password)) {
            return $next($request);
        }

        return response('Staging access requires authentication.', 401, [
            'WWW-Authenticate' => 'Basic realm="La Caracola staging"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
