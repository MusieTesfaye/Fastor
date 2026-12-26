# How requests run

With PHP-FPM, every request starts from nothing and has a process to itself. With Fastor, your file
runs once. The process stays, and handles many requests at the same time. That is why it is fast, and
it changes three habits.

## Waiting is free, computing is not

Every request runs in a coroutine. When it waits, for a query, an HTTP call or `sleep()`, the worker
continues with other requests. You write ordinary code for that:

```php skip
$app->get('/weather', fn() => json_decode(file_get_contents('https://weather.example/today')));
```

A calculation that takes a second blocks its worker for a second. There is one worker per CPU core, so
move long calculations to a queue.

## What stays, stays for everyone

Static properties, globals and singletons survive the request, and the next visitor sees them.

```php skip
class CurrentUser
{
    public static ?User $user = null; // Never do this: requests overwrite each other's user.
}
```

Pass such things as [dependencies](dependencies.md). Fastor creates those per request and shares
nothing that you did not declare with `singleton()`.

!!! warning "Between two waits"
    Even within one request, the world can change while you wait. If you check that a seat is free,
    then wait for a payment, somebody else may have taken it. Let the database decide, with a
    transaction or a unique index.

## Connections cannot be shared

Two requests on one database connection mix up their results. Use a [pool](database.md).

## See it yourself

Two requests that wait one second each, in one worker:

```php skip
$app->get('/wait', function () {
    sleep(1);
    return 'done';
});
```

```bash
time (curl -s localhost:8000/wait & curl -s localhost:8000/wait & wait)
```

This takes one second and not two. With `for ($i = 0; $i < 1e9; $i++);` in place of `sleep(1)`, they run one
after another, if they reach the same worker.

## What gives way to others

| Waits without blocking | Blocks the worker |
|---|---|
| PDO for MySQL, `mysqli`, `phpredis` | `mongodb` and other extensions with their own network code |
| curl, `file_get_contents()`, sockets | long calculations |
| `sleep()`, `usleep()` | `password_hash()` |
| reading and writing files | |

PDO for PostgreSQL and SQLite depends on the extension and how it was built. For Swoole, `php --ri swoole`
lists `coroutine_pgsql` and `coroutine_sqlite`. Or test it as above, with `SELECT pg_sleep(1)`.

## Memory

Fastor frees everything about a request when it ends. A list in a static property that only grows is
yours to avoid. As a safety net, a worker that keeps using more than 256 MB is replaced when its
requests are done. `new App(maxMemory: 512)` changes the limit.

## Several things at once

A handler can wait for two things at the same time. This is plain OpenSwoole or Swoole, and `go` stands
for their `Coroutine::create()`:

```php skip
$results = new Channel(2);
go(fn() => $results->push(fetch_orders()));
go(fn() => $results->push(fetch_invoices()));
$both = [$results->pop(), $results->pop()];
```

`request()` finds the current request in there too.
