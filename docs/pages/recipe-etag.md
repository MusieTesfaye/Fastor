# Recipe: don't send what the client has

An ETag is a fingerprint of the content. The client sends it back the next time, and gets a short 304 if
nothing changed.

```php
use Fastor\Http\Request;

function etag(Request $request, callable $next): mixed
{
    $response = $next($request);
    if ($response->getStatusCode() !== 200 || $response->isStream()) {
        return $response;
    }
    $tag = '"' . hash('xxh128', $response->getContent()) . '"';
    $response->header('ETag', $tag)->header('Cache-Control', 'private, no-cache');

    return $request->header('If-None-Match') === $tag ? $response->status(304)->end() : $response;
}

$app->get('/catalog', fn() => ['pen', 'ink'], middleware: [etag(...)]);
```

```php after
$tag = $client->get('/catalog')->assertStatus(200)->response()->getHeader('ETag');

$client->get('/catalog', ['If-None-Match' => $tag])->assertStatus(304)->assertContent('');
```

This saves the transfer, not the work: the handler still runs. To save that too, compare something cheap
first, such as the time of the last change, and answer before you load the data.

[Static files](responses.md#a-directory-of-files) do this by themselves.
