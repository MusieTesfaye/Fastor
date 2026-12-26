# Startup and shutdown

Some things should happen once, and not for every request: warming a cache, loading a model, saying
goodbye to a service.

```php
class Rates
{
    public array $byCurrency = [];
}

$app->singleton(Rates::class);

$app->onStartup(function (Fastor\App $app) {
    $app->resolve(Rates::class)->byCurrency = ['USD' => 1.08];
});

$app->onShutdown(function (Fastor\App $app) {
    // Send what is still buffered, for example.
});

$app->get('/rates/{currency}', fn(string $currency, Rates $rates) => $rates->byCurrency[$currency] ?? abort(404));
```

`TestClient` runs the callbacks too, so tests see the same app.

## Once per worker

The server consists of several processes, the workers. Each runs these callbacks and has its own copy of
everything. So don't use them for what may only happen once, such as migrations.

Requests wait until the callbacks are done. If one throws, the server stops and logs why. It is better not
to start than to answer every request with an error.

## What runs when

| When | What | How often |
|---|---|---|
| `fastor run` | your file, from top to bottom | once |
| before the first request | routes and dependencies are checked | once |
| a worker starts | `onStartup()` | once per worker |
| a request arrives | middleware, dependencies, handler | per request |
| a worker stops | `onShutdown()` | once per worker |

!!! warning
    Don't open connections directly in your file. That code runs before the workers exist, and they would
    share one connection. `singleton()`, `Pool` and `onStartup()` create things inside of the worker.

## Something that repeats

Start a timer with the functions of the server extension:

```php skip
$app->onStartup(function (Fastor\App $app) {
    OpenSwoole\Timer::tick(60_000, fn() => $app->resolve(Rates::class)->refresh());
});
$app->onShutdown(fn() => OpenSwoole\Timer::clearAll());
```

It runs in every worker. For jobs that must run once, use `cron` or a queue.

## Stopping

When the server gets a signal to stop, it accepts no new connections, lets running requests finish for up
to 10 seconds, and then runs the shutdown callbacks.
