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

`OAuth2::password()` expects a bearer token as well, and tells `/docs` where to get one. The form
there then works.

```php reset
use Fastor\Attributes\Auth;
use Fastor\Auth\OAuth2;
use Fastor\Auth\PasswordForm;

$app->provide('auth', OAuth2::password(tokenUrl: '/token'));

$app->post('/token', function (PasswordForm $form) {
    static $hash = null;
    $hash ??= password_hash('wonderland', PASSWORD_DEFAULT); // Yours are in the database.

    if ($form->username !== 'alice' || !password_verify($form->password, $hash)) {
        abort(401, 'Wrong name or password');
    }
    return ['access_token' => 'token-alice', 'token_type' => 'bearer'];
});

$app->get('/token-info', fn(#[Auth] string $token) => $token);
```

```http
POST /token
Content-Type: application/x-www-form-urlencoded

username=alice&password=wonderland

200
{"access_token": "token-alice", "token_type": "bearer"}
```

## Other schemes

| Register as `auth` | `#[Auth]` gives |
|---|---|
| `new Bearer()` | the token |
| `OAuth2::password(...)`, `OAuth2::authorizationCode(...)` | the token |
| `new Basic()` | `BasicCredentials`, with `matches($name, $password)` |
| `new ApiKey('X-API-Key')` | the key. `in: 'cookie'` or `in: 'query'` reads it from there |

With `optional: true`, a client that sends nothing gives null and not a 401. That is for pages that
greet users and also work without them.

## Browsers

`CorsMiddleware` decides which websites may call the API, and `SecurityHeadersMiddleware` sets the
usual headers. Both are in [Middleware](middleware.md). Cookies that you set are hidden from scripts
and other sites by default. Add `secure: true` when you use HTTPS.
