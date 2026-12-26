# The request itself

Parameters are the best way to read input, because they are validated and documented. Take the `Request`
when you need something that has no fixed name or form.

```php
use Fastor\Http\Request;

$app->get('/inspect', fn(Request $request) => [
    'method' => $request->method(),
    'path' => $request->uri(),
    'query' => $request->query(),
    'agent' => $request->header('User-Agent'),
]);
```

```http
GET /inspect?a=1
User-Agent: curl

200
{"method": "GET", "path": "/inspect", "query": {"a": "1"}, "agent": "curl"}
```

Parameters and the request can be mixed in one handler.

## The body as it came

Webhooks are signed. To check the signature you need the exact bytes:

```php
use Fastor\Attributes\Header;

$app->post('/webhook', function (Request $request, #[Header] string $xSignature) {
    $expected = hash_hmac('sha256', $request->rawContent(), 'shared secret');
    hash_equals($expected, $xSignature) || abort(401, 'Wrong signature');

    return ['type' => $request->json()['type']];
});
```

```http
POST /webhook
Content-Type: application/json
X-Signature: wrong

{"type": "payment"}

401
{"error": "Wrong signature", "code": 401}
```

## Pass data from middleware to handlers

```php
$app->addMiddleware(function (Request $request, callable $next) {
    $request->setAttribute('started', microtime(true));
    return $next($request);
});

$app->get('/duration', fn(Request $request) => microtime(true) - $request->getAttribute('started') < 1);
```

```http
GET /duration

200
true
```

For things about the user, a [dependency](dependency-functions.md) is better: it has a type.

## From anywhere

`request()` and `response()` return those of the current request, also deep inside of other code, and also
when many requests run at once. Use them sparingly. Code that takes what it needs as a parameter is easier
to test.

[Request and Response](reference-request.md) lists every method.
