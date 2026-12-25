<?php

/**
 * Tests against a running server. Needs ext-openswoole or ext-swoole:
 *
 *     php tests/Server/run.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fastor\Runtime\Engine;

define('PORT', (int) (getenv('FASTOR_TEST_PORT') ?: 18231));

function check(string $what, bool $ok, mixed $got = null): void
{
    echo $ok ? "  ok    $what\n" : "  FAIL  $what: " . json_encode($got) . "\n";
    $GLOBALS['failed'] = ($GLOBALS['failed'] ?? false) || !$ok;
}

function client(string $method, string $path, array $headers = [], string $body = ''): object
{
    $class = Engine::name('Coroutine\Http\Client');
    $client = new $class('127.0.0.1', PORT);
    $client->set(['timeout' => 5]);
    $client->setHeaders($headers);
    $client->setMethod($method);
    if ($body !== '') {
        $client->setData($body);
    }
    $client->execute($path);
    $client->close();
    return $client;
}

function together(int $count, callable $callback): array
{
    $channel = Engine::createChannel($count);
    for ($i = 0; $i < $count; $i++) {
        Engine::name('Coroutine')::create(fn() => $channel->push($callback($i)));
    }
    return array_map(fn() => $channel->pop(20), range(1, $count));
}

function webSocket(string $path): object
{
    $class = Engine::name('Coroutine\Http\Client');
    $client = new $class('127.0.0.1', PORT);
    $client->set(['timeout' => 3]);
    $client->upgrade($path);
    return $client;
}

/** OpenSwoole's client returns the close frame, Swoole's returns an empty string. */
function wasClosed(object $client): bool
{
    $frame = $client->recv();
    return is_object($frame) ? ($frame->code ?? null) === 1008 : $frame === '' || $client->connected === false;
}

function start(array $env): mixed
{
    $command = [PHP_BINARY];
    // Extensions given with -d are not inherited by child processes.
    if ($extension = getenv('FASTOR_TEST_EXTENSION')) {
        array_push($command, '-d', "extension=$extension");
    }
    $log = getenv('FASTOR_TEST_LOG') ?: '/dev/null';
    $process = proc_open([...$command, __DIR__ . '/main.php'], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env + getenv());
    for ($i = 0; $i < 100; $i++) {
        usleep(50_000);
        if ($socket = @fsockopen('127.0.0.1', PORT)) {
            fclose($socket);
            return $process;
        }
    }
    throw new Exception('The server did not start');
}

function stop(mixed $process): void
{
    proc_terminate($process);
    proc_close($process);
}

function inCoroutine(callable $callback): void
{
    Engine::name('Coroutine')::create(function () use ($callback) {
        try {
            $callback();
        } catch (Throwable $e) {
            check('no exception', false, (string) $e);
        }
    });
    Engine::name('Event')::wait();
}

$file = tempnam(sys_get_temp_dir(), 'fastor');
$env = ['PORT' => (string) PORT, 'FASTOR_HOST' => '127.0.0.1', 'TEST_FILE' => $file];
echo 'PHP ' . PHP_VERSION . ', ' . Engine::namespace() . "\n";

