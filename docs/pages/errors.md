# Errors

Stop anywhere with `abort()`, in a handler, a service or a dependency.

```php
$app->get('/items/{id}', fn(int $id) => $id === 1 ? 'Pen' : abort(404, 'No such item'));
$app->get('/closed', fn() => abort(503));
```

```http
GET /items/2

404
{"error": "No such item", "code": 404}
```

```http
GET /closed

503
{"error": "Service Unavailable", "code": 503}
```

`throw new HttpException(429, 'Slow down', headers: ['Retry-After' => '60'])` does the same, and can
add headers.

## Your own exceptions

Your domain code should not know about HTTP. Let it throw what it likes, and translate in one place.

```php
use Fastor\Http\Response;

class OutOfStock extends Exception
{
    public function __construct(public readonly string $item)
    {
        parent::__construct("$item is out of stock");
    }
}

$app->exceptionHandler(OutOfStock::class, fn(OutOfStock $e) => response()->status(409)->json(['out_of_stock' => $e->item]));

$app->post('/buy', fn() => throw new OutOfStock('Pen'));
```

```http
POST /buy

409
{"out_of_stock": "Pen"}
```

The handler also gets subclasses, unless those have one themselves. Register one for
`Fastor\Exceptions\ValidationException` to change how the 422 looks.

## Everything else

An exception that nobody handles becomes a 500 without details, because messages can contain
passwords and queries. The `request_id` in the answer finds the log entry, which has the message and
the trace. With `fastor dev`, the message is in the answer as well.
