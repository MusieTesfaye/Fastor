# Nested data

Properties can be classes, lists of classes, enums and dates, as deep as you need.

```php
class Address
{
    public function __construct(public string $street, public string $city) {}
}

class Line
{
    public function __construct(public string $product, public int $amount = 1) {}
}

class Order
{
    /** @param non-empty-list<Line> $lines */
    public function __construct(
        public string $customer,
        public Address $address,
        public array $lines,
        public ?DateTimeImmutable $deliverOn = null,
    ) {}
}

$app->post('/orders', fn(Order $order) => [
    'city' => $order->address->city,
    'products' => array_map(fn(Line $line) => "$line->amount $line->product", $order->lines),
]);
```

```http
POST /orders
Content-Type: application/json

{"customer": "Ann", "address": {"street": "Main St 1", "city": "Oslo"},
 "lines": [{"product": "Pen", "amount": 3}, {"product": "Ink"}]}

200
{"city": "Oslo", "products": ["3 Pen", "1 Ink"]}
```

An error says exactly where it is:

```http
POST /orders
Content-Type: application/json

{"customer": "Ann", "address": {"street": "Main St 1"}, "lines": [{"product": "Pen", "amount": "3"}]}

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "body", "path": "address.city", "message": "This field is required"},
  {"in": "body", "path": "lines.0.amount", "message": "Value '3' is not a valid integer."}
]}
```

`"3"` is a text in JSON, and `amount` is a number. In forms, where everything is a text, it would be
converted.

## Objects with free keys

```php
class Survey
{
    /** @param array<string, int> $answers */
    public function __construct(public array $answers) {}
}

$app->post('/surveys', fn(Survey $survey) => array_sum($survey->answers));
```

```http
POST /surveys
Content-Type: application/json

{"answers": {"food": 4, "service": 5}}

200
9
```

## A list at the top

When the body is a list and not an object, say what is in it:

```php
use Fastor\Attributes\Body;

$app->post('/lines', fn(#[Body(listOf: Line::class)] array $lines) => count($lines));
```

```http
POST /lines
Content-Type: application/json

[{"product": "Pen"}, {"product": "Ink"}]

200
2
```

## Rules inside

[Constraints](validation.md) work at every level. In the documentation, each class becomes a schema of
its own, and routes that use it refer to that.
