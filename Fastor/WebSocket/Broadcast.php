<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Http\Json;

/** Sends to WebSocket clients, whichever worker they are connected to. */
class Broadcast
{
    /** @param object|null $server Null outside of a server (tests): nobody is connected. */
    public function __construct(private readonly ?object $server) {}

    /** @internal */
    public static function encode(mixed $data): string
    {
        return is_string($data) ? $data : Json::encode($data);
    }

    /** Send a message to all connected clients. */
    public function all(mixed $data): void
    {
        $this->except([], $data);
    }

    /** Send {"event": ..., "data": ...} to all connected clients. */
    public function emit(string $event, mixed $data = null): void
    {
        $this->all(['event' => $event, 'data' => $data]);
    }

    /** Send a message to specific client IDs (FDs). */
    public function to(array $fds, mixed $data): void
    {
        if ($this->server === null) {
            return;
        }
        $payload = self::encode($data);
        foreach ($fds as $fd) {
            if ($this->server->isEstablished($fd)) {
                $this->server->push($fd, $payload);
            }
        }
    }

    /** Send a message to everyone except the specified FDs. */
    public function except(array $excludeFds, mixed $data): void
    {
        if ($this->server === null) {
            return;
        }
        $fds = [];
        foreach ($this->server->connections as $fd) {
            if (!in_array($fd, $excludeFds, true)) {
                $fds[] = $fd;
            }
        }
        $this->to($fds, $data);
    }
}
