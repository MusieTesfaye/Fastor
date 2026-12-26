<?php

declare(strict_types=1);

namespace Fastor\Middleware;

use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;

/** Refuses requests for other hosts, which could otherwise end up in links that the app builds. */
class TrustedHostMiddleware
{
    /** @param list<string> $hosts "example.com", or "*.example.com" for all subdomains. */
    public function __construct(private readonly array $hosts) {}

    public function __invoke(Request $request, callable $next): mixed
    {
        $host = strtolower(preg_replace('/:\d+$/', '', (string) $request->header('host', '')));
        foreach ($this->hosts as $allowed) {
            $allowed = strtolower($allowed);
            if ($host === $allowed || (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1)))) {
                return $next($request);
            }
        }

        throw new HttpException(400, 'Unknown host');
    }
}
