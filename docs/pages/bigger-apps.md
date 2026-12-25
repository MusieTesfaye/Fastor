# Bigger applications

A `Router` is a group of routes. Put each one in its own file.

```php
// users.php
use Fastor\Router;

$users = new Router(prefix: '/users', tags: ['users']);

$users->get('/', fn() => ['ann', 'bob']);
$users->get('/{id:\d+}', [UserController::class, 'show'], name: 'user');

class UserController
{
    public function show(int $id): array
    {
        return ['id' => $id];
    }
}
```

`main.php` puts them together:

```php
$app->include($users, '/v1');
```

```http
GET /v1/users/5

200
{"id": 5}
```

Controllers are classes like any other: ask for services in the constructor, and for input in the
method. A new one is created for every request.

A layout that works well:

```text
main.php          creates the app, registers services, includes routers
src/Users/        router, controller, input classes and services about users
src/Orders/
tests/
```

Autoload `src/` with Composer, and let each router file `return` its router:

```php skip
$app->include(require __DIR__ . '/src/Users/routes.php', '/v1');
```

## What routers share

| Option | Meaning |
|---|---|
| `prefix` | goes before every path |
| `tags` | groups the routes in the documentation |
| `middleware` | wraps every route |
| `dependencies` | must succeed before every handler |
| `responses` | other answers, for the documentation |

Routers can include routers.

## Names instead of paths

A route with a name can be linked to. Change the path later, and the links follow.

```php
$app->get('/links', fn() => $app->url('user', ['id' => 5, 'tab' => 'posts']));
```

```http
GET /links

200
"/v1/users/5?tab=posts"
```
