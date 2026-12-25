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

## Nested data

Properties can be classes themselves. Say what a list contains in a PHPDoc comment. That is not only
for the editor: Fastor enforces it.

```php
class Order
{
    /** @param non-empty-list<Item> $items */
    public function __construct(public string $customer, public array $items) {}
}

$app->post('/orders', fn(Order $order) => array_sum(array_map(fn(Item $item) => $item->price, $order->items)));
```

```http
POST /orders
Content-Type: application/json

{"customer": "Ann", "items": [{"name": "Pen", "price": 2}, {"name": "Ink", "price": 5.5}]}

200
7.5
```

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

## Decide what goes out

Return a class with a password in it, and the password is sent. A response model prevents that: only
its properties leave the server.

```php
class Account
{
    public string $email = 'ann@example.com';
    public string $passwordHash = 'secret';
}

class AccountOut
{
    public string $email;
}

$app->get('/account', fn() => new Account(), response: AccountOut::class);
$app->get('/accounts', fn() => [new Account()], response: 'list<AccountOut>');
```

```http
GET /account

200
{"email": "ann@example.com"}
```
