# Background tasks

Do slow things after the response was sent, so nobody waits for them.

```php
use Fastor\Attributes\Body;
use Fastor\BackgroundTasks;

function send_welcome(string $email): void
{
    // Talks to the mail server.
}

$app->post('/signup', function (#[Body] string $email, BackgroundTasks $tasks) {
    $tasks->add(send_welcome(...), $email);
    return ['ok' => true];
});
```

```http
POST /signup
Content-Type: application/json

{"email": "ann@example.com"}

200
{"ok": true}
```

Tasks run one after another. When the request fails, they are dropped: nobody gets a welcome for an
account that was not created. An exception in a task is logged, and the next task runs.

## Connections

Dependencies with `yield`, such as a pooled connection, are returned before the tasks run. Borrow one in
the task: `$pool->use(fn(PDO $db) => ...)`.

## When it has to happen

Tasks live in the memory of the worker. If the server crashes or the machine restarts, they are gone.
For payments and the like, use a queue that keeps them.
