<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Http\Json;

/**
 * Sends to WebSocket clients, whichever worker they are connected to. Only
 * clients that were accepted by middleware and the open handler get anything.
 *
 *     $broadcast->room("chat:$id")->emit('message', $message);
 */
final class Broadcast
{
    /**
     * @internal
     * @param Hub|null $hub Null outside of a server (tests): nobody is connected.
     */
    public function __construct(private readonly ?Hub $hub, private readonly ?string $room = null) {}

    /** Limit to clients that called $connection->join($room). */
    public function room(string $room): self
    {
        return new self($this->hub, $room);
    }

    /** Send a message to all clients, or to all in the room. */
    public function all(mixed $data): void
    {
        $this->hub?->broadcast(self::encode($data), $this->room);
    }

    /** Send {"event": ..., "data": ...}. */
    public function emit(string $event, mixed $data = null): void
    {
        $this->all(['event' => $event, 'data' => $data]);
    }

    /** Send a message to specific client IDs (FDs). */
    public function to(array $fds, mixed $data): void
    {
        $this->hub?->broadcast(self::encode($data), $this->room, only: $fds);
    }

    /** Send a message to everyone except the specified FDs. */
    public function except(array $excludeFds, mixed $data): void
    {
        $this->hub?->broadcast(self::encode($data), $this->room, except: $excludeFds);
    }

    /** @internal */
    public static function encode(mixed $data): string
    {
        return is_string($data) ? $data : Json::encode($data);
    }
}
