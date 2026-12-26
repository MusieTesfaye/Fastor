# Exceptions and tasks

## HttpException { #httpexception }

`Fastor\Exceptions\HttpException` ends the request with an error. `abort()` is a shortcut.

| Option | Meaning |
|---|---|
| `int $statusCode` | the status |
| `mixed $detail` | the message, or an array. The name of the status if left out |
| `?Throwable $previous` | what caused it |
| `array $headers` | sent with the answer: `['Retry-After' => '60']` |

`getDetail()` and `getHeaders()` return them, and `getCode()` the status.

## ValidationException { #validationexception }

`Fastor\Exceptions\ValidationException` is thrown when input is not valid, and answered with 422.

| Method | Returns |
|---|---|
| `getErrors(): array` | a list with `in`, `path` and `message` |

Throw it yourself for a rule that needs the database: `throw new ValidationException([['in' => 'body', 'path' =>
'email', 'message' => 'Already registered']])`.

## The answer to an error { #format }

```json
{"error": "Validation Failed", "code": 422, "details": [{"in": "body", "path": "email", "message": "Invalid email format"}]}
```

| Key | When |
|---|---|
| `error` | always: a text, or the detail you gave |
| `code` | always: the status |
| `details` | for 422 |
| `request_id` | for unexpected exceptions. It is in the log too |

## BackgroundTasks { #backgroundtasks }

`Fastor\BackgroundTasks` runs things after the response. See [Background tasks](background-tasks.md).

| Method | Meaning |
|---|---|
| `add(callable $task, mixed ...$args)` | run it with these values. Tasks run in the order they were added |
