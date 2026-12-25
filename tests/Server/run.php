<?php

/**
 * Tests against a running server. Needs ext-openswoole or ext-swoole:
 *
 *     php tests/Server/run.php                     everything
 *     php tests/Server/run.php features            one part: features, memory, recycling or reload
 *
 * Parts can run at the same time, each with its own FASTOR_TEST_PORT.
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

function webSocket(string $path, array $headers = []): object
{
    $class = Engine::name('Coroutine\Http\Client');
    $client = new $class('127.0.0.1', PORT);
    $client->set(['timeout' => 1]);
    $client->setHeaders($headers);
    $client->upgrade($path);
    return $client;
}

/** Everything that arrives until nothing does for a moment. */
function received(object $client, float $wait = 0.3, bool $left = false): array
{
    $messages = [];
    $until = microtime(true) + $wait;
    // Swoole returns pings here, OpenSwoole does not. They do not count.
    while ($client->connected && ($rest = $until - microtime(true)) > 0 && is_object($frame = $client->recv($rest))) {
        if ($frame->opcode === 1 && ($left || !str_contains($frame->data, '"left"'))) {
            $messages[] = $frame->data;
            $until = microtime(true) + $wait;
        }
    }
    return $messages;
}

/** Connect and only answer pings, as browsers do. The clients of the engines differ in that. */
function listensFor(float $seconds): bool
{
    $socket = stream_socket_client('tcp://127.0.0.1:' . PORT);
    fwrite($socket, "GET /feed HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
    stream_set_timeout($socket, 0, 200_000);
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until && !feof($socket)) {
        if (str_contains((string) fread($socket, 1000), "\x89\x00")) {
            fwrite($socket, "\x8a\x80\x01\x02\x03\x04");
        }
    }
    return !feof($socket);
}

function start(array $env): mixed
{
    $command = [PHP_BINARY];
    // Extensions given with -d are not inherited by child processes.
    if ($extension = getenv('FASTOR_TEST_EXTENSION')) {
        array_push($command, '-d', "extension=$extension");
    }
    $process = proc_open([...$command, __DIR__ . '/main.php'], [1 => ['file', LOG, 'a'], 2 => ['file', LOG, 'a']], $pipes, null, $env + getenv());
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
    $started = microtime(true);
    proc_terminate($process);
    proc_close($process);
    // "docker stop" kills after 10 seconds. An idle server has nothing to wait for.
    check('the server stops quickly', ($took = microtime(true) - $started) < 4, $took);
    // The server replaces a worker that crashed, so clients may not notice.
    preg_match_all('/^PHP Fatal error.*|abnormal exit.*/m', (string) file_get_contents(LOG), $crashes);
    check('no worker crashed', $crashes[0] === [], array_slice(array_unique($crashes[0]), 0, 3));
}

function inCoroutine(callable $callback): void
{
    Engine::enableHooks(); // So that waiting in one coroutine does not stop the others.
    Engine::name('Coroutine')::create(function () use ($callback) {
        try {
            $callback();
        } catch (Throwable $e) {
            check('no exception', false, (string) $e);
        }
    });
    Engine::name('Event')::wait();
}

const PARTS = ['features', 'memory', 'recycling', 'reload'];
$parts = array_slice($argv, 1) ?: PARTS;
if (($unknown = array_diff($parts, PARTS)) !== []) {
    fwrite(STDERR, 'Unknown part: ' . implode(', ', $unknown) . "\n");
    exit(1);
}
define('LOG', getenv('FASTOR_TEST_LOG') ?: tempnam(sys_get_temp_dir(), 'fastor-log'));
file_put_contents(LOG, '');
$file = tempnam(sys_get_temp_dir(), 'fastor');
$env = ['PORT' => (string) PORT, 'FASTOR_HOST' => '127.0.0.1', 'TEST_FILE' => $file];
echo 'PHP ' . PHP_VERSION . ', ' . Engine::namespace() . "\n";

