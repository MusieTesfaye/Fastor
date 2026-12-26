# Security

Fastor reads credentials from the request and describes them in the documentation. Whether they are
right is up to you.

```php
use Fastor\Attributes\Auth;
use Fastor\Auth\Bearer;
use Fastor\Depends\Depends;

class User
{
    public function __construct(public string $name, public bool $admin = false) {}
}

$app->provide('auth', new Bearer());

function current_user(#[Auth] string $token): User
{
    $users = ['token-ann' => new User('ann', admin: true), 'token-bob' => new User('bob')];
    return $users[$token] ?? abort(401, 'Unknown token');
}

$app->get('/me', fn(#[Depends(current_user(...))] User $user) => $user);
```

```http
GET /me
Authorization: Bearer token-bob

200
{"name": "bob", "admin": false}
```

```http
GET /me

401
```

`/docs` has an Authorize button now, and marks the routes that need it.

## Protect a group of routes

`dependencies` run before the handler and before validation. Who is not allowed in learns nothing
about your parameters.

```php
use Fastor\Router;

function admins_only(#[Depends(current_user(...))] User $user): void
{
    $user->admin || abort(403, 'Only for admins');
}

$admin = new Router(prefix: '/admin', dependencies: [admins_only(...)], responses: [403 => 'Not an admin']);
$admin->get('/stats', fn() => ['users' => 2]);
$app->include($admin);
```

```http
GET /admin/stats
Authorization: Bearer token-bob

403
{"error": "Only for admins", "code": 403}
```

```http
GET /admin/stats
Authorization: Bearer token-ann

200
{"users": 2}
```

## Log in with a password

`OAuth2::password(tokenUrl: '/token')` expects a bearer token as well, and tells `/docs` where to get
one. The form there then works. [A login, step by step](login.md) builds all of it.

## Other schemes

| Register as `auth` | `#[Auth]` gives |
|---|---|
| `new Bearer()` | the token |
| `OAuth2::password(...)`, `OAuth2::authorizationCode(...)` | the token |
| `new Basic()` | `BasicCredentials`, with `matches($name, $password)` |
| `new ApiKey('X-API-Key')` | the key. `in: 'cookie'` or `in: 'query'` reads it from there |

With `optional: true`, a client that sends nothing gives null and not a 401. That is for pages that
greet users and also work without them.

### Name and password in every request

Browsers show their own dialog for this. It is enough for an internal page behind HTTPS.

```php reset
use Fastor\Attributes\Auth;
use Fastor\Auth\Basic;
use Fastor\Auth\BasicCredentials;

$app->provide('auth', new Basic(realm: 'Statistics'));

$app->get('/statistics', function (#[Auth] BasicCredentials $credentials) {
    $credentials->matches('admin', env('STATISTICS_PASSWORD', 'demo')) || abort(401);
    return ['visits' => 12];
});
```

```http
GET /statistics
Authorization: Basic YWRtaW46ZGVtbw==

200
{"visits": 12}
```

`matches()` takes the same time for every wrong answer, so that nobody can guess letter by letter.

### Keys for programs

```php reset
use Fastor\Attributes\Auth;
use Fastor\Auth\ApiKey;
use Fastor\Depends\Depends;

$app->provide('auth', new ApiKey('X-API-Key'));

function customer(#[Auth] string $key): string
{
    $customers = [hash('sha256', 'key-of-acme') => 'acme']; // From the database. Never store the key itself.
    return $customers[hash('sha256', $key)] ?? abort(401, 'Unknown key');
}

$app->get('/usage', fn(#[Depends(customer(...))] string $customer) => $customer);
```

```http
GET /usage
X-API-Key: key-of-acme

200
"acme"
```

### Several schemes

Register each under its own name, and ask for them with `#[Depends]`:

```php reset
use Fastor\Auth\ApiKey;
use Fastor\Auth\Bearer;
use Fastor\Depends\Depends;

$app->provide('token', new Bearer(optional: true));
$app->provide('key', new ApiKey('X-API-Key', optional: true));

function caller(#[Depends('token')] ?string $token, #[Depends('key')] ?string $key): string
{
    return match (true) {
        $token === 't1' => 'user ann',
        $key === 'k1' => 'program acme',
        default => abort(401),
    };
}

$app->get('/caller', fn(#[Depends(caller(...))] string $caller) => $caller);
```

```http
GET /caller
X-API-Key: k1

200
"program acme"
```

```http
GET /caller

401
```

## Cookies for websites

When your own website uses the API, a cookie is the safest place for a token: scripts cannot read it.

```php reset
use Fastor\Attributes\Auth;
use Fastor\Auth\ApiKey;
use Fastor\Http\Response;

$app->provide('auth', new ApiKey('session', in: 'cookie'));

$app->post('/login', fn(Response $response) => $response
    ->cookie('session', bin2hex(random_bytes(32)), expire: time() + 3600, secure: true)
    ->json(['ok' => true]));
$app->get('/account', fn(#[Auth] string $session) => strlen($session));
```

```http
GET /account
Cookie: session=abc

200
3
```

Browsers send cookies by themselves, also when another website causes the request. Two defaults protect
you: `SameSite=Lax` keeps the cookie out of such `POST` requests, and JSON bodies need
`Content-Type: application/json`, which other websites cannot send without permission. Don't change data in
`GET` routes, because those are not protected.

## Browsers

`CorsMiddleware` decides which websites may call the API, and `SecurityHeadersMiddleware` sets the
usual headers. Both are in [Middleware](middleware.md). Cookies that you set are hidden from scripts
and other sites by default. Add `secure: true` when you use HTTPS.

## Checklist

- HTTPS everywhere, and `secure: true` for cookies.
- Passwords with `password_hash()`, never encrypted or as they are.
- Tokens and keys from `random_bytes()`, and only their hash in the database.
- `dependencies:` on the router, so that a new route cannot forget the check.
- Check the owner as well: may *this* user read *this* order?
- [Limit](recipe-rate-limit.md) how often someone can try to log in.
- `/docs` stays off in production, or is [behind a login](recipe-private-docs.md).
