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
