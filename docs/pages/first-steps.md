# First steps

## Install

Fastor needs PHP 8.5 or newer and one server extension, OpenSwoole or Swoole.

```bash
pecl install openswoole
composer global require fastor/fastor
```

Now there is a `fastor` command for all your projects. If your shell does not find it, add the folder
that this prints to your `PATH`:

```bash
composer global config bin-dir --absolute
```

Check that it works. This also shows which server extension it found:

```bash
fastor --version
```

## Create an app

```bash
mkdir my-api && cd my-api
fastor init
```

`init` writes one file, `main.php`. That is the whole project. There is no `vendor` directory, and no
configuration.

```php
<?php

use Fastor\App;

$app = new App(title: 'My API');

$app->get('/hello/{name}', function (string $name) {
    return ['message' => "Hello, $name!"];
});

$app->run();
```

## Start it

```bash
fastor dev
```

```text
Watching /home/ann/my-api for changes
Fastor is running on http://127.0.0.1:8000
```

Open <http://localhost:8000/hello/ann>, or ask from another terminal with
`curl localhost:8000/hello/ann`:

```http
GET /hello/ann

200
{"message": "Hello, ann!"}
```

## Look at the documentation

Open <http://localhost:8000/docs>. Fastor read the function and wrote that page: the path, its
parameter, and what can go wrong. Press "Try it out" to send a request from there.

The same description, as an OpenAPI document, is at <http://localhost:8000/openapi.json>. Tools
generate clients from it, for TypeScript or mobile apps for example.
[API documentation](openapi.md) has more about both.

## Step by step

```php skip
$app = new App(title: 'My API');
```

`$app` is where everything is registered. The title appears in the documentation.

```php skip
$app->get('/hello/{name}', ...);
```

This is a route. It connects a **method** and a **path** to a function. The part in braces is a
variable. There is one method on `$app` for each HTTP method:

| Method | Usually |
|---|---|
| `$app->get()` | reads data |
| `$app->post()` | creates something |
| `$app->put()` | replaces something |
| `$app->patch()` | changes a part of something |
| `$app->delete()` | deletes something |

```php skip
function (string $name) { ... }
```

This is the handler. Fastor calls it for every request that matches. It sees the parameter `$name`,
finds the same name in the path, and passes that part of the address.

```php skip
return ['message' => "Hello, $name!"];
```

What a handler returns is sent as JSON. That goes for arrays, objects, numbers, texts and null.
[Responses](responses.md) shows how to send something else.

```php skip
$app->run();
```

This starts the server. Nothing after it runs until the server stops.

## Change something

`fastor dev` watches your `.php` and `.env` files. Save a change, and the server starts again. After
a syntax error it shows the mistake and waits for the next save.

It is for development only: it shows the messages of exceptions, and only this computer can connect.
`fastor run` is for production. [Deployment](deployment.md) covers that.

## When a project needs packages

Use Composer as usual, and `fastor` loads them:

```bash
composer require firebase/php-jwt
```

Add Fastor itself when others work on the project or you deploy it. That fixes the version for
everyone, and your editor finds the classes:

```bash
composer require fastor/fastor
```

The command stays the same. `fastor dev` notices that the project has its own Fastor and uses that one.

## If you come from PHP-FPM

One difference matters from the first day. The file runs **once**, when the server starts, and then
the process stays and handles many requests at the same time.

- Don't `echo`. Return what you want to send.
- Don't call `exit` or `die`. They would stop the server for everyone. Use `abort()`.
- Don't use `$_GET`, `$_POST`, `$_COOKIE` or `$_SERVER`. Take [parameters](path-parameters.md) instead.
- Don't keep data about a user in static properties. The next user would see it.

[How requests run](concurrency.md) has the details.

## Recap

- `fastor init` writes a `main.php`, and `fastor dev` runs it.
- A route is a method, a path and a function.
- The parameters of the function say what it needs, and what it returns is the answer.
- `/docs` is always up to date, because it comes from the code.
