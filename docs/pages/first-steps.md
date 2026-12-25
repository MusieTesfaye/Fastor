# First steps

Fastor needs PHP 8.5 or newer and one server extension, OpenSwoole or Swoole.

```bash
pecl install openswoole
composer require fastor/fastor
php vendor/bin/fastor init
```

`init` writes a `main.php` like this one:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Fastor\App;

$app = new App(title: 'My API');

$app->get('/hello/{name}', function (string $name) {
    return ['message' => "Hello, $name!"];
});

$app->run();
```

Start it:

```bash
php vendor/bin/fastor dev
```

Open <http://localhost:8000/hello/ann>, or ask from another terminal:

```http
GET /hello/ann

200
{"message": "Hello, ann!"}
```

What a handler returns is sent as JSON. That goes for arrays, objects, numbers, texts and null.

## Look at the documentation

Open <http://localhost:8000/docs>. Fastor read the function and wrote that page: the path, its
parameter, and what can go wrong. You can send requests from there. The same description, as an
OpenAPI document, is at `/openapi.json`, for tools that generate clients.

## Change something

`fastor dev` watches your `.php` and `.env` files. Save a change, and the server starts again. After
a syntax error it shows the mistake and waits for the next save.

It is for development only: it shows the messages of exceptions, and only this computer can connect.
[Deployment](deployment.md) covers the real thing.

## If you come from PHP-FPM

One difference matters from the first day. The file runs **once**, when the server starts, and then
the process stays and handles many requests at the same time. Don't `echo`, don't call `exit`, and
don't use `$_GET` or `$_POST`: take [parameters](parameters.md) instead. [How requests
run](concurrency.md) has the details.
