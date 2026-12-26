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

The handler also gets subclasses, unless those have one themselves. The status is 500 unless you set
another.

## Details for programs

`HttpException` also takes an array, for clients that need more than a text:

```php
use Fastor\Exceptions\HttpException;

$app->post('/transfer', fn() => throw new HttpException(409, ['reason' => 'balance', 'missing' => 12.5]));
```

```http
POST /transfer

409
{"error": {"reason": "balance", "missing": 12.5}, "code": 409}
```

## Change the 422

A handler for `ValidationException` decides how invalid input is reported. `getErrors()` has the list.

```php
use Fastor\Exceptions\ValidationException;

$app->exceptionHandler(ValidationException::class, function (ValidationException $e) {
    $fields = [];
    foreach ($e->getErrors() as $error) {
        $fields[$error['path']][] = $error['message'];
    }
    return ['fields' => $fields];
});
$app->get('/pages', fn(int $number) => $number);
```

```http
GET /pages?number=x

422
{"fields": {"number": ["Must be an integer"]}}
```

## Clean up on errors

[Dependencies with `yield`](dependency-cleanup.md#when-the-request-fails) see the exception and can roll
back. [Background tasks](background-tasks.md) of a failed request don't run.

## Everything else

An exception that nobody handles becomes a 500 without details, because messages can contain
passwords and queries. The `request_id` in the answer finds the log entry, which has the message and
the trace. With `fastor dev`, the message is in the answer as well.
