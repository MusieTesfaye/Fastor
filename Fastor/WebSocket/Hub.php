<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Kernel;
use Fastor\Routing\Endpoint;
use Fastor\Runtime\Engine;

/**
 * The WebSocket clients of one worker.
 *
 * A client is accepted during the handshake, while it is still an ordinary
 * HTTP request: middleware, the origin check and the open handler can refuse it
 * with an HTTP error. Only then does it appear in here. The server's own idea
 * of who is connected is not used, because a client that sends frames early
 * counts as connected there before anyone has accepted it.
 *
 * @internal
 */
final class Hub
{
    private const int OPCODE_PING = 9;
    private const int TOO_MANY_MESSAGES = 1008;
    private const int SERVICE_RESTART = 1012;
    private const int MAX_QUEUED_MESSAGES = 100;

    /** @var array<int, Client> */
    private array $clients = [];
    /** @var array<int, true> Clients that are not accepted yet. */
    private array $handshakes = [];
    /** @var array<string, array<int, true>> */
    private array $rooms = [];

    public function __construct(
        private readonly Kernel $kernel,
        private readonly object $server,
        private readonly int $maxQueuedBytes,
    ) {}

    public function handshake(object $raw, object $rawResponse): Response
    {
        $fd = $raw->fd;
        $response = new Response($rawResponse);
        $key = $raw->header['sec-websocket-key'] ?? '';
        if (strlen((string) base64_decode($key, true)) !== 16) {
            $response->status(400)->send();
            return $response;
        }

        $request = new Request($raw);
        $connection = $request->scope->connection = new Connection($this, $this->server, $fd);
        $request->scope->handshake = new Handshake($this, $request, $key);
        $this->handshakes[$fd] = true;
        try {
            $this->kernel->handle($request, $response);
        } finally {
            unset($this->handshakes[$fd]);
            if (!isset($this->clients[$fd])) {
                $connection->detach();
            }
        }

        return $response;
    }

    public function add(Client $client): void
    {
        $fd = $client->connection->fd;
        if (isset($this->handshakes[$fd])) { // Otherwise it left in the meantime.
            unset($this->handshakes[$fd]);
            $this->clients[$fd] = $client;
        }
    }

    public function opened(Client $client): void
    {
        if (isset($this->clients[$client->connection->fd])) {
            $client->connection->open();
            // On its own, because the handshake is a request that has yet to finish.
            Engine::go(fn() => $this->work($client));
        }
    }

    public function message(object $frame): void
    {
        $client = $this->clients[$frame->fd] ?? null;
        if ($client === null) {
            // Either a client that does not wait to be accepted, or one that
            // was connected to the process that this worker replaced.
            if (isset($this->handshakes[$frame->fd])) {
                unset($this->handshakes[$frame->fd]);
                $this->server->close($frame->fd);
            } elseif ($this->server->isEstablished($frame->fd)) {
                $this->server->disconnect($frame->fd, self::SERVICE_RESTART, 'Service Restart');
            }
            return;
        }

        if ($client->gone) {
            return;
        }
        $client->queue[] = $frame;
        $client->queuedBytes += strlen($frame->data);
        if (count($client->queue) > self::MAX_QUEUED_MESSAGES || $client->queuedBytes > $this->maxQueuedBytes) {
            $client->queue = [];
            $client->gone = true;
            $client->connection->close(self::TOO_MANY_MESSAGES, 'Too many messages');
            return;
        }
        if (!$client->busy) {
            $this->work($client);
        }
    }

    public function close(int $fd): void
    {
        unset($this->handshakes[$fd]);
        $client = $this->clients[$fd] ?? null;
        if ($client === null) {
            return;
        }
        unset($this->clients[$fd]);
        $client->gone = true;
        $client->queue = [];
        $client->connection->detach();
        if ($client->route->close !== null) {
            $this->call($client, $client->route->close);
        }
    }

    public function join(int $fd, string $room): void
    {
        $this->rooms[$room][$fd] = true;
    }

    public function leave(int $fd, string $room): void
    {
        unset($this->rooms[$room][$fd]);
        if (($this->rooms[$room] ?? null) === []) {
            unset($this->rooms[$room]);
        }
    }

    /**
     * Deliver to the clients of this worker, and have the other workers do the same.
     *
     * @param list<int>|null $only
     * @param list<int> $except
     */
    public function broadcast(string $payload, ?string $room, ?array $only = null, array $except = []): void
    {
        $message = serialize([$payload, $room, $only, $except]);
        for ($worker = 0; $worker < $this->server->setting['worker_num']; $worker++) {
            if ($worker !== $this->server->worker_id) {
                $this->server->sendMessage($message, $worker);
            }
        }
        $this->deliver($payload, $room, $only, $except);
    }

    /** A broadcast from another worker. */
    public function relay(string $message): void
    {
        $this->deliver(...unserialize($message, ['allowed_classes' => false]));
    }

    /** Clients answer a ping, so the idle timeout only closes those that are gone. */
    public function ping(): void
    {
        foreach (array_keys($this->clients) as $fd) {
            if ($this->server->isEstablished($fd)) {
                $this->server->push($fd, '', self::OPCODE_PING);
            }
        }
    }

    public function closeAll(): void
    {
        foreach ($this->clients as $client) {
            $client->connection->close(self::SERVICE_RESTART, 'Service Restart');
        }
        $this->clients = [];
        $this->rooms = [];
    }

    private function deliver(string $payload, ?string $room, ?array $only, array $except): void
    {
        $members = $room === null ? $this->clients : $this->rooms[$room] ?? [];
        if ($only !== null) {
            $members = array_intersect_key($members, array_flip($only));
        }
        foreach (array_diff_key($members, array_flip($except)) as $fd => $_) {
            // Members of a room that are not accepted yet are not in $clients.
            if (isset($this->clients[$fd]) && $this->server->isEstablished($fd)) {
                $this->server->push($fd, $payload);
            }
        }
    }

    /** Handle the messages of a client one after another, in the order it sent them. */
    private function work(Client $client): void
    {
        $client->busy = true;
        try {
            while (!$client->gone && ($frame = array_shift($client->queue)) !== null) {
                $client->queuedBytes -= strlen($frame->data);
                if ($client->route->message !== null) {
                    $this->call($client, $client->route->message, new Frame($frame));
                }
            }
        } finally {
            $client->busy = false;
        }
    }

    private function call(Client $client, Endpoint $endpoint, ?Frame $frame = null): void
    {
        // Each message gets its own scope: dependencies must not outlive it.
        $request = new Request($client->raw);
        $request->attributes = $client->attributes;
        $request->scope->pathParams = $client->pathParams;
        $request->scope->connection = $client->connection;
        $request->scope->frame = $frame;

        $this->kernel->handleMessage($request, $endpoint);
    }
}
