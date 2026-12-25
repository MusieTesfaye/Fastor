<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Exceptions\HttpException;

/** The client a WebSocket handler is talking to. */
final class Connection
{
    /** Free to use for data about this client. Released when it disconnects. */
    public array $state = [];
    /** @var list<string>|null Sent once the client is connected. Null after that. */
    private ?array $waiting = [];
    /** @var list<string> */
    private array $rooms = [];
    private bool $closed = false;

    /** @internal */
    public function __construct(private readonly Hub $hub, private readonly object $server, public readonly int $fd) {}

    /** Strings are sent as they are, everything else as JSON. False when the client is gone. */
    public function send(mixed $data): bool
    {
        if ($this->closed) {
            return false;
        }
        $payload = Broadcast::encode($data);
        if ($this->waiting !== null) {
            $this->waiting[] = $payload;
            return true;
        }

        return $this->server->isEstablished($this->fd) && $this->server->push($this->fd, $payload);
    }

    /** Receive what is sent with $broadcast->room($room). */
    public function join(string $room): void
    {
        // A handler may still be running when the client has left.
        if (!$this->closed && !in_array($room, $this->rooms, true)) {
            $this->rooms[] = $room;
            $this->hub->join($this->fd, $room);
        }
    }

    public function leave(string $room): void
    {
        $this->rooms = array_values(array_diff($this->rooms, [$room]));
        $this->hub->leave($this->fd, $room);
    }

    /** @return list<string> Also after the client left, for the close handler. */
    public function rooms(): array
    {
        return $this->rooms;
    }

    /** In the open handler, this refuses the client. */
    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->waiting !== null) {
            throw new HttpException(403, $reason === '' ? 'Forbidden' : $reason);
        }
        if ($this->server->isEstablished($this->fd)) {
            $this->server->disconnect($this->fd, $code, $reason);
        }
    }

    /** @internal The client left, or was never accepted. */
    public function detach(): void
    {
        $this->closed = true;
        $this->waiting = null;
        foreach ($this->rooms as $room) {
            $this->hub->leave($this->fd, $room);
        }
    }

    /** @internal */
    public function open(): void
    {
        $waiting = $this->waiting ?? [];
        $this->waiting = null;
        foreach ($waiting as $payload) {
            $this->server->push($this->fd, $payload);
        }
    }
}