if (in_array('features', $parts, true)) {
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

    $part = fn(string $field, string $content) => "--xyz\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"$field.bin\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n$content\r\n";
    $multipart = ['Content-Type' => 'multipart/form-data; boundary=xyz'];
    $client = client('POST', '/upload', $multipart, $part('file', "a\0b") . $part('many[]', '1') . $part('many[]', '2') . "--xyz--\r\n");
    check('file upload', json_decode($client->body, true) === ['name' => 'file.bin', 'size' => 3, 'hash' => md5("a\0b"), 'many' => 2], $client->body);
    $client = client('POST', '/upload', $multipart, $part('other', 'x') . "--xyz--\r\n");
    check('missing file', $client->statusCode === 422, [$client->statusCode, $client->body]);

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
    $client = client('GET', '/events');
    check('server-sent events', $client->body === "id: 1\ndata: {\"n\":1}\n\nid: 2\ndata: {\"n\":2}\n\n" && $client->headers['content-type'] === 'text/event-stream', $client->body);
    $client = client('GET', '/static/style.css');
    $again = client('GET', '/static/style.css', ['If-None-Match' => $client->headers['etag'] ?? '']);
    check('static files', [$client->body, $client->headers['content-type'], $again->statusCode, $again->body]
        === [file_get_contents(__DIR__ . '/style.css'), 'text/css', 304, ''], [$client->body, $client->headers, $again->statusCode, $again->body]);
    check('but no source code', client('GET', '/static/main.php')->statusCode === 404);
    $json = client('POST', '/fields', ['Content-Type' => 'application/json'], '{"a":"x","b":2}')->body;
    $form = client('POST', '/fields', ['Content-Type' => 'application/x-www-form-urlencoded'], 'a=x&b=2')->body;
    check('single fields of a body', [$json, $form] === ['["x",2]', '["x",2]'], [$json, $form]);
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
    $ws->push('first');
    check('WebSocket path, query and middleware attributes', ($got = received($ws)) === ['welcome', '{"room":"red","text":"first","user":"ann"}'], $got);

    $refused = [
        401 => webSocket('/rooms/red'),
        403 => webSocket('/rooms/closed?user=eve'),
        404 => webSocket('/nowhere'),
    ];
    check('a refused WebSocket never connects', array_map(fn($c) => $c->statusCode, $refused) === [401 => 401, 403 => 403, 404 => 404],
        array_map(fn($c) => $c->statusCode, $refused));
    $foreign = webSocket('/rooms/red?user=ann', ['Origin' => 'https://evil.test']);
    $same = webSocket('/rooms/red?user=ann', ['Origin' => 'http://127.0.0.1:' . PORT, 'Host' => '127.0.0.1:' . PORT]);
    check('other websites cannot connect', [$foreign->statusCode, $same->statusCode] === [403, 101], [$foreign->statusCode, $same->statusCode]);
    $same->close();

    $many = array_map(fn($i) => "wait$i", range(1, 30));
    foreach ($many as $text) {
        $ws->push($text);
    }
    check('messages are handled in order', ($got = received($ws, 0.5)) === $many, $got);
    $ws->push('crash');
    $got = received($ws);
    check('an error in a handler is reported without details', count($got) === 1 && str_contains($got[0], 'Internal Server Error') && !str_contains($got[0], 'secret'), $got);
    for ($i = 0; $i < 500; $i++) {
        @$ws->push('wait' . str_repeat('x', 100));
    }
    $handled = count(received($ws));
    check('a client that floods is disconnected', $handled < 50, $handled);

    // Someone is still waiting to be accepted while the message is sent.
    $inRed = [webSocket('/rooms/red?user=a'), webSocket('/rooms/red?user=b'), webSocket('/rooms/red?user=c'), webSocket('/rooms/red?user=d')];
    $inBlue = webSocket('/rooms/blue?user=e');
    array_map(received(...), [...$inRed, $inBlue], array_fill(0, 5, 0.1));
    $waiting = Engine::createChannel(1);
    Engine::name('Coroutine')::create(function () use ($waiting) {
        $client = webSocket('/rooms/red?user=late');
        $waiting->push(received($client));
    });
    usleep(30_000);
    $inRed[0]->push('all');
    $got = array_map(received(...), $inRed);
    check('a room reaches its members on all workers', $got === array_fill(0, 4, ['{"event":"said","data":"a"}']), $got);
    check('and nobody else', ($got = [received($inBlue), $waiting->pop(2)]) === [[], ['welcome']], $got);
    $inRed[1]->close();
    usleep(100_000);
    check('the close handler can tell the room', in_array('{"event":"left","data":"b"}', $got = received($inRed[2], left: true), true), $got);

    $listeners = [webSocket('/feed'), webSocket('/feed'), webSocket('/feed'), webSocket('/feed')];
    $listeners[0]->push('hello');
    $got = array_map(received(...), $listeners);
    check('broadcast reaches all workers', $got === array_fill(0, 4, ['{"event":"said","data":"hello"}']), $got);

    $created = array_unique(array_map(fn($b) => json_decode($b, true)['created'] ?? $b, together(40, fn() => client('GET', '/singleton')->body)));
    check('concurrent requests create a singleton once', $created === [1], $created);
    $client = client('GET', '/cut');
    check('a stream that breaks off does not look complete', $client->statusCode < 0 || $client->body !== 'a', [$client->statusCode, $client->body]);
    $client = client('POST', '/raw', ['Content-Type' => 'application/json'], '[' . str_repeat('[],', 600_000) . '[]]');
    check('JSON that would use up the memory is refused', $client->statusCode === 413, $client->statusCode);
    $client = client('POST', '/raw', ['Content-Type' => 'application/json'], str_repeat(' ', 3_000_000));
    check('a body that is too large is refused', $client->statusCode !== 200, $client->statusCode);

    // The idle timeout is 2 seconds here. A listener that answers pings stays.
    $pid = json_decode(client('GET', '/memory')->body)->pid;
    $half = stream_socket_client('tcp://127.0.0.1:' . PORT);
    fwrite($half, "GET / HT");
    stream_set_timeout($half, 5);
    [$slow, $closed, $kept] = together(3, fn($i) => match ($i) {
        0 => ['slow', client('GET', '/slow')->body],
        1 => ['half', [fread($half, 100), feof($half)]],
        2 => ['kept', listensFor(3.3)],
    });
    $results = array_column([$slow, $closed, $kept], 1, 0);
    check('a slow handler is not cut off', $results['slow'] === '"slow"', $results['slow']);
    check('half a request is', $results['half'] === ['', true], $results['half']);
    check('a quiet WebSocket client stays connected', $results['kept'] === true, $results['kept']);

});
stop($server);
}

