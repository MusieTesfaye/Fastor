# Fastor

A fast, typed, coroutine-based PHP framework inspired by FastAPI. Your function
signatures are the validation, the dependency injection and the documentation.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Fastor\App;
use Fastor\Validation\Attributes\{Email, Range};

class SignUp
{
    public function __construct(
        #[Email] public string $email,
        #[Range(18, 99)] public int $age,
    ) {}
}

$app = new App(title: 'My API');

$app->get('/hello/{name}', fn(string $name, int $times = 1) => ['hello' => $name, 'times' => $times]);

$app->post('/signup', fn(SignUp $data) => $data, status: 201);

$app->run();
```

```bash
php main.php
```

Open [localhost:8000/docs](http://localhost:8000/docs) for the generated documentation.

## Installation

| PHP | OpenSwoole 26.11 | Swoole 6.3 |
|-----|------------------|------------|
| 8.5 | yes              | yes        |
| 8.6 | yes              | not yet: Swoole 6.3 does not compile on 8.6 |

```bash
pecl install openswoole        # or swoole
composer require fastor/fastor
php vendor/bin/fastor init     # writes a main.php to start from
```

The framework stays in `vendor/`. Your project is `main.php` and whatever you add to it.

`php main.php` starts the server. `vendor/bin/fastor run [file]` does the same and takes
`--host`, `--port`, `--workers` and `--env`. The defaults come from `FASTOR_HOST`, `PORT`,
`FASTOR_WORKERS` and `FASTOR_ENV`, which can also be in a `.env` file.

For production, turn on `opcache.enable_cli=1` and `opcache.jit=tracing`.

## Parameters

| Declaration | Comes from |
|---|---|
| name matches `{name}` in the path | path |
| scalar, `array`, backed enum, `DateTimeImmutable` | query string (`?tags[]=a&tags[]=b` for arrays) |
| class with public properties | JSON or form body; the query string for GET |
| `#[Query]`, `#[Header]`, `#[Cookie]`, `#[Body]` | what it says; `$userAgent` reads `user-agent` |
| `#[Body(listOf: Item::class)] array $items` | JSON list of objects |
| any other class, `#[Depends(...)]` | dependency injection |
| `Request`, `Response`, `BackgroundTasks`, `Broadcast`, `App` | the framework |

Invalid input gets a 422 that lists every problem:

```json
{"error": "Validation Failed", "details": [{"in": "body", "path": "age", "message": "Must be between 18 and 99"}]}
```

Constraints are `Email`, `Min`, `Max`, `Range` and `Pattern`. They work on properties, also of
nested objects, and on parameters: `#[Range(1, 100)] int $limit = 20`. Implement
`Fastor\Validation\Constraint` for your own. PHPDoc types such as `list<Item>` and
`non-empty-string` are enforced as well, by [Valinor](https://github.com/CuyZ/Valinor).

## Responses

Return data to send JSON. A response model keeps everything else private:

```php
$app->get('/users/{id}', fn(int $id, Users $users) => $users->find($id), response: UserOut::class);
$app->get('/users', fn(Users $users) => $users->all(), response: 'list<App\UserOut>');
```

Return a `Response` for anything else (`html`, `text`, `file`, `redirect`, `cookie`, `stream`), or
`yield` strings to stream them. `abort(404, 'Not Found')` stops with an error, and
`$app->exceptionHandler(MyException::class, fn($e) => ...)` handles your own exceptions.

## Dependencies

Classes are created automatically. Register what needs setting up:

```php
$app->singleton(Mailer::class, fn() => new Mailer(env('SMTP_URL')));       // once per worker
$app->provide(Tenant::class, fn(Request $r) => Tenant::of($r->header('host'))); // once per request
```

Any function can be a dependency, with parameters like a route's:

```php
function current_user(#[Auth] string $token, Users $users): User
{
    return $users->byToken($token) ?? abort(401, 'Unknown token');
}

$app->provide('auth', new Bearer());
$app->get('/me', fn(#[Depends(current_user(...))] User $user) => $user, response: UserOut::class);
```

Mistakes, such as a dependency that does not exist, stop the server at startup.

### Database connections

Requests run concurrently, and one connection cannot serve two of them at once. **Do not
register a connection as a singleton.** Use a pool, which lends one to each request:

```php
use Fastor\Runtime\Pool;

$pool = new Pool(fn() => new PDO($dsn, $user, $password), size: 16);
$app->provide(PDO::class, $pool->lease(...));

$app->get('/users', fn(PDO $db) => $db->query('SELECT id, name FROM users')->fetchAll(PDO::FETCH_ASSOC));
```

A factory that uses `yield` can clean up. It finishes before the response is sent, and sees the
exception if there was one:

```php
$app->provide(Transaction::class, function (PDO $db) {
    $db->beginTransaction();
    try {
        yield new Transaction($db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
});
```

## Routers and middleware

```php
$users = new Router(prefix: '/users', tags: ['users'], middleware: [new RequireLogin()]);
$users->get('/{id:\d+}', [UserController::class, 'show']);
$app->include($users, '/v1');

$app->addMiddleware(new CorsMiddleware(['allow_origin' => ['https://example.com']]));
$app->addMiddleware(function (Request $request, callable $next) {
    $response = $next($request); // Always a Response, also after an error.
    return $response->header('X-Request-Id', $request->id());
});
```

## Background tasks

```php
$app->post('/orders', function (Order $order, BackgroundTasks $tasks) {
    $tasks->add(send_confirmation(...), $order); // Runs after the response was sent.
    return ['ok' => true];
});
```

Dependencies that `yield` are released by then, so a task should not use a pooled connection
of the request. Call `$pool->use(fn(PDO $db) => ...)` inside the task.

## WebSockets

```php
$app->websocket('/rooms/{room}',
    function (Frame $frame, string $room, Connection $client, Broadcast $broadcast) {
        $broadcast->emit('message', ['room' => $room, 'text' => $frame->data()]);
        return 'sent'; // Goes to this client.
    },
    onOpen: function (Request $request, Connection $client) {
        $client->state['user'] = $request->query('user') ?? abort(401);
    },
);
```

## Memory

Workers live for a long time, so anything that stays behind adds up. Fastor:

- frees everything about a request when it ends, without waiting for the garbage collector;
- makes an autowired class per-request when it uses something per-request, so that a shared
  object cannot keep a user's data;
- refuses singletons that depend on a request;
- replaces a worker that keeps using more than 256 MB (`new App(maxMemory: 512)`), after its
  requests are done and without dropping HTTP connections. WebSocket clients of that worker
  are disconnected with code 1012 and have to reconnect.

What remains yours: do not collect data in static properties, globals or singletons.

## Testing

`Fastor\Testing\TestCase` sends requests to the app without a server or extension:

```php
$this->json('POST', '/signup', ['email' => 'a@b.co', 'age' => 30])->assertStatus(201);
```

Replace a dependency with `$app->setDependency(Mailer::class, $fake)`.

## Upgrading from 0.1

- PHP 8.5 or 8.6 is required.
- `registerDependency()` creates the dependency for every request when the factory takes a
  parameter or yields. Before, the first result was reused for everyone, including auth tokens.
- Fields that a class does not have are ignored instead of rejected.
- The response is sent after all middleware, so middleware can change it.
- `#[Response]` and `response:` convert what a handler returns. A return type only documents it.
- Background tasks run in the same worker. There are no task workers.
- A WebSocket handler is only called for messages. Use `onOpen` for new connections.
- `fastor init` creates `main.php` instead of a second `fastor` script in the project.

## License

MIT
