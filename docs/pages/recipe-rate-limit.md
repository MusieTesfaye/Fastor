# Recipe: rate limits

Limit how often someone can do something, such as trying passwords.

```php
use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;

class RateLimit
{
    /** @var array<string, array{count: int, until: int}> */
    private array $windows = [];

    public function __construct(private int $limit, private int $seconds) {}

    public function __invoke(Request $request, callable $next): mixed
    {
        $now = time();
        $this->windows = array_filter($this->windows, fn(array $window) => $window['until'] > $now);
        $window = &$this->windows[$request->ip() ?? ''];
        $window ??= ['count' => 0, 'until' => $now + $this->seconds];
        if (++$window['count'] > $this->limit) {
            throw new HttpException(429, 'Too many attempts', headers: ['Retry-After' => (string) ($window['until'] - $now)]);
        }
        return $next($request);
    }
}

$app->post('/token', fn() => 'try', middleware: [new RateLimit(limit: 2, seconds: 60)]);
```

```http
POST /token

200
"try"
```

```http
POST /token

200
"try"
```

```http
POST /token

429
{"error": "Too many attempts", "code": 429}
```

## Good to know

- This counts per worker. With 8 workers, someone gets up to 8 times the limit. That is enough to slow down
  guessing. For an exact limit, count in Redis with `INCR` and `EXPIRE`.
- Behind a proxy, add [`TrustedProxyMiddleware`](middleware.md#behind-a-proxy) first. Otherwise everyone
  has the address of the proxy, and shares one limit.
- For logins, also count per user name, because an attacker can have many addresses.
- nginx can do this as well, with `limit_req`. Requests don't even reach PHP then.
