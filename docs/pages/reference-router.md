# Router

`Fastor\Router` is a group of routes. [Bigger applications](bigger-apps.md) shows how to use it.

## Options { #options }

```php skip
new Router(
    prefix: '/users',
    tags: ['users'],
    middleware: [new Audit()],
    dependencies: [current_user(...)],
    responses: [401 => 'Not logged in'],
);
```

| Option | Meaning |
|---|---|
| `string $prefix` | goes before every path |
| `array $tags` | for routes that have none themselves |
| `array $middleware` | runs before that of the route |
| `array $dependencies` | must succeed before every handler, WebSockets included |
| `array $responses` | other answers, for the documentation |

## Methods { #methods }

`get()`, `post()`, `put()`, `patch()`, `delete()`, `addRoute()`, `websocket()` and `static()` are the
same as those of the [app](reference-app.md#routes).

| Method | Meaning |
|---|---|
| `includeRouter(Router $router, string $prefix)` | a router in a router. Prefixes, middleware and dependencies add up |
| `middleware(callable\|string $middleware)` | add middleware to the route that was added last |
| `public()` | set the option `public` of the route that was added last, for your own middleware |
| `getRoutes()`, `getWebSocketRoutes()` | what is registered, for tools of your own |
| `url(string $name, array $params)` | the path of a named route |