$server = start($env);
inCoroutine(function () use ($file) {
    $results = together(300, function (int $i) {
        $client = client('GET', '/who', ['Authorization' => "Bearer user$i"]);
        $body = json_decode($client->body, true);
        return $client->statusCode === 200 && $body === ['token' => "user$i", 'helper' => "Bearer user$i", 'started' => true]
            && $client->headers['x-before'] === "user$i" ? true : [$client->statusCode, $body];
    });
    $wrong = array_filter($results, fn($result) => $result !== true);
    check('300 concurrent requests each see only their own data', $wrong === [], array_slice($wrong, 0, 2));

    $client = client('POST', '/notes', ['Content-Type' => 'application/json'], '{"text":"hé","n":2}');
    check('JSON body', $client->body === '{"text":"hé","n":2}', $client->body);
    $client = client('POST', '/notes', ['Content-Type' => 'application/x-www-form-urlencoded'], 'text=a&n=3');
    check('form body', $client->body === '{"text":"a","n":3}', $client->body);
    $client = client('POST', '/notes', ['Content-Type' => 'application/json'], '{"n":"x"}');
    check('validation errors', $client->statusCode === 422 && count(json_decode($client->body, true)['details']) === 2, $client->body);

    $users = together(60, fn() => client('GET', '/pool')->body);
    check('a pooled connection is used by one request at a time', array_unique($users) === ['{"users":1}'], array_unique($users));

    $started = microtime(true);
    client('GET', '/task');
    check('a background task does not delay the response', microtime(true) - $started < 0.15 && file_get_contents($file) === '');
    usleep(400_000);
    check('a background task runs', file_get_contents($file) === 'done');

    check('stream', client('GET', '/stream')->body === "chunk0\nchunk1\nchunk2\n");
    check('file', client('GET', '/file')->body === file_get_contents(__DIR__ . '/main.php'));
    check('cookie', (client('GET', '/cookie')->cookies['a'] ?? null) === 'b');
    $client = client('HEAD', '/file');
    check('HEAD', $client->statusCode === 200 && $client->body === '', $client->statusCode);

    $class = Engine::name('Coroutine\Http\Client');
    $client = new $class('127.0.0.1', PORT);
    $client->set(['timeout' => 0.2]);
    $client->get('/endless');
    $client->close();
    usleep(300_000);
    check('a stream stops when the client leaves', file_get_contents($file) === 'stopped', file_get_contents($file));

    $ws = webSocket('/rooms/red?user=ann');
    $ws->push('first'); // Sent while the open handler is still running.
    $frame = $ws->recv();
    check('WebSocket path, query and state', ($frame->data ?? null) === '{"room":"red","text":"first","user":"ann"}', $frame->data ?? $frame);
    check('WebSocket refused by the open handler', wasClosed(webSocket('/rooms/red')));
    check('unknown WebSocket path', wasClosed(webSocket('/nowhere')));

    $listeners = [webSocket('/feed'), webSocket('/feed'), webSocket('/feed'), webSocket('/feed')];
    usleep(100_000);
    $listeners[0]->push('hello');
    $received = array_map(fn($listener) => $listener->recv()->data ?? null, $listeners);
    check('broadcast reaches all workers', array_unique($received) === ['{"event":"said","data":"hello"}'], $received);

    $memory = function (): array {
        $bytes = [];
        foreach (together(40, fn() => json_decode(client('GET', '/memory')->body, true)) as $sample) {
            $bytes[$sample['pid']] = $sample['bytes'];
        }
        ksort($bytes);
        return $bytes;
    };
    $load = function (int $rounds) {
        for ($i = 0; $i < $rounds; $i++) {
            together(100, fn($n) => match ($n % 4) {
                0 => client('GET', '/who', ['Authorization' => "Bearer $n"]),
                1 => client('POST', '/notes', ['Content-Type' => 'application/json'], '{"n":"x"}'),
                2 => client('GET', '/pool'),
                3 => client('GET', "/missing/$n"),
            });
        }
    };
    $load(20);
    $before = $memory();
    $load(80);
    $after = $memory();
    $growth = max(array_map(fn($a, $b) => $a - $b, $after, $before));
    check('memory stays flat over 8000 requests', array_keys($before) === array_keys($after) && $growth < 100_000, [$before, $after]);
});
stop($server);

$server = start(['TEST_MAX_MEMORY' => '40'] + $env);
inCoroutine(function () {
    $pids = [];
    $failed = 0;
    for ($i = 0; $i < 60; $i++) {
        foreach (together(50, fn() => client('GET', '/leak')) as $client) {
            $pids[json_decode((string) $client->body, true)['pid'] ?? 0] = true;
            $failed += $client->statusCode === 200 ? 0 : 1;
        }
    }
    check('a leaking worker is replaced', count($pids) > 2, count($pids));
    check('no request fails when that happens', $failed === 0, $failed);
});
stop($server);
unlink($file);

exit(($failed ?? false) ? 1 : 0);
