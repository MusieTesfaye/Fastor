<?php

declare(strict_types=1);

namespace Fastor\Testing;

use Fastor\App;
use Fastor\Http\Request;
use Fastor\Http\Response;

/**
 * Sends requests to an app without a server or extension, from any test framework:
 *
 *     $client = TestClient::load(__DIR__ . '/../main.php');
 *     $client->app->override(current_user(...), fn() => new User('ann'));
 *     $client->json('POST', '/items', ['name' => 'pen'])->assertStatus(201);
 */
final class TestClient
{
    private ?FakeServer $server = null;
    private ?\Fastor\WebSocket\Hub $hub = null;
    /** @var array<int, TestWebSocket> */
    private array $sockets = [];

    /** Runs the startup callbacks. Call close() to run the shutdown callbacks. */
    public function __construct(public readonly App $app)
    {
        $app->startup();
    }

    /** Load the file that creates the app. Its run() does nothing here. */
    public static function load(string $file): self
    {
        return new self(App::load($file));
    }

    public function close(): void
    {
        $this->app->shutdown();
    }

    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->request('GET', $uri, headers: $headers);
    }

    /** Send a form. */
    public function post(string $uri, array $form = [], array $headers = []): TestResponse
    {
        return $this->request('POST', $uri, $form, headers: $headers);
    }

    public function json(string $method, string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->request(
            $method,
            $uri,
            body: json_encode($data, JSON_THROW_ON_ERROR),
            headers: $headers + ['Content-Type' => 'application/json']
        );
    }

    /**
     * Send a form with files. They are copied, so the app can move them.
     *
     * @param array<string, string|list<string>> $files Field => path, or several paths.
     */
    public function upload(string $uri, array $files, array $form = [], array $headers = [], string $method = 'POST'): TestResponse
    {
        $copies = [];
        $copy = static function (string $path) use (&$copies): array {
            if (!is_file($path)) {
                throw new \InvalidArgumentException("$path is not a file");
            }
            $copies[] = $temporary = (string) tempnam(sys_get_temp_dir(), 'fastor');
            copy($path, $temporary);

            return [
                'name' => basename($path),
                'type' => 'application/octet-stream',
                'tmp_name' => $temporary,
                'error' => UPLOAD_ERR_OK,
                'size' => (int) filesize($path),
            ];
        };
        try {
            return $this->request(
                $method,
                $uri,
                $form,
                headers: $headers + ['Content-Type' => 'multipart/form-data; boundary=test'],
                files: array_map(static fn(string|array $path) => is_array($path) ? array_map($copy, $path) : $copy($path), $files),
            );
        } finally {
            array_map(static fn(string $path) => is_file($path) && unlink($path), $copies);
        }
    }

    /**
     * Connect to a WebSocket route. Several clients can be connected, and get broadcasts:
     *
     *     $ws = $client->websocket('/rooms/red');
     *     $ws->send('hello')->receive();
     */
    public function websocket(string $uri, array $headers = []): TestWebSocket
    {
        $this->app->boot();
        $this->server ??= new FakeServer();
        $this->hub ??= $this->app->connectHub($this->server);

        $fd = $this->server->connect();
        $request = new RawRequest('GET', $uri, array_change_key_case($headers, CASE_LOWER) + [
            'host' => 'localhost',
            'sec-websocket-key' => base64_encode(random_bytes(16)),
        ]);
        $request->fd = $fd;
        $raw = new RawResponse();
        $raw->onEnd = fn() => $raw->status === 101 && $this->server->open($fd);
        $response = $this->hub->handshake($request, $raw);

        $socket = new TestWebSocket(new TestResponse($response), $this->hub, $this->server, $fd, $this->settle(...));
        if ($socket->isConnected()) {
            $this->sockets[$fd] = $socket;
        }
        $this->settle();

        return $socket;
    }

    /** The server closes connections after the handler that asked for it, and so does this. */
    private function settle(): void
    {
        while (($leaving = $this->server->takeLeaving()) !== []) {
            foreach ($leaving as $fd => $code) {
                if (isset($this->sockets[$fd])) {
                    $this->sockets[$fd]->closed($code);
                    unset($this->sockets[$fd]);
                }
                $this->server->forget($fd);
                $this->hub->close($fd);
            }
        }
    }

    /** @param array<string, array> $files In the shape of Request::files(). */
    public function request(string $method, string $uri, ?array $form = null, string $body = '', array $headers = [], array $files = []): TestResponse
    {
        $this->app->boot(); // Mistakes in the app are exceptions here, not a response with status 500.
        $response = new Response(new RawResponse());
        $this->app->handle(
            new Request(new RawRequest($method, $uri, array_change_key_case($headers, CASE_LOWER), $form, $body, $files)),
            $response
        );

        return new TestResponse($response);
    }
}
