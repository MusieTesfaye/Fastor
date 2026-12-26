# Path parameters

Put a name in braces, and take a parameter with the same name.

```php
$app->get('/items/{id}', function (int $id) {
    return ['id' => $id];
});
```

```http
GET /items/5

200
{"id": 5}
```

`$id` is the number 5 and not the text "5", because the parameter is an `int`.

## Validation

When a value does not fit its type, the handler is not called, and the client learns why:

```http
GET /items/five

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "path", "path": "id", "message": "Must be an integer"}
]}
```

`in` says which part of the request is wrong, and `path` which value. `4.5` is refused as well, because
it is not an integer.

## Types

| Type | Accepts | Handler gets |
|---|---|---|
| `string` | any text in UTF-8 | the text |
| `int` | `5`, `-5` | a number |
| `float` | `5`, `5.25` | a number |
| `bool` | `true`, `false`, `1`, `0`, `yes`, `no`, `on`, `off` | true or false |
| a backed enum | one of its values | the case |
| `DateTimeImmutable` | `2026-01-31`, `2026-01-31T10:00:00Z` | the date |

The same types work for query parameters, headers and cookies.

## A fixed set of values

Use an enum. The documentation shows a list to choose from.

```php
enum Size: string
{
    case Small = 's';
    case Large = 'l';
}

$app->get('/shirts/{size}', fn(Size $size) => ['size' => $size, 'name' => $size->name]);
```

```http
GET /shirts/l

200
{"size": "l", "name": "Large"}
```

```http
GET /shirts/xxl

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "path", "path": "size", "message": "Must be one of: s, l"}
]}
```

## Limits

[Constraints](validation.md) go in front of the parameter:

```php
use Fastor\Validation\Attributes\GreaterThan;

$app->get('/pages/{number}', fn(#[GreaterThan(0)] int $number) => $number);
```

```http
GET /pages/0

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "path", "path": "number", "message": "Must be greater than 0"}
]}
```

## Which paths match

A regular expression after a colon decides whether the route is meant at all. If it does not match,
the answer is 404 and not 422.

```php
$app->get('/orders/{number:\d+}', fn(int $number) => $number);
```

```http
GET /orders/latest

404
```

## Fixed paths first

`/users/me` and `/users/{name}` can both exist. Write the fixed one first. In the other order, the server
does not start, because `/users/me` could never be reached.

```php
$app->get('/users/me', fn() => 'you');
$app->get('/users/{name}', fn(string $name) => "user $name");
```

```http
GET /users/me

200
"you"
```

## Paths in a path

`{name}` stops at the next slash. `{name:.+}` takes everything:

```php
$app->get('/files/{path:.+}', fn(string $path) => $path);
```

```http
GET /files/reports/2026.pdf

200
"reports/2026.pdf"
```

!!! warning
    Never open such a path directly. `$response->file($path, root: '/data')` keeps clients inside of a
    directory. See [Responses](responses.md#files).

## Optional parts

Square brackets at the end of the path can be left out. The parameter needs a default.

```php
$app->get('/archive/{year:\d+}[/{month:\d+}]', fn(int $year, ?int $month = null) => [$year, $month]);
```

```http
GET /archive/2026

200
[2026, null]
```

```http
GET /archive/2026/7

200
[2026, 7]
```

## Slash at the end

Each route has one path. `/orders/7/` redirects to `/orders/7`, so that links and search engines see one
address.

## Recap

- `{id}` in the path and `$id` in the function belong together.
- The type converts and validates.
- An enum limits the values, and a regular expression decides what matches.
