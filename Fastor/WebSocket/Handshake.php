<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Http\Request;
use Fastor\Http\Response;

/** Follows a client from its handshake request to the moment it is connected. @internal */
final class Handshake
{
    private const string PROTOCOL_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private ?WebSocketRoute $route = null;
    private ?Client $client = null;

    public function __construct(private readonly Hub $hub, private readonly Request $request, private readonly string $key) {}

    /** The open handler agreed. Middleware can still refuse on the way out. */
    public function accept(WebSocketRoute $route): void
    {
        $this->route = $route;
    }

    /** All middleware is done, and the response is about to be sent. */
    public function commit(Response $response): void
    {
        $raw = $this->request->swoole();
        if ($this->route === null || $response->getStatusCode() !== 101) {
            return;
        }
        $response
            ->header('Upgrade', 'websocket')
            ->header('Connection', 'Upgrade')
            ->header('Sec-WebSocket-Accept', base64_encode(sha1($this->key . self::PROTOCOL_GUID, true)))
            ->header('Sec-WebSocket-Version', '13');
        $this->client = new Client(
            $this->request->scope->connection,
            $raw,
            $this->request->scope->pathParams,
            $this->request->attributes,
            $this->route,
        );
        $this->hub->add($this->client);
    }

    public function sent(): void
    {
        if ($this->client !== null) {
            $this->hub->opened($this->client);
        }
    }
}
