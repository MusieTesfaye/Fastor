# A login, step by step

This page builds a complete login: sign up, log in, use the API, log out. It needs nothing but PHP.
[Security](security.md) explains the parts one by one.

## How it works

1. The client sends a name and a password once, and gets a random **token**.
2. It sends the token with every request, in the header `Authorization: Bearer ...`.
3. The server looks the token up and knows the user.

## The users

Real ones are in a [database](database.md). An array is enough to see how it fits together. It is a
singleton here, so it only works with one worker.

```php
class User
{
    public function __construct(public string $name, public string $passwordHash, public bool $admin = false) {}
}

class UserOut
{
    public string $name;
    public bool $admin;
}

class Accounts
{
    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, array{user: string, until: int}> */
    private array $sessions = [];

    public function create(string $name, string $password): User
    {
        isset($this->users[$name]) && abort(409, 'This name is taken');

        return $this->users[$name] = new User($name, password_hash($password, PASSWORD_DEFAULT));
    }

    /** Returns a token, or null if the name or the password is wrong. */
    public function login(string $name, string $password): ?string
    {
        // Also hash for unknown names. Otherwise the time would tell which names exist.
        $hash = $this->users[$name]->passwordHash ?? '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || !isset($this->users[$name])) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        // Only a hash is stored, so that a leaked database contains no usable tokens.
        $this->sessions[hash('sha256', $token)] = ['user' => $name, 'until' => time() + 3600];

        return $token;
    }

    public function byToken(string $token): ?User
    {
        $session = $this->sessions[hash('sha256', $token)] ?? null;

        return $session !== null && $session['until'] > time() ? $this->users[$session['user']] : null;
    }

    public function logout(string $token): void
    {
        unset($this->sessions[hash('sha256', $token)]);
    }
}

$app->singleton(Accounts::class);
```

## Sign up

```php
use Fastor\Validation\Attributes\Min;

class NewUser
{
    public function __construct(
        #[Min(3)] public string $name,
        #[Min(10)] public string $password,
    ) {}
}

$app->post('/users', fn(NewUser $new, Accounts $accounts) => $accounts->create($new->name, $new->password),
    response: UserOut::class, status: 201);
```

```http
POST /users
Content-Type: application/json

{"name": "alice", "password": "down the rabbit hole"}

201
{"name": "alice", "admin": false}
```

The response model keeps the hash of the password on the server.

## Log in

`PasswordForm` is the form that OAuth2 defines for this, with `username` and `password`. Using it means
that `/docs` and other tools can log in.

```php
use Fastor\Auth\OAuth2;
use Fastor\Auth\PasswordForm;

$app->provide('auth', OAuth2::password(tokenUrl: '/token'));

$app->post('/token', function (PasswordForm $form, Accounts $accounts) {
    $token = $accounts->login($form->username, $form->password) ?? abort(401, 'Wrong name or password');

    return ['access_token' => $token, 'token_type' => 'bearer', 'expires_in' => 3600];
});
```

```http
POST /token
Content-Type: application/x-www-form-urlencoded

username=alice&password=guess

401
{"error": "Wrong name or password", "code": 401}
```

The message does not say which of the two is wrong. That would help someone who tries names.

## The current user

One function turns the token into a user. Every route that needs one depends on it.

```php
use Fastor\Attributes\Auth;
use Fastor\Depends\Depends;

function current_user(#[Auth] string $token, Accounts $accounts): User
{
    return $accounts->byToken($token) ?? abort(401, 'Please log in');
}

$app->get('/me', fn(#[Depends(current_user(...))] User $user) => $user, response: UserOut::class);
$app->post('/logout', fn(#[Auth] string $token, Accounts $accounts) => $accounts->logout($token), status: 204);
```

```http
GET /me
Authorization: Bearer made-up

401
{"error": "Please log in", "code": 401}
```

And all of it together, as a [test](testing.md):

```php after
$token = $client->post('/token', ['username' => 'alice', 'password' => 'down the rabbit hole'])
    ->assertStatus(200)->json()['access_token'];
$headers = ['Authorization' => "Bearer $token"];

$client->get('/me', $headers)->assertStatus(200)->assertJson(['name' => 'alice', 'admin' => false]);
$client->post('/logout', [], $headers)->assertStatus(204);
$client->get('/me', $headers)->assertStatus(401);
```

## Only for admins

A second function builds on the first:

```php
function admin(#[Depends(current_user(...))] User $user): User
{
    return $user->admin ? $user : abort(403, 'Only for admins');
}

$app->get('/admin/users', fn() => ['alice'], dependencies: [admin(...)]);
```

401 means "I don't know you", 403 means "I know you, and you may not".

## Tokens without a database

A JWT contains the name of the user and a signature, so the server does not have to look it up. The price:
it stays valid until it expires, even after a logout. Prefer the tokens above, unless many separate
services check them.

```bash
composer require firebase/php-jwt
```

```php skip
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

$key = env('JWT_KEY'); // At least 32 random bytes, and not in the code.

$token = JWT::encode(['sub' => $user->name, 'exp' => time() + 900], $key, 'HS256');

function current_user(#[Auth] string $token, Users $users): User
{
    try {
        $claims = JWT::decode($token, new Key(env('JWT_KEY'), 'HS256'));
    } catch (Throwable) {
        abort(401, 'Please log in');
    }
    return $users->byName($claims->sub) ?? abort(401, 'Please log in');
}
```

## Before this is real

- Use HTTPS. A token that travels in the open can be copied.
- Limit how often someone can try. See the [recipe](recipe-rate-limit.md).
- For a website, keep the token in a cookie with `HttpOnly` and not in `localStorage`. See
  [Security](security.md#cookies-for-websites).
