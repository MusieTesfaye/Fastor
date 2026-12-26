# Parameters and attributes

## Where a parameter comes from { #sources }

The first line that fits decides.

| Declaration | Source |
|---|---|
| `#[Query]`, `#[Header]`, `#[Cookie]`, `#[Body]` | what it says. The name can be given: `#[Header('X-Trace')]` |
| `#[Auth]` | the dependency registered as `auth` |
| `#[Depends(...)]` | a function, a class with `__invoke()`, or a registered name |
| name is in the path | path |
| `Request`, `Response`, `App`, `BackgroundTasks`, `Broadcast` | the framework |
| `Connection`, `Frame` | the WebSocket |
| `UploadedFile` | a file in a form |
| a registered class | dependency |
| a class with public properties, in `POST`, `PUT` and `PATCH` | body |
| any other class | dependency, created automatically |
| `int`, `float`, `bool`, `string`, `array`, enum, `DateTimeImmutable` | query |

## Constraints { #constraints }

In `Fastor\Validation\Attributes`, for properties and parameters.

| Attribute | Accepts |
|---|---|
| `Min(3)`, `Max(9)`, `Range(3, 9)` | a number, the length of a text, the size of a list, or the bytes of a file |
| `GreaterThan(0)`, `LessThan(1)` | numbers, without the limit itself |
| `MultipleOf(0.5)` | numbers |
| `Email` | an email address |
| `Url` | an absolute http or https address |
| `Uuid` | a UUID |
| `Pattern('[a-z]+')` | texts that match as a whole |
| `Each(new Email, new Max(99))` | lists whose items all fit |
| `Doc('Text', example: 1)` | everything. Only for the documentation |

PHPDoc types are enforced in classes: `list<Item>`, `non-empty-string`, `int<1, 9>`,
`array<string, float>`. [Valinor](https://github.com/CuyZ/Valinor) does that.

## Others { #others }

| Attribute | On | Meaning |
|---|---|---|
| `#[Singleton]` | a class | create it once per worker |
| `#[Response(Out::class)]` | a handler | the same as `response:` |
| `#[Tag('users')]` | a handler | the same as `tags:` |
