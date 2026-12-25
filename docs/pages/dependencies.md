# Dependencies

A handler can ask for services the same way it asks for input: as a parameter.

```php
class Clock
{
    public function hour(): int
    {
        return 14;
    }
}

class Greeter
{
    public function __construct(private Clock $clock) {}

    public function greet(string $name): string
    {
        return ($this->clock->hour() < 12 ? 'Good morning' : 'Good afternoon') . ", $name";
    }
}

$app->get('/greet/{name}', fn(string $name, Greeter $greeter) => $greeter->greet($name));
```

```http
GET /greet/ann

200
"Good afternoon, ann"
```

Nothing was registered here. Fastor creates classes itself, along with what their constructors need.

## When a class needs setting up

```php
class Mailer
{
    public function __construct(public string $server) {}
}

class Tenant
{
    public function __construct(public string $name) {}
}

use Fastor\Http\Request;

$app->singleton(Mailer::class, fn() => new Mailer('smtp://localhost'));
$app->provide(Tenant::class, fn(Request $request) => new Tenant($request->header('x-tenant', 'default')));

$app->get('/setup', fn(Mailer $mailer, Tenant $tenant) => [$mailer->server, $tenant->name]);
```

```http
GET /setup
X-Tenant: acme

200
["smtp://localhost", "acme"]
```

| | Lives | Use it for |
|---|---|---|
| not registered | one request | classes that need nothing special |
| `provide()` | one request | anything about the user or the request |
| `singleton()` | as long as the worker | clients and configuration without state |

A singleton that depends on a request does not make sense: the first visitor's data would be shown to
everyone. The server refuses to start with one.

## Functions

A dependency can be a function. It has parameters like a handler, and can depend on others.

```php
use Fastor\Attributes\Query;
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

Both routes have `page` and `size` in the documentation now. In one request, the function runs once,
however many ask for it.

## Clean up afterwards

Use `yield` instead of `return`. The rest runs when the handler is done, before the response is sent.
If the request failed, the exception appears at the `yield`.

```php
class Lock
{
    public static array $log = [];
}

$app->provide(Lock::class, function () {
    Lock::$log[] = 'locked';
    try {
        yield new Lock();
    } finally {
        Lock::$log[] = 'released';
    }
});

$app->get('/locked', fn(Lock $lock) => Lock::$log);
$app->get('/log', fn() => Lock::$log);
```

```http
GET /locked

200
["locked"]
```

```http
GET /log

200
["locked", "released"]
```

## Mistakes show at startup

A missing service, a circle of dependencies, a parameter that could come from two places: the server
does not start, and the message says what to do. No user will find these for you.
