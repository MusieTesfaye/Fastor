# Types in PHP

Fastor gets everything from types: what to read, what is valid, and what to document. This page
collects the parts of PHP that it uses. If you write typed PHP every day, skip it.

## Parameters

```php skip
function greet(string $name, int $times = 1, ?string $title = null) {}
```

- `string $name` has to be given.
- `int $times = 1` can be left out, and is 1 then.
- `?string $title = null` can be left out, and is null then. `?string` means "a text or null".

For a route, those three words decide whether a client must send a value.

## Classes for data

A class with a constructor like this holds data and nothing else. PHP creates the properties from the
parameters.

```php skip
class Item
{
    public function __construct(
        public string $name,
        public float $price,
        public ?string $note = null,
    ) {}
}
```

This does the same, and is shorter when there are many defaults:

```php skip
class Item
{
    public string $name;
    public float $price;
    public ?string $note = null;
}
```

Fastor reads both. Use what you like.

## Enums

A list of allowed values. For input it has to be a backed enum, one with a value for each case:

```php skip
enum Size: string
{
    case Small = 's';
    case Large = 'l';
}
```

A client sends `s`, and the handler gets `Size::Small`.

## Lists

PHP can only say `array`. What is in it goes into a comment, which editors, PHPStan and Fastor read:

```php skip
class Order
{
    /** @param list<Item> $items */
    public function __construct(public array $items) {}
}
```

| Comment | Meaning |
|---|---|
| `list<string>` | texts |
| `list<Item>` | objects |
| `non-empty-list<Item>` | at least one |
| `array<string, int>` | numbers with names, a JSON object |
| `non-empty-string` | a text that is not empty |
| `positive-int`, `int<1, 9>` | a limited number |
| `'a'\|'b'` | one of these texts |

## Attributes

`#[...]` adds a note to a parameter or property. PHP itself ignores it. Fastor uses it for rules and
for where a value comes from:

```php skip
fn(#[Range(1, 100)] int $limit, #[Header] string $userAgent) => null
```

Attributes are classes, and need a `use` line like any class.

## Functions as values

`current_user(...)` is the function `current_user` itself, without calling it.
[Dependencies](dependencies.md) use this. `fn($x) => $x * 2` is a short function that returns the
expression.

## Named arguments

Routes and `App` have many options, and you need few of them. Name those:

```php skip
$app->post('/items', $handler, status: 201, tags: ['items']);
```
