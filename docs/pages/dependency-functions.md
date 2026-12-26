# Functions as dependencies

A dependency can be any function. It has parameters like a handler, so it can read the request, and it
returns what the handler gets.

```php
use Fastor\Depends\Depends;

class Page
{
    public function __construct(public int $offset, public int $limit) {}
}

function page(int $page = 1, int $size = 10): Page
{
    return new Page(($page - 1) * $size, $size);
}

$app->get('/articles', fn(#[Depends(page(...))] Page $page) => $page);
$app->get('/comments', fn(#[Depends(page(...))] Page $page) => $page);
```

```http
GET /articles?page=3

200
{"offset": 20, "limit": 10}
```

Both routes accept `page` and `size` now, validate them, and show them in the documentation. The
calculation is in one place.

## Dependencies of dependencies

A function can depend on others. Each step does one thing:

```php
use Fastor\Attributes\Header;

function token(#[Header('X-Token')] ?string $token = null): string
{
    return $token ?? abort(401, 'Token missing');
}

function user(#[Depends(token(...))] string $token): string
{
    return ['t1' => 'ann', 't2' => 'bob'][$token] ?? abort(401, 'Unknown token');
}

function admin(#[Depends(user(...))] string $user): string
{
    return $user === 'ann' ? $user : abort(403, 'Only for admins');
}

$app->get('/me', fn(#[Depends(user(...))] string $user) => $user);
$app->get('/admin', fn(#[Depends(admin(...))] string $user) => "hello $user");
```

```http
GET /admin

401
{"error": "Token missing", "code": 401}
```

```http
GET /admin
X-Token: t2

403
{"error": "Only for admins", "code": 403}
```

```http
GET /admin
X-Token: t1

200
"hello ann"
```

In one request, each function runs once, however many ask for it.

## Only the check, not the value

When a route needs the check but not the result, name it in `dependencies:`. It works for single routes
and for a whole [router](bigger-apps.md).

```php
use Fastor\Router;

$app->delete('/cache', fn() => 'emptied', dependencies: [admin(...)]);

$internal = new Router(prefix: '/internal', dependencies: [admin(...)]);
$internal->get('/stats', fn() => ['users' => 2]);
$app->include($internal);
```

```http
GET /internal/stats
X-Token: t2

403
```

These run before the parameters of the route are validated. Who is not allowed in learns nothing about
them.

## Classes that can be called

A class with `__invoke()` works like a function, and can get services in its constructor:

```php
class Limits
{
    public function maximum(): int
    {
        return 50;
    }
}

class PageSize
{
    public function __construct(private Limits $limits) {}

    public function __invoke(int $size = 10): int
    {
        return min($size, $this->limits->maximum());
    }
}

$app->get('/photos', fn(#[Depends(PageSize::class)] int $size) => $size);
```

```http
GET /photos?size=900

200
50
```

## Dependencies with options

A dependency that differs from route to route is registered under a name:

```php
$app->provide('small', fn(int $limit = 10) => min($limit, 20));
$app->provide('large', fn(int $limit = 100) => min($limit, 1000));

$app->get('/preview', fn(#[Depends('small')] int $limit) => $limit);
$app->get('/export', fn(#[Depends('large')] int $limit) => $limit);
```

```http
GET /export?limit=5000

200
1000
```
