# App

`Fastor\App` is where routes, services and options come together.

## Options { #options }

`new App(...)`. All are optional, and best given by name: `new App(title: 'Shop', workers: 4)`.

| Option | Default | Meaning |
|---|---|---|
| `string $title` | `Fastor API` | name of the API in the documentation |
| `string $version` | `0.1.0` | version of your API, not of Fastor |
| `string $description` | empty | text at the top of the documentation. Can be Markdown |
| `?bool $docs` | in development | serve `/docs` and `/openapi.json` |
| `string $docsUrl` | `/docs` | where Swagger UI is |
| `string $openapiUrl` | `/openapi.json` | where the document is |
| `array $openapi` | `[]` | merged into the OpenAPI document |
| `?bool $debug` | in development | send the messages of unexpected exceptions to clients |
| `?int $workers` | one per CPU core | processes that handle requests |
| `int $maxMemory` | `256` | megabytes a worker may keep using before it is replaced. 0 turns it off |
| `int $maxBodySize` | 2 MB | largest request and WebSocket message, in bytes |
| `int $idleTimeout` | `60` | seconds after which a client that sends nothing is disconnected. 0 turns it off |
| `?array $webSocketOrigins` | same host | websites that may open WebSockets, or `['*']` |
| `?LoggerInterface $logger` | JSON on stdout | any PSR-3 logger |
| `bool $accessLog` | `true` | log every request. Errors are always logged |
| `array $settings` | `[]` | passed to the OpenSwoole or Swoole server |

## Routes { #routes }

```php skip
get(string $path, callable|string|array $handler, ...options): App
post(...)  put(...)  patch(...)  delete(...)
addRoute(string $method, string $path, callable|string|array $handler, ...options): App
```

`addRoute()` is for other methods, such as `OPTIONS`. `HEAD` requests go to the `GET` route.

A handler is a function, `[Controller::class, 'method']`, `'Controller@method'` or an object with
`__invoke()`.

| Option | Meaning |
|---|---|
| `?string $response` | [response model](response-models.md): a class, or `list<Class>` |
| `?int $status` | of a successful response |
| `array $middleware` | wraps this route, after that of the app and the router |
| `array $dependencies` | must succeed before the handler |
| `?string $name` | for `url()`, and the `operationId` |
| `?string $summary`, `?string $description` | texts for the documentation |
| `array $tags` | groups in the documentation |
| `array $responses` | other answers: `[404 => 'No such item']` |
| `bool $deprecated` | crossed out in the documentation |
| `array $options` | your own data for middleware: `$request->getAttribute('route_options')`. `['hidden' => true]` keeps the route out of the documentation |

| Method | Meaning |
|---|---|
| `websocket(string $path, ?callable $handler, ?callable $onOpen, ?callable $onClose, array $options, array $middleware)` | [WebSockets](websockets.md) |
| `static(string $path, string $directory, ?int $maxAge)` | [a directory of files](responses.md#a-directory-of-files) |
| `include(Router $router, string $prefix)` | the routes of a [router](bigger-apps.md) |
| `url(string $name, array $params)` | the path of a named route. Other parameters go into the query |
| `router()` | the main router of the app |

## Dependencies { #dependencies }

| Method | Meaning |
|---|---|
| `provide(string $name, ?callable $factory)` | create it once per request |
| `singleton(string $name, ?callable $factory)` | create it once per worker |
| `setDependency(string $name, mixed $instance)` | use this object |
| `settings(string $class, string $prefix)` | fill a class from the [environment](settings.md), and register it |
| `resolve(string $name)` | get a dependency yourself, outside of handlers |
| `override(Closure\|string $dependency, callable $factory)` | replace one in tests |
| `resetOverrides()` | bring the originals back |

Without a factory, the class is created from its constructor.

## Behavior { #behavior }

| Method | Meaning |
|---|---|
| `addMiddleware(callable\|string $middleware)` | [middleware](middleware.md) for everything. The first one added is the outermost |
| `exceptionHandler(string $class, callable $handler)` | what to answer for an [exception](errors.md#your-own-exceptions) |
| `onStartup(callable $callback)`, `onShutdown(callable $callback)` | run in every [worker](lifecycle.md) |

## Running { #running }

| Method | Meaning |
|---|---|
| `run(?string $host, ?int $port)` | start the server. The options of the command line come first |
| `boot()` | check all routes and dependencies without starting |
| `isDev()` | whether `FASTOR_ENV` is `development` |
| `isRunning()` | whether `run()` was called |
| `App::getInstance()` | the app that was created last |

## Functions { #functions }

These are available everywhere.

| Function | Meaning |
|---|---|
| `abort(int $code, string $message)` | stop the request with an error |
| `request()`, `response()` | those of the current request |
| `app()` | the app |
| `env(string $key, mixed $default)` | an environment variable. `true`, `false` and `null` are converted |
| `cpu_count()` | the number of CPU cores |
