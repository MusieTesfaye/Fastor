# CORS

Browsers don't let the scripts of one website read the answers of another, unless the other one allows it.
CORS is how your API gives that permission.

You need it when the page is on `https://app.example.com` and the API on `https://api.example.com`, or on
different ports during development. You don't need it for mobile apps, servers or `curl`: only browsers
check.

## Allow a website

```php
use Fastor\Middleware\CorsMiddleware;

$app->addMiddleware(new CorsMiddleware([
    'allow_origin' => ['https://app.example.com', 'http://localhost:5173'],
    'allow_credentials' => true,
]));

$app->get('/items', fn() => ['pen']);
```

```php after
$response = $client->get('/items', ['Origin' => 'https://app.example.com'])->response();
assert($response->getHeader('Access-Control-Allow-Origin') === 'https://app.example.com');

$response = $client->get('/items', ['Origin' => 'https://evil.example'])->response();
assert($response->getHeader('Access-Control-Allow-Origin') !== 'https://evil.example');
```

An origin is the scheme, the host and the port. `https://example.com` and `https://www.example.com` are two.

## Options

| Option | Default | Meaning |
|---|---|---|
| `allow_origin` | `*` | the websites, as a list |
| `allow_methods` | the usual ones | for example `GET, POST` |
| `allow_headers` | `Content-Type, Authorization, X-Requested-With` | headers that scripts may send |
| `allow_credentials` | `false` | send cookies along |
| `expose_headers` | none | headers of the response that scripts may read |
| `max_age` | `86400` | seconds for which browsers remember the permission |

`*` allows every website. That is fine for public data, and not possible together with
`allow_credentials`.

## How it works

Before a request that could change something, the browser asks first, with an `OPTIONS` request. This is
called a preflight. The middleware answers it, so your handlers never see it.

## It still does not work

- The console of the browser says which header is missing.
- A custom header, such as `X-Tenant`, has to be in `allow_headers`.
- Add the middleware before others that can refuse requests, or their errors have no CORS headers, and the
  browser hides the real reason.

CORS does not protect your API from anyone who is not a browser. That is the job of
[security](security.md).
