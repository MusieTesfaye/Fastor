<?php

/** App under test, started by run.php. */

require __DIR__ . '/../../vendor/autoload.php';

use Fastor\App;
use Fastor\Attributes\Auth;
use Fastor\Auth\Bearer;
use Fastor\BackgroundTasks;
use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Http\UploadedFile;
use Fastor\Runtime\Pool;
use Fastor\WebSocket\Broadcast;
use Fastor\WebSocket\Connection;
use Fastor\WebSocket\Frame;

$app = new App(workers: 2, maxMemory: (int) env('TEST_MAX_MEMORY', 256), idleTimeout: 2, logger: new Fastor\Logging\Logger());

class Note
{
    public function __construct(public string $text, public int $n = 1) {}
}

class Leak
{
    public static array $data = [];
}

/** Counts how many requests use one connection at the same time. */
class Fake
{
    public int $users = 0;
}

$app->provide('auth', new Bearer());
$pool = new Pool(fn() => new Fake(), size: 3);
$app->provide(Fake::class, $pool->lease(...));
$app->onStartup(function () { usleep(50_000); $GLOBALS['started'] = true; });

$app->get('/who', function (#[Auth] string $token, Response $response) {
    $response->header('X-Before', $token);
    usleep(random_int(1000, 20_000)); // Let other requests run in between.
    return ['token' => $token, 'helper' => request()->header('authorization'), 'started' => $GLOBALS['started'] ?? false];
});
$app->post('/notes', fn(Note $note) => $note);
$app->get('/pool', function (Fake $connection) {
    $users = ++$connection->users;
    usleep(5000);
    $connection->users--;
    return ['users' => $users];
});
$app->get('/task', function (BackgroundTasks $tasks) {
    $tasks->add(function () { usleep(200_000); file_put_contents(env('TEST_FILE'), 'done'); });
    return 1;
});
$app->get('/stream', function () {
    for ($i = 0; $i < 3; $i++) {
        yield "chunk$i\n";
        usleep(1000);
    }
});
$app->get('/endless', function () {
    try {
        while (true) {
            yield str_repeat('x', 1000);
            usleep(1000);
        }
    } finally {
        file_put_contents(env('TEST_FILE'), 'stopped');
    }
});
$app->get('/file', fn(Response $response) => $response->file(__FILE__, 'text/plain'));
$app->get('/cookie', fn(Response $response) => $response->cookie('a', 'b', path: '/')->json(1));
$app->get('/leak', function (int $wait = 0) {
    Leak::$data[] = str_repeat('x', 100_000);
    usleep($wait * 1000); // Still running when another request has its worker replaced.
    return ['pid' => getmypid()];
});
$app->onShutdown(function () { file_put_contents(env('TEST_FILE'), "shutdown\n", FILE_APPEND); });
$app->get('/memory', fn() => ['pid' => getmypid(), 'bytes' => memory_get_usage()]);

$app->get('/slow', function () { usleep(3_500_000); return 'slow'; });
$app->get('/cut', function () { yield 'a'; usleep(1000); throw new Exception('x'); });
$app->get('/events', fn(Response $response) => $response->events((function () {
    foreach ([1, 2] as $n) {
        yield new Fastor\Http\Event(['n' => $n], id: (string) $n);
        usleep(1000);
    }
})()));
$app->static('/static', __DIR__);
$app->post('/fields', fn(#[Fastor\Attributes\Body] string $a, #[Fastor\Attributes\Body] int $b) => [$a, $b]);
$app->post('/upload', fn(UploadedFile $file, Request $request) => [
    'name' => $file->name, 'size' => $file->size, 'hash' => md5($file->contents()), 'many' => count($request->uploads('many')),
]);
$app->post('/raw', fn(Request $request) => count($request->json()));

/** Slow to create, and must exist once per worker. */
class Slow
{
    public static int $created = 0;
}
$app->singleton(Slow::class, function () { usleep(50_000); Slow::$created++; return new Slow(); });
$app->get('/singleton', fn(Slow $slow) => ['pid' => getmypid(), 'created' => Slow::$created]);

$login = function (Request $request, callable $next) {
    $user = $request->query('user') ?? throw new HttpException(401, 'Who are you?');
    $request->setAttribute('user', $user);
    return $next($request);
};
$app->websocket(
    '/rooms/{room}',
    function (Frame $frame, string $room, Request $request, Connection $connection, Broadcast $broadcast) {
        $text = $frame->data();
        if ($text === 'crash') {
            throw new Exception('secret detail');
        }
        if (str_starts_with($text, 'wait')) {
            usleep(random_int(1000, 20_000));
            return $text;
        }
        if ($text === 'all') {
            $broadcast->room($room)->emit('said', $connection->state['user']);
            return null;
        }
        return ['room' => $room, 'text' => $text, 'user' => $request->getAttribute('user')];
    },
    onOpen: function (Request $request, Connection $connection, string $room) {
        $connection->join($room);
        usleep(100_000);
        if ($room === 'closed') {
            $connection->close();
        }
        $connection->state['user'] = $request->getAttribute('user');
        return 'welcome';
    },
    onClose: function (Connection $connection, Broadcast $broadcast, string $room) {
        $broadcast->room($room)->emit('left', $connection->state['user']);
    },
    middleware: [$login],
);
$app->websocket('/feed', function ($frame, Broadcast $broadcast) {
    $broadcast->emit('said', $frame->data);
});

$app->run();
