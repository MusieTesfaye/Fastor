# Recipe: a website with its API

One Fastor app can serve a built frontend, such as one made with React or Vue, and the API it uses.

```php skip
$app->include($api, '/api');

$app->static('/assets', __DIR__ . '/dist/assets', maxAge: 31_536_000);
$app->get('/{page:(?!api/).*}', fn(Response $response) => $response->file(__DIR__ . '/dist/index.html'),
    options: ['hidden' => true]);
```

- Files in `dist/assets` have a hash in their name, so browsers may keep them for a year.
- Every other address gets `index.html`, and the router in the browser decides what to show.
- Addresses that begin with `/api/` don't match that route, so a wrong one is still a 404.

Both have the same origin. You need no CORS, and login cookies just work.

## During development

Run the server of the frontend tool, and let it pass `/api` on. With Vite:

```js
export default {
  server: { proxy: { '/api': 'http://localhost:8000' } },
}
```

## On another domain

When website and API have different domains, browsers ask for permission first. `CorsMiddleware` answers:

```php
use Fastor\Middleware\CorsMiddleware;

$app->addMiddleware(new CorsMiddleware(['allow_origin' => ['https://app.example.com'], 'allow_credentials' => true]));
$app->post('/orders', fn() => 'ok');
```

```http
OPTIONS /orders
Origin: https://app.example.com
Access-Control-Request-Method: POST

204
```

See [CORS](cors.md).
