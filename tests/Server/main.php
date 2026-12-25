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
use Fastor\Runtime\Pool;
use Fastor\WebSocket\Broadcast;
use Fastor\WebSocket\Connection;
use Fastor\WebSocket\Frame;

$app = new App(workers: 2, maxMemory: (int) env('TEST_MAX_MEMORY', 256));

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
$app->get('/leak', function () { Leak::$data[] = str_repeat('x', 100_000); return ['pid' => getmypid()]; });
$app->get('/memory', fn() => ['pid' => getmypid(), 'bytes' => memory_get_usage()]);

$app->websocket(
    '/rooms/{room}',
    fn(Frame $frame, string $room, Connection $connection) => ['room' => $room, 'text' => $frame->data(), 'user' => $connection->state['user']],
    onOpen: function (Request $request, Connection $connection) {
        usleep(20_000);
        $connection->state['user'] = $request->query('user') ?? throw new HttpException(401, 'Who are you?');
    },
);
$app->websocket('/feed', function ($frame, Broadcast $broadcast) {
    $broadcast->emit('said', $frame->data);
});

$app->run();
