# Responses

Return data for JSON. For everything else, ask for the `Response`.

```php
use Fastor\Http\Response;

$app->get('/page', fn(Response $response) => $response->html('<h1>Hello</h1>'));
$app->get('/robots.txt', fn(Response $response) => $response->text('User-agent: *'));
$app->get('/old', fn(Response $response) => $response->redirect('/page'));
$app->get('/headers', fn(Response $response) => $response->header('X-Version', '2')->json(['ok' => true]));
$app->get('/remember', fn(Response $response) => $response->cookie('theme', 'dark', expire: time() + 86400)->json(true));
$app->delete('/items/{id}', function (int $id) {}, status: 204);
```

```http
GET /page

200
<h1>Hello</h1>
```

The status is 200, unless the route has a `status:` or the handler calls `$response->status()`.

## Files

```php
$app->get('/report', fn(Response $response) => $response->file(__FILE__, download: 'report.php'));
```

!!! warning
    When the client chooses which file it gets, always pass the directory:
    `$response->file($name, root: '/data/reports')`. Without `root`, `../../etc/passwd` is a valid
    choice.

## A directory of files

```php skip
$app->static('/assets', __DIR__ . '/public', maxAge: 3600);
```

It sends the files of `public`, except PHP files and those that start with a dot. Browsers ask again
after an hour, and get a short 304 if nothing changed. A CDN or nginx in front is still faster.

## Streams

`yield` strings, and they are sent as they come. That keeps the memory low, however long the export is.

```php
$app->get('/export', function (Response $response) {
    return $response->stream((function () {
        yield "id,name\n";
        foreach (['Ann', 'Bob'] as $id => $name) {
            yield "$id,$name\n";
        }
    })(), 'text/csv');
});
```

```http
GET /export

200
id,name
0,Ann
1,Bob
```

It stops when the client leaves.

## Server-sent events

For a page that shows progress or news, without the effort of a WebSocket. In the browser, read it
with `new EventSource('/progress')`.

```php
use Fastor\Http\Event;

$app->get('/progress', fn(Response $response) => $response->events((function () {
    yield ['percent' => 50];
    yield new Event('finished', event: 'done');
})()));
```

```http
GET /progress

200
data: {"percent":50}

event: done
data: finished
```

An `Event` can have an `id`. A browser that reconnects sends the last one as the `Last-Event-ID` header,
so you can continue there.
