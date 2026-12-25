<?php

declare(strict_types=1);

namespace Fastor\Middleware;

use Fastor\Http\Request;

/** Redirects http to https. Behind a proxy, add TrustedProxyMiddleware first, which knows what the client used. */
class HttpsRedirectMiddleware
{
    public function __invoke(Request $request, callable $next): mixed
    {
        if ($request->scheme() === 'https') {
            return $next($request);
        }
        $host = preg_replace('/:\d+$/', '', (string) $request->header('host', ''));
        $query = $request->swoole()->server['query_string'] ?? '';

        return $request->scope->response->redirect("https://$host{$request->uri()}" . ($query === '' ? '' : "?$query"), 308);
    }
}
