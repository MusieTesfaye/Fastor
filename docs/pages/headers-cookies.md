# Headers and cookies

These need an attribute, or they would be query parameters.

## Headers

```php
use Fastor\Attributes\Header;

$app->get('/client', fn(#[Header] ?string $userAgent = null) => $userAgent);
```

```http
GET /client
User-Agent: curl/8.0

200
"curl/8.0"
```

`$userAgent` reads `User-Agent`. Capital letters become dashes, and headers don't distinguish between
upper and lower case. Give the name when it is not that simple:

```php
$app->get('/trace', fn(#[Header('X-B3-TraceId')] string $trace) => $trace);
```

```http
GET /trace
X-B3-TraceId: 80f198ee

200
"80f198ee"
```

Types and constraints work as in the query:

```php
use Fastor\Validation\Attributes\Uuid;

$app->post('/payments', fn(#[Header, Uuid] string $idempotencyKey) => $idempotencyKey);
```

```http
POST /payments
Idempotency-Key: 7

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "header", "path": "idempotency-key", "message": "Must be a UUID"}
]}
```

## Cookies

```php
use Fastor\Attributes\Cookie;

$app->get('/theme', fn(#[Cookie] string $theme = 'light') => $theme);
```

```http
GET /theme
Cookie: theme=dark

200
"dark"
```

To set one, ask for the response:

```php
use Fastor\Http\Response;

$app->post('/theme/{name}', function (string $name, Response $response) {
    return $response->cookie('theme', $name, expire: time() + 30 * 86400)->json(['theme' => $name]);
});
$app->delete('/theme', fn(Response $response) => $response->cookie('theme', '', expire: 1)->json(null));
```

An `expire` of 0 lasts until the browser is closed. One in the past deletes the cookie.

Cookies are `HttpOnly` and `SameSite=Lax` unless you change it. Scripts cannot read them then, and other
websites cannot use them for `POST` requests. Add `secure: true` in production, so that they are only
sent with HTTPS.

!!! note
    For logins, don't read the cookie yourself. `new ApiKey('session', in: 'cookie')` does it, answers
    401 when it is missing, and is in the documentation. See [Security](security.md#other-schemes).

## All of them

`$request->headers()` and `$request->cookies()` return arrays. Ask for the `Request` as a parameter.

```php
use Fastor\Http\Request;

$app->get('/languages', fn(Request $request) => explode(',', $request->header('accept-language', '')));
```

```http
GET /languages
Accept-Language: de,en

200
["de", "en"]
```
