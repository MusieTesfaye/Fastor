# Your function signature is the API

Fastor reads the parameters of a PHP function, takes each from the right part of the request, and
checks it. The same signature becomes the documentation.

```php
use Fastor\Attributes\Header;
use Fastor\Validation\Attributes\{GreaterThan, Min};

class Item
{
    public function __construct(
        #[Min(2)] public string $name,
        #[GreaterThan(0)] public float $price,
    ) {}
}

class Inventory
{
    public function save(int $id, Item $item): array
    {
        return ['id' => $id, 'name' => $item->name, 'price' => $item->price];
    }
}

$app->put('/items/{id}', function (
    int $id,
    bool $notify,
    #[Header] string $userAgent,
    Item $item,
    Inventory $inventory,
) {
    return $inventory->save($id, $item);
});
```

```http
PUT /items/5?notify=true
Content-Type: application/json
User-Agent: shop/2.0

{"name": "Pen", "price": 2.5}

200
{"id": 5, "name": "Pen", "price": 2.5}
```

```http
PUT /items/five?notify=maybe
Content-Type: application/json
User-Agent: shop/2.0

{"name": "P", "price": 0}

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "path", "path": "id", "message": "Must be an integer"},
  {"in": "query", "path": "notify", "message": "Must be a boolean"},
  {"in": "body", "path": "name", "message": "Must be at least 2 characters"},
  {"in": "body", "path": "price", "message": "Must be greater than 0"}
]}
```

## Start

```bash
pecl install openswoole
composer global require fastor/fastor
fastor init
fastor dev
```

Needs PHP 8.5 or newer. Your project is one file, without a `vendor` directory. [First steps](first-steps.md) explains each line, and
[Coming from FastAPI](from-fastapi.md) is a shortcut if you know that one.

## What you get

**Mistakes show before users do.** The server checks all routes and dependencies when it starts. If
something is missing, it says what, and stops.

**Many requests at once, in ordinary PHP.** While one waits for the database, the worker continues with
others. There is no `async` to write. [How requests run](concurrency.md)

**Nothing shared by accident.** Services belong to one request, unless you say otherwise.
[Dependencies](dependencies.md)

**Tests without a server.** Call your app, WebSockets included, from any test framework.
[Testing](testing.md)
