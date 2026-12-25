# App

## Options { #options }

All are optional: `new App(title: 'Shop', workers: 4)`.

| Option | Default | Meaning |
|---|---|---|
| `title`, `version`, `description` | `Fastor API`, `0.1.0` | for the documentation |
| `docs` | in development | serve `/docs` and `/openapi.json` |
| `docsUrl`, `openapiUrl` | `/docs`, `/openapi.json` | where |
| `openapi` | `[]` | merged into the OpenAPI document |
| `debug` | in development | send the messages of unexpected exceptions to clients |
| `workers` | one per CPU core | processes that handle requests |
| `maxMemory` | `256` | megabytes a worker may keep using before it is replaced. 0 turns it off |
| `maxBodySize` | 2 MB | largest request and WebSocket message, in bytes |
| `idleTimeout` | `60` | seconds after which a client that sends nothing is disconnected. 0 turns it off |
| `webSocketOrigins` | same host | websites that may open WebSockets |
| `logger` | JSON on stdout | any PSR-3 logger |
| `accessLog` | `true` | log every request |
| `settings` | `[]` | passed to the OpenSwoole or Swoole server |

## Routes { #routes }

`get()`, `post()`, `put()`, `patch()` and `delete()` take a path, a handler and these options.
`addRoute('OPTIONS', ...)` is for other methods.

| Option | Meaning |
|---|---|
| `response` | [response model](request-body.md#decide-what-goes-out): a class, or `list<Class>` |
| `status` | of a successful response |
| `middleware`, `dependencies` | run before the handler |
| `name` | for `url()` |
| `summary`, `description`, `tags`, `responses`, `deprecated` | [documentation](openapi.md) |
| `options` | your own data for middleware: `$request->getAttribute('route_options')` |

A handler is a function, `[Controller::class, 'method']`, `'Controller@method'` or an object with
`__invoke()`.

| Method | |
|---|---|
| `websocket($path, $handler, $onOpen, $onClose)` | [WebSockets](websockets.md) |
| `static($path, $directory, $maxAge)` | [a directory of files](responses.md#a-directory-of-files) |
| `include($router, $prefix)` | [routers](bigger-apps.md) |
| `url($name, $params)` | the path of a named route |

## Everything else { #methods }

| Method | |
|---|---|
| `provide($name, $factory)` | a dependency per request |
| `singleton($name, $factory)` | a dependency per worker |
| `setDependency($name, $object)` | use an existing object |
| `resolve($name)` | get a dependency yourself |
| `override($dependency, $factory)`, `resetOverrides()` | for tests |
| `settings($class, $prefix)` | [settings](settings.md) |
| `addMiddleware($middleware)` | [middleware](middleware.md) |
| `exceptionHandler($class, $handler)` | [errors](errors.md#your-own-exceptions) |
| `onStartup($callback)`, `onShutdown($callback)` | run in every worker |
| `run($host, $port)` | start the server |

## Functions { #functions }

`app()`, `request()` and `response()` give the current ones, `abort($status, $message)` stops the
request, and `env($name, $default)` reads the environment.
