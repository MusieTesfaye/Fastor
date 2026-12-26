# Middleware

Middleware wraps a request: it can look at it, refuse it, and change the response.

```php
use Fastor\Http\Request;

$app->addMiddleware(function (Request $request, callable $next) {
    $response = $next($request);
    return $response->header('X-Request-Id', $request->id());
});
```

`$next()` always returns a `Response`, also when the handler failed. The first one you add is the
outermost. With `middleware: [...]` it is only for a router or one route.

Middleware can be a class with `__invoke(Request $request, callable $next)`. Given as
`addMiddleware(Audit::class)`, it is created with its dependencies.

!!! note
    For "only logged-in users", use [dependencies](security.md#protect-a-group-of-routes). They know
    the user, and show up in the documentation.

## In which order

```php
class Trail
{
    public static array $log = [];
}

$app->get('/trail', fn() => Trail::$log[] = 'handler', middleware: [
    function (Request $request, callable $next) {
        Trail::$log[] = 'outer in';
        $response = $next($request);
        Trail::$log[] = 'outer out';
        return $response;
    },
    function (Request $request, callable $next) {
        Trail::$log[] = 'inner in';
        $response = $next($request);
        Trail::$log[] = 'inner out';
        return $response;
    },
]);
$app->get('/trail/log', fn() => Trail::$log);
```

```http
GET /trail

200
"handler"
```

```http
GET /trail/log

200
["outer in", "inner in", "handler", "inner out", "outer out"]
```

The order is: middleware of the app, of the router, of the route, then `dependencies`, then the handler.

## Refuse a request

Don't call `$next`. Throw, or return a response:

```php
$app->get('/closed', fn() => 'open', middleware: [
    fn(Request $request, callable $next) => date('Y') > 2000 ? abort(503, 'Closed for repairs') : $next($request),
]);
```

```http
GET /closed

503
{"error": "Closed for repairs", "code": 503}
```

## Included

```php
use Fastor\Middleware\{CorsMiddleware, SecurityHeadersMiddleware, TrustedHostMiddleware};

$app->addMiddleware(new CorsMiddleware([
    'allow_origin' => ['https://app.example.com'],
    'allow_credentials' => true,
]));
$app->addMiddleware(new SecurityHeadersMiddleware());
```

| Class | What it does |
|---|---|
| [`CorsMiddleware`](cors.md) | lets scripts of other websites use the API |
| `SecurityHeadersMiddleware` | sets `X-Content-Type-Options`, `X-Frame-Options` and `Referrer-Policy` |
| `TrustedHostMiddleware` | refuses requests for other hosts: `['example.com', '*.example.com']` |
| `HttpsRedirectMiddleware` | redirects http to https |
| `TrustedProxyMiddleware` | finds the real client behind a proxy |

## Behind a proxy

All requests seem to come from nginx then. `TrustedProxyMiddleware` corrects `$request->ip()` and
`$request->scheme()`. Add it before all others, and list the addresses of your proxies: from anyone
else, those headers could be made up.

```php
use Fastor\Middleware\TrustedProxyMiddleware;

$app->addMiddleware(new TrustedProxyMiddleware(['127.0.0.1', '10.0.0.0/8']));
$app->get('/ip', fn(Request $request) => $request->ip());
```

```http
GET /ip
X-Forwarded-For: 203.0.113.9

200
"203.0.113.9"
```
