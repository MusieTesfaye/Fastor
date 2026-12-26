# Response models

A handler often has more data than the client should see. A response model is a class that describes
what goes out. Fastor converts the result, and only the properties of that class leave the server.

```php
class User
{
    public int $id = 7;
    public string $email = 'ann@example.com';
    public string $passwordHash = '$2y$10$secret';
}

class UserOut
{
    public int $id;
    public string $email;
}

$app->get('/me', fn() => new User(), response: UserOut::class);
```

```http
GET /me

200
{"id": 7, "email": "ann@example.com"}
```

The password hash is not sent, even if someone later adds fields to `User`. That is the main reason to
have response models.

## Arrays work too

Rows of a database are arrays. They are filtered in the same way.

```php
$app->get('/rows/1', fn() => ['id' => 1, 'email' => 'bob@example.com', 'secret' => 'x'], response: UserOut::class);
```

```http
GET /rows/1

200
{"id": 1, "email": "bob@example.com"}
```

## Lists

```php
$app->get('/users', fn() => [new User(), new User()], response: 'list<UserOut>');
```

```http
GET /users

200
[{"id": 7, "email": "ann@example.com"}, {"id": 7, "email": "ann@example.com"}]
```

Write the whole name in the text when the class has a namespace: `'list<App\UserOut>'`.

## Input and output differ

Use one class for what clients send, and one for what they get:

```php
class NewUser
{
    public function __construct(public string $email, public string $password) {}
}

$app->post('/users', fn(NewUser $user) => ['id' => 8, 'email' => $user->email, 'password' => $user->password],
    response: UserOut::class, status: 201);
```

```http
POST /users
Content-Type: application/json

{"email": "eve@example.com", "password": "wonderland"}

201
{"id": 8, "email": "eve@example.com"}
```

## When the data does not fit

If a required property is missing in the result, that is a mistake of the server and not of the client.
The answer is a 500, and the log says which property. Tests find this quickly.

## Next to the handler

For controllers, the attribute keeps it with the method:

```php
use Fastor\Attributes\Response;

class Profile
{
    #[Response(UserOut::class)]
    public function show(): User
    {
        return new User();
    }
}

$app->get('/profile', [Profile::class, 'show']);
```

```http
GET /profile

200
{"id": 7, "email": "ann@example.com"}
```

A return type alone, `: User` here, only goes into the documentation. It does not filter anything.
