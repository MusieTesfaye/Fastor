# Path and query parameters

Declare what the handler needs. The name says which value it is, and the type says what is valid.

```php
$app->get('/items/{id}', function (int $id, ?string $search = null, int $limit = 20) {
    return ['id' => $id, 'search' => $search, 'limit' => $limit];
});
```

`$id` is in the path, so it comes from there. The others come from the query string.

```http
GET /items/5?search=pen

200
{"id": 5, "search": "pen", "limit": 20}
```

`$id` is the number 5 and not a text. When a value does not fit its type, the handler is not called,
and the client gets a list of everything that is wrong:

```http
GET /items/five?limit=many

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "path", "path": "id", "message": "Must be an integer"},
  {"in": "query", "path": "limit", "message": "Must be an integer"}
]}
```

A parameter without a default value is required, unless it can be null.

## Types

| Type | Accepts |
|---|---|
| `int`, `float` | numbers |
| `bool` | `true`, `false`, `1`, `0`, `yes`, `no`, `on`, `off` |
| `string` | any text in UTF-8 |
| `array` | `?tags[]=a&tags[]=b` |
| a backed enum | one of its values |
| `DateTimeImmutable` | `2026-01-31` or `2026-01-31T10:00:00Z` |

```php
enum Sort: string
{
    case Newest = 'newest';
    case Cheapest = 'cheapest';
}

$app->get('/items', fn(Sort $sort = Sort::Newest, array $tags = []) => ['sort' => $sort, 'tags' => $tags]);
```

```http
GET /items?sort=cheapest&tags[]=red&tags[]=blue

200
{"sort": "cheapest", "tags": ["red", "blue"]}
```

```http
GET /items?sort=best

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "sort", "message": "Must be one of: newest, cheapest"}
]}
```

## Limit what a path matches

Add a regular expression after a colon. Use `.+` to include slashes, and square brackets for a part
that can be left out, at the end of the path.

```php
$app->get('/orders/{number:\d+}', fn(int $number) => $number);
$app->get('/files/{path:.+}', fn(string $path) => $path);
$app->get('/archive/{year:\d+}[/{month:\d+}]', fn(int $year, ?int $month = null) => [$year, $month]);
```

```http
GET /files/reports/2026.pdf

200
"reports/2026.pdf"
```

```http
GET /archive/2026

200
[2026, null]
```

Each route has one path. `/orders/7/` redirects to `/orders/7`.

## Headers and cookies

These need an attribute. The name of the header is that of the parameter, with dashes.

```php
use Fastor\Attributes\Cookie;
use Fastor\Attributes\Header;

$app->get('/client', fn(#[Header] ?string $userAgent = null, #[Cookie] ?string $theme = null) => [$userAgent, $theme]);
```

```http
GET /client
User-Agent: curl
Cookie: theme=dark

200
["curl", "dark"]
```

## Many query parameters at once

Put them in a class and mark it with `#[Query]`.

```php
use Fastor\Attributes\Query;

class Filter
{
    public ?string $color = null;
    public int $page = 1;
}

$app->get('/shirts', fn(#[Query] Filter $filter) => $filter);
```

```http
GET /shirts?color=red

200
{"color": "red", "page": 1}
```
