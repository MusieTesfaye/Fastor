# Recipe: documentation behind a login

In production, `/docs` is off. This middleware lets only your team see it:

```php
use Fastor\Http\Request;

$app->addMiddleware(function (Request $request, callable $next) {
    if (!preg_match('~^/(docs|openapi\.json)(/|$)~', $request->uri())) {
        return $next($request);
    }
    $sent = (string) $request->header('Authorization', '');
    $expected = 'Basic ' . base64_encode('team:' . env('DOCS_PASSWORD', 'demo'));
    if (hash_equals($expected, $sent)) {
        return $next($request);
    }
    return response()->status(401)->header('WWW-Authenticate', 'Basic realm="Docs"')->text('Please log in');
});
```

Create the app with `new App(docs: true)`, so that the documentation is there in production at all.

```http
GET /openapi.json

401
Please log in
```

```http
GET /openapi.json
Authorization: Basic dGVhbTpkZW1v

200
```

The browser shows its login dialog. Set `DOCS_PASSWORD` in the environment, and use HTTPS.

Hiding the documentation does not protect the API. Every route still needs its own
[check](security.md#protect-a-group-of-routes).
