# Query parameters

Parameters that are not in the path come from the query string, the part of an address after `?`.

```php
$app->get('/items', function (int $page = 1, int $size = 20) {
    return ['page' => $page, 'size' => $size];
});
```

```http
GET /items?page=3

200
{"page": 3, "size": 20}
```

They can be in any order, and clients can leave out those with a default.

## Required and optional

| Declaration | If the client leaves it out |
|---|---|
| `int $page = 1` | it is 1 |
| `?string $search = null` | it is null |
| `?string $search` | it is null |
| `string $search` | the answer is 422 |

```php
$app->get('/search', fn(string $q, ?string $language = null) => [$q, $language]);
```

```http
GET /search

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "q", "message": "This value is required"}
]}
```

## Yes and no

```php
$app->get('/products', fn(bool $sale = false) => $sale);
```

`?sale=1`, `?sale=true`, `?sale=yes` and `?sale=on` are true. `0`, `false`, `no` and `off` are false.
Anything else is refused.

```http
GET /products?sale=yes

200
true
```

```http
GET /products?sale=maybe

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "sale", "message": "Must be a boolean"}
]}
```

## Lists

Take an `array`. As everywhere in PHP, the name in the address ends in `[]`.

```php
$app->get('/tagged', fn(array $tags = []) => $tags);
```

```http
GET /tagged?tags[]=red&tags[]=blue

200
["red", "blue"]
```

Rules for the items go into `Each`:

```php
use Fastor\Validation\Attributes\Each;
use Fastor\Validation\Attributes\Max;
use Fastor\Validation\Attributes\Pattern;

$app->get('/colors', fn(#[Max(3), Each(new Pattern('[a-z]+'))] array $names) => $names);
```

```http
GET /colors?names[]=red&names[]=7

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "names", "message": "Item 1: Invalid format"}
]}
```

## Limits and texts for the documentation

```php
use Fastor\Validation\Attributes\Doc;
use Fastor\Validation\Attributes\Min;
use Fastor\Validation\Attributes\Range;

$app->get('/books', fn(
    #[Min(3), Doc('Searches title and author', example: 'tolkien')] ?string $search = null,
    #[Range(1, 100)] int $limit = 20,
) => [$search, $limit]);
```

```http
GET /books?search=ab&limit=500

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "search", "message": "Must be at least 3 characters"},
  {"in": "query", "path": "limit", "message": "Must be between 1 and 100"}
]}
```

All mistakes are in one answer, so clients don't have to find them one by one.

## Another name in the address

PHP names cannot have a dash. `#[Query]` takes the name that clients use:

```php
use Fastor\Attributes\Query;

$app->get('/sorted', fn(#[Query('sort-by')] string $sortBy = 'name') => $sortBy);
```

```http
GET /sorted?sort-by=price

200
"price"
```

## Many parameters at once

When several routes share the same parameters, put them in a class and mark it with `#[Query]`.

```php
class Filter
{
    public ?string $color = null;
    #[Range(1, 100)]
    public int $limit = 20;
}

$app->get('/shirts', fn(#[Query] Filter $filter) => $filter);
$app->get('/shoes', fn(#[Query] Filter $filter) => $filter);
```

```http
GET /shirts?color=red

200
{"color": "red", "limit": 20}
```

In the documentation these are still single parameters.

## Path and query together

Fastor tells them apart by the name.

```php
$app->get('/users/{user}/posts', fn(int $user, bool $drafts = false) => [$user, $drafts]);
```

```http
GET /users/4/posts?drafts=1

200
[4, true]
```
