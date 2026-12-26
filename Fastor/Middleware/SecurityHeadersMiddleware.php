<?php

namespace Fastor\Middleware;

use Fastor\Http\Request;

class SecurityHeadersMiddleware
{
    private array $headers;

    public function __construct(array $headers = [])
    {
        $this->headers = array_merge([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin'
        ], $headers);
    }

    public function __invoke(Request $request, callable $next): mixed
    {
        $response = $next($request);
        foreach ($this->headers as $key => $value) {
            // A route may have set a stricter one.
            if ($response->getHeader($key) === null) {
                $response->header($key, $value);
            }
        }

        return $response;
    }
}
