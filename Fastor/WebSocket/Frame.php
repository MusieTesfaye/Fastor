<?php

namespace Fastor\WebSocket;

class Frame
{
    /** @param object $swooleFrame The OpenSwoole or Swoole frame. */
    public function __construct(private readonly object $swooleFrame) {}

    public function data(): mixed
    {
        return $this->swooleFrame->data;
    }

    public function fd(): int
    {
        return $this->swooleFrame->fd;
    }

    public function opcode(): int
    {
        return $this->swooleFrame->opcode;
    }

    public function finish(): bool
    {
        return $this->swooleFrame->finish;
    }

    public function swoole(): object
    {
        return $this->swooleFrame;
    }

    /** The message decoded from JSON, or null when it is not valid JSON. */
    public function json(): mixed
    {
        return json_decode($this->swooleFrame->data, true);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'data', 'fd', 'opcode', 'finish' => $this->swooleFrame->$name,
            default => null,
        };
    }
}
