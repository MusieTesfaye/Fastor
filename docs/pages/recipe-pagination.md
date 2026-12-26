# Recipe: pagination

Long lists are sent in pages. There are two ways.

## By number

Easy to understand, and lets users jump to page 7. It gets slow for large numbers, and items move when new
ones arrive.

```php
use Fastor\Depends\Depends;
use Fastor\Validation\Attributes\Min;
use Fastor\Validation\Attributes\Range;

class Page
{
    public function __construct(public int $number, public int $size) {}

    /** @param list<mixed> $all In a real app: LIMIT and OFFSET in the query. */
    public function of(array $all): array
    {
        return [
            'items' => array_slice($all, ($this->number - 1) * $this->size, $this->size),
            'page' => $this->number,
            'pages' => (int) ceil(count($all) / $this->size),
        ];
    }
}

function page(#[Min(1)] int $page = 1, #[Range(1, 100)] int $size = 10): Page
{
    return new Page($page, $size);
}

$app->get('/numbers', fn(#[Depends(page(...))] Page $page) => $page->of(range(1, 25)));
```

```http
GET /numbers?page=3

200
{"items": [21, 22, 23, 24, 25], "page": 3, "pages": 3}
```

## By the last item

Each page says where the next one starts. It stays fast, and nothing is skipped or shown twice. This is
the better choice for feeds and for programs that read everything.

```php
$app->get('/events', function (int $after = 0, #[Range(1, 100)] int $limit = 3) {
    // SELECT * FROM events WHERE id > ? ORDER BY id LIMIT ?
    $ids = array_slice(array_values(array_filter(range(1, 5), fn(int $id) => $id > $after)), 0, $limit);

    return ['items' => $ids, 'next' => count($ids) === $limit ? end($ids) : null];
});
```

```http
GET /events

200
{"items": [1, 2, 3], "next": 3}
```

```http
GET /events?after=3

200
{"items": [4, 5], "next": null}
```
