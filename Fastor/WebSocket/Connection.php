<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

/** The client a WebSocket handler is talking to. */
final class Connection
{
    /** Free to use for data about this client. Released when it disconnects. */
    public array $state = [];

    public function __construct(private readonly object $server, public readonly int $fd) {}

    /** Strings are sent as they are, everything else as JSON. False when the client is gone. */
    public function send(mixed $data): bool
    {
        return $this->server->isEstablished($this->fd)
            && $this->server->push($this->fd, Broadcast::encode($data));
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->server->isEstablished($this->fd)) {
            $this->server->disconnect($this->fd, $code, $reason);
        }
    }
}
