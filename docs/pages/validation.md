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

!!! note
    A rule must not wait for a database or another service. Check such things in the handler or in a
    [dependency](dependencies.md), and refuse with `abort(409, 'This name is taken')`.
