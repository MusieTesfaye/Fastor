# Middleware classes

In `Fastor\Middleware`. See [Middleware](middleware.md) for how to use and write them.

| Class | Options |
|---|---|
| `CorsMiddleware(array $options)` | `allow_origin`, `allow_methods`, `allow_headers`, `allow_credentials`, `expose_headers`, `max_age`. See [CORS](cors.md#options) |
| `SecurityHeadersMiddleware(array $headers)` | more headers, or other values for the usual three. One that a route has set stays |
| `TrustedHostMiddleware(array $hosts)` | `example.com`, or `*.example.com` for all subdomains. Others get 400 |
| `HttpsRedirectMiddleware()` | redirects with 308, which keeps method and body |
| `TrustedProxyMiddleware(array $proxies)` | addresses or ranges, such as `10.0.0.0/8` |

The function you pass, or `__invoke()` of a class, has two parameters: `Request $request` and
`callable $next`. `$next($request)` returns the `Response`.
