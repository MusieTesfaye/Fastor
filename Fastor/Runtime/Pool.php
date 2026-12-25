<?php

declare(strict_types=1);

namespace Fastor\Runtime;

use Fastor\Exceptions\HttpException;

/**
 * Bounded pool of connections (PDO, Redis, ...), one pool per worker.
 *
 * One connection must never be used by two coroutines at once, so give every
 * request its own:
 *
 *     $pool = new Pool(fn() => new PDO($dsn, $user, $password), size: 16);
 *     $app->provide(PDO::class, $pool->lease(...));
 *
 * @template T of object
 */
final class Pool
{
    private ?object $channel = null;
    /** @var list<T> Idle connections when there is no coroutine to wait in. */
    private array $idle = [];
    private int $created = 0;

    /**
     * @param \Closure(): T $factory
     * @param int $size Maximum number of open connections per worker.
     * @param float $timeout Seconds to wait for a free connection before a 503.
     * @param (\Closure(T): void)|null $reset Cleans a connection before reuse. Throw to discard it.
     */
    public function __construct(
        private readonly \Closure $factory,
        private readonly int $size = 10,
        private readonly float $timeout = 3.0,
        private readonly ?\Closure $reset = null,
    ) {
        if ($size < 1) {
            throw new \InvalidArgumentException('Pool size must be at least 1');
        }
    }

    /** @return T */
    public function get(): object
    {
        if (Engine::coroutineId() < 0) {
            return array_pop($this->idle) ?? $this->create();
        }

        $this->channel ??= Engine::createChannel($this->size);
        if ($this->channel->isEmpty() && $this->created < $this->size) {
            $this->created++;
            return $this->create();
        }

        $connection = $this->channel->pop($this->timeout);
        if ($connection === false) {
            throw new HttpException(503, 'No connection available');
        }

        // null is the slot of a discarded connection, handed over to be filled again.
        return $connection ?? $this->create();
    }

    /** @param T $connection */
    public function put(object $connection): void
    {
        try {
            if ($this->reset !== null) {
                ($this->reset)($connection);
            } elseif ($connection instanceof \PDO && $connection->inTransaction()) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            $this->discard();
            return;
        }

        if ($this->channel === null) {
            $this->idle[] = $connection;
        } else {
            $this->channel->push($connection);
        }
    }

    /** Give up the slot of a connection that is broken and will not be put back. */
    public function discard(): void
    {
        if ($this->channel !== null && $this->channel->stats()['consumer_num'] > 0) {
            $this->channel->push(null);
        } else {
            $this->created = max(0, $this->created - 1);
        }
    }

    /** Request-scoped dependency: borrowed when needed, returned when the request ends. */
    public function lease(): \Generator
    {
        $connection = $this->get();
        try {
            yield $connection;
        } finally {
            $this->put($connection);
        }
    }

    /**
     * @template R
     * @param callable(T): R $callback
     * @return R
     */
    public function use(callable $callback): mixed
    {
        $connection = $this->get();
        try {
            return $callback($connection);
        } finally {
            $this->put($connection);
        }
    }

    private function create(): object
    {
        try {
            return ($this->factory)();
        } catch (\Throwable $e) {
            $this->discard();
            throw $e;
        }
    }
}
