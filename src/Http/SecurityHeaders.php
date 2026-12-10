<?php

declare(strict_types=1);

namespace App\Http;

/**
 * The response headers every API response carries, including health probes.
 * Keep this the only place they are defined.
 */
final class SecurityHeaders
{
    public function __construct(private readonly RequestOrigin $requestOrigin)
    {
    }

    public function apply(Request $request, Response $response): Response
    {
        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

        if ($this->requestOrigin->isHttps($request)) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response->withHeader('X-Request-ID', $request->id());
    }
}
