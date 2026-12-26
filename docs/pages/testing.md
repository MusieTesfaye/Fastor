# Testing

`TestClient` calls your app directly. There is no server to start and no extension to install, so
tests are fast and run anywhere. It works with PHPUnit, Pest or a plain script.

Say this is `main.php`:

```php
use Fastor\Attributes\Auth;
use Fastor\Auth\Bearer;
use Fastor\Depends\Depends;

class User
{
    public function __construct(public string $name) {}
}

function current_user(#[Auth] string $token): User
{
    abort(401, 'Would ask the database');
}

$app->provide('auth', new Bearer());
$app->get('/me', fn(#[Depends(current_user(...))] User $user) => $user);
$app->post('/greet', fn(#[Fastor\Attributes\Body] string $name) => ['hello' => $name]);

$app->run();
```

Load it in a test:

```php skip
use Fastor\Testing\TestClient;

$client = TestClient::load(__DIR__ . '/../main.php');
```

`run()` does nothing there. Then send requests:

```php after
$client->json('POST', '/greet', ['name' => 'Ann'])
    ->assertStatus(200)
    ->assertJson(['hello' => 'Ann']);

$client->get('/me')->assertStatus(401);
```

`json()` gives the decoded body for your own assertions.

## Replace a dependency

Tests should not need a real login or a real payment service.

```php after
$app->override(current_user(...), fn() => new User('ann'));

$client->get('/me')->assertJson(['name' => 'ann']);

$app->resetOverrides();
```

`$client->app` is the app when you don't have it at hand.

## A whole test class

With PHPUnit, installed by `composer require --dev phpunit/phpunit`:

```php skip
final class ApiTest extends PHPUnit\Framework\TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = TestClient::load(__DIR__ . '/../main.php');
        $this->client->app->override(current_user(...), fn() => new User('ann'));
    }

    public function testGreets(): void
    {
        $response = $this->client->json('POST', '/greet', ['name' => 'Ann'])->assertStatus(200);

        self::assertSame(['hello' => 'Ann'], $response->json());
    }

    public function testNeedsAName(): void
    {
        $response = $this->client->json('POST', '/greet')->assertStatus(422);

        self::assertSame('name', $response->json()['details'][0]['path']);
    }
}
```

## Test the refusals

Most bugs in APIs are about what should *not* work. For each route, test one request without a login, one
from the wrong user, and one with invalid data:

```php after
$client->get('/me')->assertStatus(401);
$client->json('POST', '/greet', ['name' => ['not', 'a', 'text']])->assertStatus(422);
```

## A database

Give tests one of their own. SQLite in memory is quick, if your queries work there:

```php skip
$pool = new Pool(function () {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
    return $pdo;
}, size: 1);
$client->app->override(PDO::class, $pool->lease(...));
```

## Forms, files and cookies

```php skip
$client->post('/login', ['name' => 'ann', 'password' => 'secret']);
$client->upload('/avatar', ['avatar' => __DIR__ . '/cat.png']);
$client->get('/', ['Cookie' => 'theme=dark']);
```

[WebSockets](websockets.md#testing) work as well.

## What it does not show

The client handles one request at a time. Whether code is safe when many run at once only shows under
load on a real server.
