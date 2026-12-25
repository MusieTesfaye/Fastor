<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Exceptions\HttpException;
use Fastor\Exceptions\ValidationException;
use Fastor\Http\Request;
use Fastor\Logging\Logger;
use Fastor\Router;
use Fastor\Routing\Endpoint;
use Fastor\Runtime\Context;

/**
 * Tracks the WebSocket clients of one worker and calls their handlers.
 *
 * @internal
 */
final class Hub
{
    private const int POLICY_VIOLATION = 1008;
    private const int INTERNAL_ERROR = 1011;
    private const int SERVICE_RESTART = 1012;

    /** @var array<int, object{connection: Connection, raw: object, params: array, route: array, pending: ?list<object>}> */
    private array $clients = [];

    /** @param list<array{open: ?Endpoint, message: ?Endpoint, close: ?Endpoint}> $routes */
    public function __construct(
        private readonly Router $router,
        private readonly array $routes,
    ) {}

    public function open(object $server, object $raw): void
    {
        $fd = $raw->fd;
        [$index, $params] = $this->router->matchWs($raw->server['request_uri'] ?? '/');
        if ($index === null) {
            $server->disconnect($fd, self::POLICY_VIOLATION, 'Not Found');
            return;
        }

        $client = $this->clients[$fd] = (object) [
            'connection' => new Connection($server, $fd),
            'raw' => $raw,
            'params' => $params,
            'route' => $this->routes[$index],
            // Messages wait here until the open handler has accepted the client.
            'pending' => [],
        ];

        try {
            $this->call($client, 'open');
        } catch (\Throwable $e) {
            unset($this->clients[$fd]);
            $refused = $e instanceof HttpException || $e instanceof ValidationException;
            $refused || $this->log($e);
            $client->connection->close(
                $refused ? self::POLICY_VIOLATION : self::INTERNAL_ERROR,
                // The protocol limits a close frame to 125 bytes.
                $refused ? mb_strcut($e->getMessage(), 0, 120) : 'Internal Error'
            );
            return;
        }

        while ($client->pending !== []) {
            $this->receive($client, array_shift($client->pending));
        }
        $client->pending = null;
    }

    public function message(object $server, object $frame): void
    {
        $client = $this->clients[$frame->fd] ?? null;
        if ($client === null) {
            // The worker was replaced since this client connected. It has to reconnect.
            if ($server->isEstablished($frame->fd)) {
                $server->disconnect($frame->fd, self::SERVICE_RESTART, 'Service Restart');
            }
        } elseif ($client->pending !== null) {
            $client->pending[] = $frame;
        } else {
            $this->receive($client, $frame);
        }
    }

    public function close(int $fd): void
    {
        $client = $this->clients[$fd] ?? null;
        unset($this->clients[$fd]);
        if ($client !== null) {
            try {
                $this->call($client, 'close');
            } catch (\Throwable $e) {
                $this->log($e);
            }
        }
    }

    public function closeAll(): void
    {
        foreach ($this->clients as $client) {
            $client->connection->close(self::SERVICE_RESTART, 'Service Restart');
        }
        $this->clients = [];
    }

    private function receive(object $client, object $frame): void
    {
        try {
            $this->call($client, 'message', new Frame($frame));
        } catch (HttpException $e) {
            $client->connection->send(['error' => $e->getMessage(), 'code' => $e->getCode()]);
        } catch (ValidationException $e) {
            $client->connection->send(['error' => 'Validation Failed', 'details' => $e->getErrors()]);
        } catch (\Throwable $e) {
            $this->log($e);
        }
    }

    private function call(object $client, string $event, ?Frame $frame = null): void
    {
        $endpoint = $client->route[$event];
        if ($endpoint === null) {
            return;
        }

        // Each message gets its own scope: dependencies must not outlive it.
        $request = new Request($client->raw);
        $scope = $request->scope;
        $scope->pathParams = $client->params;
        $scope->connection = $client->connection;
        $scope->frame = $frame;
        Context::set($request);

        try {
            $result = $endpoint->call($request);
            if ($result instanceof \Generator) {
                foreach ($result as $item) {
                    $client->connection->send($item);
                }
            } elseif ($result !== null) {
                $client->connection->send($result);
            }
        } catch (\Throwable $e) {
            $scope->error = $e;
            throw $e;
        } finally {
            $failure = $scope->close();
            $scope->tasks?->run();
            $scope->tasks = null;
            Context::set(null);
            $failure === null || $this->log($failure);
        }
    }

    private function log(\Throwable $e): void
    {
        Logger::error('WebSocket handler failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
    }
}
