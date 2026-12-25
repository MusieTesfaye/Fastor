# Databases

Fastor does not come with a database layer. Use PDO, or the library you like. There is one rule.

**Many requests run at the same time in one process, and they must not share a connection.** Two
requests in one transaction would commit each other's work. A `Pool` lends every request its own
connection, and takes it back afterwards.

```php
use Fastor\Runtime\Pool;

$pool = new Pool(function () {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
    $pdo->exec("INSERT INTO users (name) VALUES ('Ann'), ('Bob')");
    return $pdo;
}, size: 16);

$app->provide(PDO::class, $pool->lease(...));
```

Handlers and services take a `PDO` like any other dependency:

```php
class Users
{
    public function __construct(private PDO $db) {}

    public function find(int $id): ?array
    {
        $query = $this->db->prepare('SELECT id, name FROM users WHERE id = ?');
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$app->get('/users/{id}', fn(int $id, Users $users) => $users->find($id) ?? abort(404, 'No such user'));
```

```http
GET /users/1

200
{"id": 1, "name": "Ann"}
```

```http
GET /users/9

404
{"error": "No such user", "code": 404}
```

While one request waits for the database, the worker continues with others. You write ordinary PHP for
that, without `async` or `await`.

## Choose a size

`size` is per worker. With 8 workers and 16 connections each, the database sees up to 128. A request
that gets no connection within 3 seconds is answered with 503.

A connection that has been idle or was part of a failed request is checked before its next use, and
replaced when it is broken. PDO is checked with `SELECT 1`. For other connections, pass a check:

```php skip
$pool = new Pool(
    fn() => connect_to_redis(),
    check: fn(Redis $redis) => (bool) $redis->ping(),
);
```

## Transactions

```php
class Transaction
{
    public function __construct(public PDO $db) {}
}

$app->provide(Transaction::class, function (PDO $db) {
    $db->beginTransaction();
    try {
        yield new Transaction($db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
});

$app->post('/users', function (#[Fastor\Attributes\Body] string $name, Transaction $transaction) {
    $transaction->db->prepare('INSERT INTO users (name) VALUES (?)')->execute([$name]);
    return ['id' => (int) $transaction->db->lastInsertId()];
}, status: 201);
```

```http
POST /users
Content-Type: application/json

{"name": "Eve"}

201
{"id": 3}
```

The commit happens before the response is sent. If it fails, the client gets an error and not a false
"created".

## Outside of a request

Connections are returned when the request ends, so [background tasks](background-tasks.md) and startup
code borrow their own:

```php
$app->get('/count', fn() => $pool->use(fn(PDO $db) => (int) $db->query('SELECT count(*) FROM users')->fetchColumn()));
```
