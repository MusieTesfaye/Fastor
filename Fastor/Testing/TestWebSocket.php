<?php

declare(strict_types=1);

namespace Fastor\Testing;

use Fastor\Http\Json;

/** A WebSocket client in a test. See TestClient::websocket(). */
final class TestWebSocket
{
    private bool $connected;
    private ?int $closeCode = null;
    /** @var list<string> What arrived before the connection was closed. */
    private array $rest = [];

    /**
     * @internal
     * @param TestResponse $response Of the handshake: status 101, or the error that refused the client.
     * @param \Closure(): void $settle Lets clients leave that were disconnected.
     */
    public function __construct(
        public readonly TestResponse $response,
        private readonly \Fastor\WebSocket\Hub $hub,
        private readonly FakeServer $server,
        private readonly int $fd,
        private readonly \Closure $settle,
    ) {
        $this->connected = $response->response()->getStatusCode() === 101;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    /** Why the server closed the connection, or null. */
    public function closeCode(): ?int
    {
        return $this->closeCode;
    }

    /** Strings are sent as they are, everything else as JSON. The handler has run when this returns. */
    public function send(mixed $data): self
    {
        if (!$this->connected) {
            throw new \LogicException('The WebSocket is not connected');
        }
        $data = is_string($data) ? $data : Json::encode($data);
        $this->hub->message((object) ['fd' => $this->fd, 'data' => $data, 'opcode' => 1, 'finish' => true]);
        ($this->settle)();

        return $this;
    }

    /** The next message, or null when there is none. */
    public function receive(): ?string
    {
        return $this->connected ? $this->server->receive($this->fd) : array_shift($this->rest);
    }

    /** The next message decoded from JSON. */
    public function receiveJson(): mixed
    {
        $message = $this->receive() ?? throw new \Exception('No message was received');

        return json_decode($message, true, flags: JSON_THROW_ON_ERROR);
    }

    public function close(): void
    {
        if ($this->connected) {
            $this->server->disconnect($this->fd);
            ($this->settle)();
        }
    }

    /** @internal */
    public function closed(int $code): void
    {
        while (($message = $this->server->receive($this->fd)) !== null) {
            $this->rest[] = $message;
        }
        $this->connected = false;
        $this->closeCode = $code;
    }
}
