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

## Create, read, update, delete

A whole resource, on top of the same pool:

```php
class NewNote
{
    public function __construct(#[Fastor\Validation\Attributes\Max(200)] public string $text) {}
}

class Note
{
    public int $id;
    public string $text;
}

class Notes
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY, text TEXT)'); // Yours is in a migration.
    }

    public function all(int $limit, int $after): array
    {
        $query = $this->db->prepare('SELECT * FROM notes WHERE id > ? ORDER BY id LIMIT ?');
        $query->execute([$after, $limit]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id): array
    {
        $query = $this->db->prepare('SELECT * FROM notes WHERE id = ?');
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: abort(404, 'No such note');
    }

    public function create(string $text): array
    {
        $this->db->prepare('INSERT INTO notes (text) VALUES (?)')->execute([$text]);
        return $this->find((int) $this->db->lastInsertId());
    }

    public function update(int $id, string $text): array
    {
        $this->db->prepare('UPDATE notes SET text = ? WHERE id = ?')->execute([$text, $id]);
        return $this->find($id);
    }

    public function delete(int $id): void
    {
        $this->find($id);
        $this->db->prepare('DELETE FROM notes WHERE id = ?')->execute([$id]);
    }
}

use Fastor\Router;

$notes = new Router(prefix: '/notes', tags: ['notes']);
$notes->get('/', fn(Notes $notes, int $limit = 20, int $after = 0) => $notes->all($limit, $after), response: 'list<Note>');
$notes->post('/', fn(NewNote $note, Notes $notes) => $notes->create($note->text), response: Note::class, status: 201);
$notes->get('/{id}', fn(int $id, Notes $notes) => $notes->find($id), response: Note::class);
$notes->put('/{id}', fn(int $id, NewNote $note, Notes $notes) => $notes->update($id, $note->text), response: Note::class);
$notes->delete('/{id}', fn(int $id, Notes $notes) => $notes->delete($id), status: 204);
$app->include($notes);
```

```http
POST /notes
Content-Type: application/json

{"text": "Buy ink"}

201
{"id": 1, "text": "Buy ink"}
```

```http
PUT /notes/1
Content-Type: application/json

{"text": "Buy blue ink"}

200
{"id": 1, "text": "Buy blue ink"}
```

```http
GET /notes

200
[{"id": 1, "text": "Buy blue ink"}]
```

```http
DELETE /notes/1

204
```

```http
GET /notes/1

404
{"error": "No such note", "code": 404}
```

!!! warning
    Always pass values with `?` and `execute()`. A value that is put into the text of a query lets
    clients run their own SQL.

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

## Migrations

Don't create tables when the server starts: every worker would try at the same time. Run migrations before
you start the new version, with a tool such as Phinx or Doctrine Migrations.

## Doctrine and Eloquent

- **Doctrine DBAL and ORM** work with a pool of connections or entity managers. Clear the entity manager
  before it goes back: `reset: fn($em) => $em->clear()`.
- **Eloquent** keeps its connection in a static property that all requests share, so requests that run at
  the same time would use one connection. Prefer a query builder that takes the connection as an argument.
