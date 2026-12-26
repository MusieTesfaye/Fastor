# Request bodies

Describe the body with a class. In a `POST`, `PUT` or `PATCH` route, a class with public properties is
filled in from it.

```php
class Item
{
    public function __construct(
        public string $name,
        public float $price,
        public ?string $note = null,
    ) {}
}

$app->post('/items', fn(Item $item) => $item, status: 201);
```

```http
POST /items
Content-Type: application/json

{"name": "Pen", "price": 2.5}

201
{"name": "Pen", "price": 2.5, "note": null}
```

Every mistake is reported, not only the first:

```http
POST /items
Content-Type: application/json

{"price": "cheap"}

422
```

Fields that the class does not have are ignored. Your editor knows `$item->name`, and so does `/docs`.

!!! note
    JSON has to be sent as `Content-Type: application/json`, or the answer is 415. Browsers let any
    website send other content types to your API, along with the user's cookies.

## Path, query and body together

```php
$app->put('/items/{id}', fn(int $id, Item $item, bool $notify = false) => [$id, $item->name, $notify]);
```

```http
PUT /items/3?notify=1
Content-Type: application/json

{"name": "Pen", "price": 3}

200
[3, "Pen", true]
```

## More than one level

Properties can be classes and lists themselves. [Nested data](nested-data.md) shows how.

## Without a class

`#[Body]` reads single fields, a list, or all of it.

```php
use Fastor\Attributes\Body;

$app->post('/rename', fn(#[Body] string $name) => $name);
$app->post('/import', fn(#[Body(listOf: Item::class)] array $items) => count($items));
$app->post('/anything', fn(#[Body] array $data) => array_keys($data));
```

```http
POST /import
Content-Type: application/json

[{"name": "Pen", "price": 2}, {"name": "Ink", "price": 5.5}]

200
2
```

## Optional fields

A property with a default can be left out. To find out whether a client sent `null` or nothing, for a
`PATCH` route for example, take the body as an array as well:

```php
class ItemChange
{
    public ?string $name = null;
    public ?string $note = null;
}

$app->patch('/items/{id}', function (int $id, ItemChange $change, #[Body] array $sent) {
    return array_intersect_key(get_object_vars($change), $sent); // Only what was sent, and validated.
});
```

```http
PATCH /items/3
Content-Type: application/json

{"note": null}

200
{"note": null}
```

## Forms

HTML forms fill the same classes. See [Forms and uploads](files.md).

## Limits

A body can have 2 MB. A larger one is answered with 413. `new App(maxBodySize: 10 * 1024 * 1024)`
changes that.

## Recap

- A class as a parameter of a `POST`, `PUT` or `PATCH` route is the body.
- Everything is validated before your code runs, and all mistakes are reported together.
- What goes out is a separate question. See [Response models](response-models.md).
