# Fastor

A fast, typed, coroutine-based PHP framework inspired by FastAPI. Your function
signatures are the validation, the dependency injection and the documentation.

```php
<?php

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
fastor dev
```

Open [localhost:8000/docs](http://localhost:8000/docs) for the generated documentation.

Learn Fastor step by step in the [tutorial](docs/pages/first-steps.md).

## Installation

| PHP | OpenSwoole 26.11 | Swoole 6.3 |
|-----|------------------|------------|
| 8.5 | yes              | yes        |
| 8.6 | yes              | not yet: Swoole 6.3 does not compile on 8.6 |

```bash
pecl install openswoole        # or swoole
composer global require fastor/fastor
fastor init                    # writes a main.php to start from
fastor dev
```

Your project is `main.php` and whatever you add to it. It needs no `vendor` directory. When it has one,
`fastor` loads its packages, and uses the version of Fastor in there if there is one. That is best for
deployments: `composer require fastor/fastor`.

`fastor dev` is for development: it serves `/docs`, shows exception messages, only listens on this
computer, and starts again when a `.php` or `.env` file changes (`--no-reload` turns that off; it
needs the `pcntl` and `posix` extensions, and does not look into `vendor/`). `fastor run [file]` starts
the server for production, on all interfaces and without the documentation (`new App(docs: true)` turns it on).

Both commands take `--host`, `--port`, `--workers` and `--env`. The defaults come from `FASTOR_HOST`,
`PORT`, `FASTOR_WORKERS` and `FASTOR_ENV`, which can also be in a `.env` file next to `main.php`.

For production, turn on `opcache.enable_cli=1` and `opcache.jit=tracing`.

## Parameters

| Declaration | Comes from |
|---|---|
| name matches `{name}` in the path | path |
| scalar, `array`, backed enum, `DateTimeImmutable` | query string (`?tags[]=a&tags[]=b` for arrays) |
| class with public properties, on POST, PUT and PATCH | JSON or form body, for one parameter |
| class marked `#[Query]` or `#[Body]` | query string, or body with any method |
| `#[Query]`, `#[Header]`, `#[Cookie]`, `#[Body]` | what it says; `$userAgent` reads `user-agent` |
| `#[Body(listOf: Item::class)] array $items` | JSON list of objects |
| `#[Body] string $title` | one field of a JSON or form body |
| `UploadedFile $avatar` | file in a multipart form |
| any other class, `#[Depends(...)]` | dependency injection |
| `Request`, `Response`, `BackgroundTasks`, `Broadcast`, `App` | the framework |

Invalid input gets a 422 that lists every problem:

```json
{"error": "Validation Failed", "code": 422, "details": [{"in": "body", "path": "age", "message": "Must be between 18 and 99"}]}
```

Where the source of a parameter is not clear, the server does not start, and the message says what
to add. An unregistered service is never filled in from the request.

A JSON body needs `Content-Type: application/json`. Input classes must not have private properties
unless they have a constructor, because input would be able to set them.

Constraints are `Email`, `Url`, `Uuid`, `Pattern`, `Min`, `Max`, `Range`, `GreaterThan`, `LessThan`,
`MultipleOf`, and `Each` for the items of a list: `#[Each(new Email)] array $to`.
`#[Doc('Shown on the invoice', example: 'ACME')]` only adds to the documentation. They work on properties, also of
nested objects, and on parameters: `#[Range(1, 100)] int $limit = 20`. Implement
`Fastor\Validation\Constraint` for your own. PHPDoc types such as `list<Item>` and
`non-empty-string` are enforced as well, by [Valinor](https://github.com/CuyZ/Valinor).

Dates are written as `2026-01-31` or `2026-01-31T10:00:00Z`. Without a time zone, that of the server counts.

Rules about several fields go into the class:

```php
class Booking implements ValidatesItself
{
    public function __construct(public DateTimeImmutable $from, public DateTimeImmutable $to) {}

    public function errors(): array
    {
        return $this->to > $this->from ? [] : ['to' => 'Must be after from'];
    }
}
```

### Files

```php
$app->post('/avatar', function (#[Max(500_000)] UploadedFile $avatar, Profile $profile) {
    $avatar->moveTo('/data/avatars/' . bin2hex(random_bytes(16)));
});
```

The other fields of the form fill in the body class. Use `?UploadedFile` for an optional file, and
`#[Body(listOf: UploadedFile::class)] array $photos` for a field with several. `$name` and `$type` are what the client
claims: do not use them as a path, or to decide whether a file is safe. The whole request is limited
to 2 MB, unless you raise `new App(maxBodySize: ...)`.

## Responses

Return data to send JSON. A response model keeps everything else private:

```php
$app->get('/users/{id}', fn(int $id, Users $users) => $users->find($id), response: UserOut::class);
$app->get('/users', fn(Users $users) => $users->all(), response: 'list<App\UserOut>');
```

Return a `Response` for anything else (`html`, `text`, `file`, `redirect`, `cookie`, `stream`), or
`yield` strings to stream them. `abort(404, 'Not Found')` stops with an error, and
`$app->exceptionHandler(MyException::class, fn($e) => ...)` handles your own exceptions, with status
500 (422 for a `ValidationException`) unless you set another.

Server-sent events go to an `EventSource` in the browser. Use `Event` to give one a name or an id:

```php
$app->get('/progress', fn(Response $response) => $response->events((function () {
    yield ['percent' => 50];
    yield new Event('finished', event: 'done');
})()));
```

`$app->static('/assets', __DIR__ . '/public')` serves a directory, without PHP files and those that
start with a dot. `$response->file($path, download: 'report.pdf')` has browsers save a file.

When a client chooses which file to send, always pass the directory: `$response->file($name, root: $dir)`.

## Dependencies

Classes are created automatically, once per request. Register what needs setting up:

```php
$app->provide(Tenant::class, fn(Request $r) => Tenant::of($r->header('host'))); // once per request
$app->singleton(Mailer::class, fn() => new Mailer(env('SMTP_URL')));       // once per worker
```

Only `singleton()` and the attribute `#[Singleton]` share an object between requests, and such an
object cannot use anything that belongs to one request.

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

### Security

These read what the client sends, and describe it in `/docs`. Checking it is up to you.

| Register as `auth` | `#[Auth]` gives |
|---|---|
| `new Bearer()` | the token |
| `OAuth2::password(tokenUrl: '/token')`, `OAuth2::authorizationCode(...)` | the token. `/docs` can log in |
| `new Basic()` | `BasicCredentials`, with `matches($name, $password)` |
| `new ApiKey('X-API-Key')`, also in a `'cookie'` or the `'query'` | the key |

With `optional: true`, clients that send nothing get null instead of a 401. `PasswordForm` is the form
that OAuth2 clients send to the token route.

Routers and routes can require a dependency without using its value:

```php
$admin = new Router(prefix: '/admin', dependencies: [only_admins(...)], responses: [403 => 'Not an admin']);
```

It runs before the parameters are validated. For WebSockets, it runs during the handshake.

### Settings

```php
class Settings
{
    public function __construct(public string $databaseUrl, public int $poolSize = 16, public array $origins = []) {}
}

$settings = $app->settings(Settings::class); // DATABASE_URL, POOL_SIZE, ORIGINS=a,b
```

They come from the environment or `.env`, and handlers can take them as a parameter. The server does
not start when one is missing or invalid.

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

A connection that fails its check after an exception or a long pause is replaced. PDO connections
are checked with `SELECT 1`. For others, pass `check: fn(Redis $redis) => (bool) $redis->ping()`.

## Routers and middleware

```php
$users = new Router(prefix: '/users', tags: ['users'], middleware: [new RequireLogin()]);
$users->get('/{id:\d+}', [UserController::class, 'show']);
$app->include($users, '/v1');

// Middleware also runs for WebSockets, before they are connected.
$app->addMiddleware(new CorsMiddleware(['allow_origin' => ['https://example.com']]));
$app->addMiddleware(function (Request $request, callable $next) {
    $response = $next($request); // Always a Response, also after an error.
    return $response->header('X-Request-Id', $request->id());
});
```

Included as well: `SecurityHeadersMiddleware`, `TrustedHostMiddleware(['example.com', '*.example.com'])`
and `HttpsRedirectMiddleware`. Behind nginx or a load balancer, add
`new TrustedProxyMiddleware(['10.0.0.0/8'])` first, or `$request->ip()` is the address of the proxy.

Routes can have a name: `$app->get('/users/{id}', ..., name: 'user')`, then
`$app->url('user', ['id' => 5, 'tab' => 'posts'])` is `/users/5?tab=posts`. In the documentation,
the name is the operation id. `description:`, `deprecated: true` and `new App(openapi: ['servers' => [...]])`
add to it.

Each route has one path: with or without a slash at the end, the other one redirects to it.

## Background tasks

```php
$app->post('/orders', function (Order $order, BackgroundTasks $tasks) {
    $tasks->add(send_confirmation(...), $order); // Runs after the response was sent.
    return ['ok' => true];
});
```

Tasks are dropped when the request fails. Dependencies that `yield` are released by then, so a task should not use a pooled connection
of the request. Call `$pool->use(fn(PDO $db) => ...)` inside the task.

## WebSockets

```php
$app->websocket('/rooms/{room}',
    function (Frame $frame, string $room, Connection $client, Broadcast $broadcast) {
        $broadcast->room($room)->emit('message', ['from' => $client->state['user'], 'text' => $frame->data()]);
        return 'sent'; // Goes to this client.
    },
    onOpen: function (Request $request, Connection $client, string $room) {
        $client->state['user'] = $request->query('user') ?? abort(401);
        $client->join($room);
    },
);
```

- Middleware and `onOpen` run during the handshake. A client that they refuse gets an HTTP error
  and is never connected.
- Browsers may only connect from a page on the same host. Allow others with
  `new App(webSocketOrigins: ['https://example.com'])`.
- `$broadcast->room($room)` reaches the members of a room on all workers of this server, and
  `$broadcast->all()` reaches everyone. Several servers need something like Redis in between.
- Messages of one client are handled in order. One that sends faster than that is disconnected.

## Memory

Workers live for a long time, so anything that stays behind adds up. Fastor:

- frees everything about a request when it ends, without waiting for the garbage collector;
- shares nothing between requests that you did not declare as a singleton;
- refuses singletons that depend on a request;
- refuses bodies above 2 MB, and JSON that would take up far more memory than its size;
- replaces a worker that keeps using more than 256 MB (`new App(maxMemory: 512)`), after its
  requests are done and without dropping HTTP connections. WebSocket clients of that worker
  are disconnected with code 1012 and have to reconnect.

What remains yours: do not collect data in static properties, globals or singletons.

## Testing

`TestClient` loads your `main.php` and sends requests to the app, without a server or extension:

```php
use Fastor\Testing\TestClient;

$client = TestClient::load(__DIR__ . '/../main.php');
$client->app->override(current_user(...), fn() => new User('ann'));

$client->json('POST', '/signup', ['email' => 'a@b.co', 'age' => 30])->assertStatus(201);
```

`$client->upload('/avatar', ['avatar' => 'cat.png'])` sends files, and a `Cookie` header sends cookies.
`resetOverrides()` brings the original dependencies back.

WebSockets work too, broadcasts between clients included:

```php
$ann = $client->websocket('/rooms/red?user=ann');
$bob = $client->websocket('/rooms/red?user=bob');
$ann->send('hello');
$bob->receiveJson(); // ['event' => 'message', 'data' => ['from' => 'ann', 'text' => 'hello']]
$client->websocket('/rooms/red')->response->assertStatus(401);
```

## Logging

Fastor writes JSON lines to stdout. Pass any PSR-3 logger to replace that: `new App(logger: $monolog)`.
Handlers and services get it as `Psr\Log\LoggerInterface`. `accessLog: false` turns off the line per
request. Errors are always logged, without the arguments of the functions in the trace.

## Upgrading from 0.1

- PHP 8.5 or 8.6 is required.
- `registerDependency()` and `getDependency()` are gone. Use `provide()` for something per request
  or `singleton()` for something shared, and `resolve()`. Before, the first result was reused for
  everyone, including auth tokens.
- Autowired classes are created per request. Mark shared ones with `#[Singleton]`.
- Classes in GET and WebSocket handlers need `#[Query]`, `#[Body]` or a registration.
- `/docs` is only there in development, or with `docs: true`.
- WebSocket middleware runs, other origins are refused, and refused clients get an HTTP error.
- JSON bodies need a JSON content type. Cookies are `HttpOnly` and `SameSite=Lax` by default.
- `/users/` redirects to `/users`, and `%2F` in a path parameter does not match `{name}`. Use `{name:.+}`.
- The cache is gone: `useFileCache()`, `useRedisCache()` and `cache()`. Register the PSR-16 cache you
  like with `singleton()`. The Redis one shared a connection between requests, which crashed workers.
- `enableDebug()` and `disableLogging()` are the options `debug:` and `accessLog:`. `Logger` has no
  static methods any more. `mount()`, `configure()`, `disableHttp()` and `disableWs()` are gone;
  pass server settings with `settings:`.
- Fields that a class does not have are ignored instead of rejected.
- The response is sent after all middleware, so middleware can change it.
- `#[Response]` and `response:` convert what a handler returns. A return type only documents it.
- Background tasks run in the same worker. There are no task workers.
- A WebSocket handler is only called for messages. Use `onOpen` for new connections.
- `fastor init` creates `main.php` instead of a second `fastor` script in the project.

## License

MIT
