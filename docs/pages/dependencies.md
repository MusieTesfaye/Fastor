# Dependencies

A handler can ask for services the same way it asks for input: as a parameter. Fastor creates what is
needed, passes it, and cleans up. This is called dependency injection. It keeps shared logic, database
connections and logins out of your handlers, and makes them easy to replace in tests.

## Classes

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

Nothing was registered here. Fastor saw that `Greeter` needs a `Clock`, and created both.

## When a class needs setting up

A server address or a password cannot be guessed. Register a function that creates the object:

```php
use Fastor\Http\Request;

class Mailer
{
    public function __construct(public string $server) {}
}

class Tenant
{
    public function __construct(public string $name) {}
}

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

These functions have parameters too, and can ask for the request or for other services.

## How long things live

| | Lives | Use it for |
|---|---|---|
| not registered | one request | classes that need nothing special |
| `provide()` | one request | anything about the user or the request |
| `singleton()`, or `#[Singleton]` on the class | as long as the worker | clients and configuration without state |

Within one request, everyone who asks for a class gets the same object.

!!! warning
    A singleton serves many requests at the same time. Never keep something about a user in it, and
    never register a database connection as one. That is what a [pool](database.md) is for.

If a singleton depends on something that belongs to a request, the server refuses to start. Otherwise the
first visitor's data would be shown to everyone.

## Interfaces

Depend on an interface, and decide in one place what is behind it:

```php
interface Payments
{
    public function charge(int $cents): string;
}

class TestPayments implements Payments
{
    public function charge(int $cents): string
    {
        return "charged $cents";
    }
}

$app->provide(Payments::class, fn() => new TestPayments());
$app->post('/pay', fn(Payments $payments) => $payments->charge(500));
```

```http
POST /pay

200
"charged 500"
```

## Names

For things that are not a class of their own, use a name and `#[Depends]`:

```php
use Fastor\Depends\Depends;

$app->singleton('currency', fn() => 'EUR');
$app->get('/currency', fn(#[Depends('currency')] string $currency) => $currency);
```

```http
GET /currency

200
"EUR"
```

## Mistakes show at startup

A missing service, a circle of dependencies, a parameter that could come from two places: the server
does not start, and the message says what to do. No user will find these for you.

## Next

- [Functions as dependencies](dependency-functions.md) share parameters and checks between routes.
- [Dependencies with cleanup](dependency-cleanup.md) close and release things.
