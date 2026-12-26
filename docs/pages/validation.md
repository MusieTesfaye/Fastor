# Validation

Types come first. For everything else, add attributes to properties or parameters.

```php
use Fastor\Validation\Attributes\{Each, Email, Min, Pattern, Range};

class SignUp
{
    public function __construct(
        #[Email] public string $email,
        #[Min(8)] public string $password,
        #[Range(18, 120)] public int $age,
        #[Each(new Pattern('[a-z]+'))] public array $interests = [],
    ) {}
}

$app->post('/signup', fn(SignUp $data) => ['welcome' => $data->email]);
$app->get('/people', fn(#[Range(1, 100)] int $limit = 20) => $limit);
```

```http
POST /signup
Content-Type: application/json

{"email": "ann", "password": "12345678", "age": 12, "interests": ["chess", "C3PO"]}

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "body", "path": "email", "message": "Invalid email format"},
  {"in": "body", "path": "age", "message": "Must be between 18 and 120"},
  {"in": "body", "path": "interests", "message": "Item 1: Invalid format"}
]}
```

The rules appear in `/docs` too. [All of them](reference-attributes.md#constraints) are in the
reference.

## Rules by kind

```php
use Fastor\Validation\Attributes\GreaterThan;
use Fastor\Validation\Attributes\Max;
use Fastor\Validation\Attributes\MultipleOf;
use Fastor\Validation\Attributes\Url;
use Fastor\Validation\Attributes\Uuid;

class Product
{
    /** @param list<string> $tags */
    public function __construct(
        #[Uuid] public string $id,
        #[Min(3), Max(50)] public string $name,
        #[GreaterThan(0), MultipleOf(0.05)] public float $price,
        #[Url] public ?string $website = null,
        #[Max(5)] public array $tags = [],
    ) {}
}

$app->post('/products', fn(Product $product) => $product->name);
```

```http
POST /products
Content-Type: application/json

{"id": "1", "name": "TV", "price": 0, "website": "example", "tags": ["a", "b", "c", "d", "e", "f"]}

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "body", "path": "id", "message": "Must be a UUID"},
  {"in": "body", "path": "name", "message": "Must be at least 3 characters"},
  {"in": "body", "path": "price", "message": "Must be greater than 0"},
  {"in": "body", "path": "website", "message": "Must be a http or https URL"},
  {"in": "body", "path": "tags", "message": "Must be no more than 5 items"}
]}
```

`Min` and `Max` look at what they are given: the value of a number, the length of a text, the size of a
list, or the bytes of a file.

A rule is skipped when the value is null. Whether null is allowed at all is up to the type.

## Rules in PHPDoc comments

For classes, the types in comments count as well. [Types in PHP](php-types.md#lists) lists them.

```php
class Seat
{
    /**
     * @param int<1, 40> $row
     * @param 'A'|'B'|'C' $letter
     */
    public function __construct(public int $row, public string $letter) {}
}

$app->post('/seats', fn(Seat $seat) => "$seat->row$seat->letter");
```

```http
POST /seats
Content-Type: application/json

{"row": 12, "letter": "C"}

200
"12C"
```

## Several fields together

Some rules are about more than one field. Implement `ValidatesItself` for those. It is asked once
every field is valid on its own.

```php
use Fastor\Validation\ValidatesItself;

class Booking implements ValidatesItself
{
    public function __construct(public DateTimeImmutable $from, public DateTimeImmutable $to) {}

    public function errors(): array
    {
        return $this->to > $this->from ? [] : ['to' => 'Must be after from'];
    }
}

$app->post('/bookings', fn(Booking $booking) => $booking->from->diff($booking->to)->days);
```

```http
POST /bookings
Content-Type: application/json

{"from": "2026-07-10", "to": "2026-07-01"}

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "body", "path": "to", "message": "Must be after from"}
]}
```

## Your own rule

A rule is a class with one method. It returns what is wrong, or null.

```php
use Fastor\Validation\Constraint;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Even implements Constraint
{
    public function validate(mixed $value, string $property): ?string
    {
        return $value % 2 === 0 ? null : 'Must be even';
    }
}

$app->get('/half', fn(#[Even] int $n) => intdiv($n, 2));
```

```http
GET /half?n=7

422
{"error": "Validation Failed", "code": 422, "details": [
  {"in": "query", "path": "n", "message": "Must be even"}
]}
```

Implement `DescribesSchema` too, and the rule appears in the documentation:

```php
use Fastor\Validation\DescribesSchema;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Percentage implements Constraint, DescribesSchema
{
    public function validate(mixed $value, string $property): ?string
    {
        return $value >= 0 && $value <= 100 ? null : 'Must be a percentage';
    }

    public function schema(string $type): array
    {
        return ['minimum' => 0, 'maximum' => 100];
    }
}
```

!!! note
    A rule must not wait for a database or another service. Check such things in the handler or in a
    [dependency](dependencies.md), and refuse with `abort(409, 'This name is taken')`.

## Texts for people

The messages are in English and meant for developers. An app that shows them to users can translate
them in one place, with a [handler for `ValidationException`](errors.md#change-the-422).

## Recap

- Types, then attributes, then `ValidatesItself`.
- The same attributes work on parameters, properties and nested classes.
- Your code only runs with valid data, so it does not have to check again.