if (in_array('memory', $parts, true)) {
$server = start($env);
inCoroutine(function () {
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
}

if (in_array('recycling', $parts, true)) {
file_put_contents($file, '');
$server = start(['TEST_MAX_MEMORY' => '40'] + $env);
inCoroutine(function () {
    $pids = [];
    $failed = 0;
    for ($i = 0; $i < 60; $i++) {
        // 47, so that the memory check, every 100 requests, does not always come after the slow ones.
        foreach (together(47, fn($n) => client('GET', $n % 5 === 0 ? '/leak?wait=150' : '/leak')) as $client) {
            $pids[json_decode((string) $client->body, true)['pid'] ?? 0] = true;
            $failed += $client->statusCode === 200 ? 0 : 1;
        }
    }
    check('a leaking worker is replaced', count($pids) > 2, count($pids));
    check('no request fails when that happens, running ones included', $failed === 0, $failed);
});
$replaced = substr_count((string) file_get_contents($file), 'shutdown');
check('a replaced worker runs the shutdown callbacks', $replaced > 0, $replaced);
stop($server);
}

if (in_array('reload', $parts, true)) {
$directory = sys_get_temp_dir() . '/fastor-reload-' . bin2hex(random_bytes(4));
mkdir($directory);
$write = fn(string $handler) => file_put_contents("$directory/main.php", '<?php require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)
    . "; \$app = new Fastor\\App(workers: 2); \$app->get('/', $handler); \$app->get('/slow', function () { usleep(9_000_000); return 1; }); \$app->run();");
$ask = fn(string $path = '/', float $timeout = 1) => @file_get_contents('http://127.0.0.1:' . PORT . $path, context: stream_context_create(['http' => ['timeout' => $timeout]]));
$answers = function (string|false $expected, float $seconds = 8) use ($ask): bool {
    $until = microtime(true) + $seconds;
    while (($got = $ask()) !== $expected && microtime(true) < $until) {
        usleep(100_000);
    }
    return $got === $expected;
};
$fastor = function (string $command) use ($directory): mixed {
    $extension = getenv('FASTOR_TEST_EXTENSION');
    return proc_open(
        [PHP_BINARY, ...($extension ? ['-d', "extension=$extension"] : []), dirname(__DIR__, 2) . '/Fastor/bin/fastor', $command, '--port', (string) PORT],
        [1 => ['file', LOG, 'a'], 2 => ['file', LOG, 'a']],
        $pipes,
        $directory
    );
};

$write("fn() => 'one'");
$process = $fastor('dev');
check('fastor dev starts', $answers('"one"'));
// A request that takes long must not keep the old server, and with it the port.
$slow = stream_socket_client('tcp://127.0.0.1:' . PORT);
fwrite($slow, "GET /slow HTTP/1.1\r\nHost: x\r\n\r\n");
usleep(200_000);
$write("fn() => 'second'");
check('a change restarts the server, even during a slow request', $answers('"second"'));
$write("fn() => 'broken' oops");
check('a mistake stops it', $answers(false));
$write("fn() => 'repaired'");
check('and correcting that starts it again', $answers('"repaired"'));
usleep(1_000_000); // Until it has seen all changes so far.
$reloads = fn() => substr_count((string) file_get_contents(LOG), 'Reloading: ');
$before = $reloads();
file_put_contents("$directory/extra.php", '<?php');
file_put_contents("$directory/note.txt", 'x');
usleep(2_500_000);
check('new files count, other types do not', $reloads() - $before === 1, $reloads() - $before);
proc_terminate($process);
proc_close($process);
check('stopping leaves nothing behind', $ask() === false);

$process = $fastor('dev');
$answers('"repaired"');
proc_terminate($process, SIGKILL);
proc_close($process);
check('nor does killing it', $answers(false));

// With the default settings, unlike the app of the other parts.
$process = $fastor('run');
check('fastor run starts', $answers('"repaired"'));
stop($process);
array_map(unlink(...), glob("$directory/*"));
rmdir($directory);
}
unlink($file);
getenv('FASTOR_TEST_LOG') || unlink(LOG);

exit(($failed ?? false) ? 1 : 0);
