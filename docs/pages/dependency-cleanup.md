# Dependencies with cleanup

Some things have to be closed or given back: connections, locks, temporary files. Use `yield` instead of
`return`. What comes after it runs when the handler is done.

```php
class Lock
{
    public static array $log = [];
}

$app->provide(Lock::class, function () {
    Lock::$log[] = 'locked';
    try {
        yield new Lock();
    } finally {
        Lock::$log[] = 'released';
    }
});

$app->get('/locked', fn(Lock $lock) => Lock::$log);
$app->get('/log', fn() => Lock::$log);
```

```http
GET /locked

200
["locked"]
```

```http
GET /log

200
["locked", "released"]
```

## In which order

1. Dependencies are created.
2. The handler runs.
3. The part after `yield` runs, the last dependency first.
4. The response is sent.
5. [Background tasks](background-tasks.md) run.

Because cleanup is before sending, a commit that fails there still becomes an error for the client. The
other side of this: background tasks cannot use the object any more.

## When the request fails

The exception appears at the `yield`. Catch it to do something else than on success, and throw it again:

```php
class Unit
{
    public static array $log = [];
}

$app->provide(Unit::class, function () {
    try {
        yield new Unit();
        Unit::$log[] = 'commit';
    } catch (Throwable $e) {
        Unit::$log[] = 'rollback';
        throw $e;
    }
});

$app->post('/works', fn(Unit $unit) => 'ok');
$app->post('/fails', fn(Unit $unit) => abort(409, 'Taken'));
$app->get('/units', fn() => Unit::$log);
```

```http
POST /works

200
"ok"
```

```http
POST /fails

409
{"error": "Taken", "code": 409}
```

```http
GET /units

200
["commit", "rollback"]
```

This is all that a database transaction needs. [Databases](database.md#transactions) has the real one.

!!! note
    With `try` and `finally` the cleanup always runs. Code directly after `yield`, without them, only runs
    when the request succeeded.

## For the whole server

Things that live as long as the server are opened and closed in
[startup and shutdown callbacks](lifecycle.md).
