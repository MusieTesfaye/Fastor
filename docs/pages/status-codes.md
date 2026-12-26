# Status codes

A successful response has the status 200. Give a route another one with `status:`.

```php
$app->post('/items', fn() => ['id' => 1], status: 201);
$app->delete('/items/{id}', function (int $id) {}, status: 204);
```

```http
POST /items

201
{"id": 1}
```

```http
DELETE /items/1

204
```

The documentation shows the same status.

## Which one

| Status | Meaning | In Fastor |
|---|---|---|
| 200 | here it is | the default |
| 201 | created | `status: 201` |
| 202 | accepted, and will be done later | `status: 202` |
| 204 | done, nothing to say | `status: 204` |
| 302, 303, 307 | look there | `$response->redirect($url, 303)` |
| 400 | the request makes no sense | automatic for broken JSON |
| 401 | who are you? | automatic with [security](security.md) |
| 403 | you may not do this | `abort(403)` |
| 404 | does not exist | automatic for unknown paths, `abort(404)` for data |
| 405 | wrong method for this path | automatic |
| 409 | conflicts with what is there | `abort(409)` |
| 413 | too large | automatic |
| 415 | wrong content type | automatic |
| 422 | the data is not valid | automatic |
| 429 | too many requests | `abort(429)` |
| 500 | a mistake in the server | automatic |
| 503 | overloaded or in maintenance | automatic when a [pool](database.md) is empty |

## Decide in the handler

```php
use Fastor\Http\Response;

class Store
{
    public static array $items = [];
}

$app->put('/things/{id}', function (int $id, Response $response) {
    $isNew = !isset(Store::$items[$id]);
    Store::$items[$id] = true;
    return $response->status($isNew ? 201 : 200)->json(['id' => $id]);
});
```

```http
PUT /things/4

201
{"id": 4}
```

```http
PUT /things/4

200
{"id": 4}
```

## Document the others

`responses:` describes answers that the types don't show:

```php
$app->get('/reports/{id}', fn(int $id) => $id === 1 ? 'ready' : abort(404, 'No such report'),
    responses: [404 => 'No such report', 429 => 'More than 10 per minute']);
```

Routers have `responses:` as well, for all of their routes.
