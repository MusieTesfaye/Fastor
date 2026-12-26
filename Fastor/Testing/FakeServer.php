<?php

declare(strict_types=1);

namespace Fastor\Testing;

/** Stands in for the WebSocket server, so tests need no extension. @internal */
final class FakeServer
{
    public array $setting = ['worker_num' => 1];
    public int $worker_id = 0;
    private int $lastFd = 0;
    /** @var array<int, list<string>> Messages the clients have not read yet. */
    private array $inbox = [];
    /** @var array<int, int> Clients that are to be disconnected, and why. */
    private array $leaving = [];

    public function connect(): int
    {
        return ++$this->lastFd;
    }

    public function open(int $fd): void
    {
        $this->inbox[$fd] ??= [];
    }

    public function isEstablished(int $fd): bool
    {
        return isset($this->inbox[$fd]) && !isset($this->leaving[$fd]);
    }

    public function push(int $fd, string $data, int $opcode = 1): bool
    {
        if ($opcode === 1) {
            $this->inbox[$fd][] = $data;
        }
        return true;
    }

    public function disconnect(int $fd, int $code = 1000, string $reason = ''): bool
    {
        $this->leaving[$fd] ??= $code;
        return true;
    }

    public function close(int $fd): bool
    {
        return $this->disconnect($fd, 1006);
    }

    public function receive(int $fd): ?string
    {
        return isset($this->inbox[$fd]) ? array_shift($this->inbox[$fd]) : null;
    }

    /** @return array<int, int> Since the last call. */
    public function takeLeaving(): array
    {
        $leaving = $this->leaving;
        $this->leaving = [];
        foreach ($leaving as $fd => $_) {
            $this->inbox[$fd] ??= [];
        }
        return $leaving;
    }

    public function forget(int $fd): void
    {
        unset($this->inbox[$fd]);
    }
}
