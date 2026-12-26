# Logging

Fastor writes one line of JSON per event to stdout. Docker, systemd and log services collect that.

```json
{"timestamp":"2026-01-31T10:00:00+00:00","level":"INFO","request_id":"0438f5a91ca37c80","message":"GET /items 200 1.2ms"}
```

## Your own lines

Ask for the logger of PSR-3, the common interface for PHP:

```php
use Psr\Log\LoggerInterface;

class Shipping
{
    public function __construct(private LoggerInterface $logger) {}

    public function send(int $order): bool
    {
        $this->logger->info('Order sent', ['order' => $order]);
        return true;
    }
}

$app->post('/orders/{id}/send', fn(int $id, Shipping $shipping) => $shipping->send($id));
```

```http
POST /orders/7/send

200
true
```

Put values into the second argument and not into the text. Log services can search them then.

## Find all lines of a request

Every line has the `request_id`. Errors with status 500 contain it as well, so a user can tell you which
one it was. Send it with every response, if you like:

```php
use Fastor\Http\Request;

$app->addMiddleware(fn(Request $request, callable $next) => $next($request)->header('X-Request-Id', $request->id()));
```

## Another logger

Any PSR-3 logger works, Monolog for example:

```php skip
$logger = new Monolog\Logger('api', [new Monolog\Handler\StreamHandler('php://stdout')]);

$app = new App(logger: $logger);
```

`new App(accessLog: false)` turns off the line for every request. Errors are always logged.

## Keep secrets out

Error entries contain the trace without the arguments of functions, because those can be passwords. Take
the same care in your own lines: no tokens, no passwords, no complete request bodies.
