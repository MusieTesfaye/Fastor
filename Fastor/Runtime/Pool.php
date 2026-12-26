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
 * A connection is only kept when it is known to work: after an exception, or
 * when it was idle for long, it has to pass the check first.
 *
 * @template T of object
 */
final class Pool
{
    /** Tells a coroutine when it may have a connection. Holds one entry per free slot. */
    private ?object $slots = null;
    /** @var list<T> Connections nobody uses, the last used one at the end. */
    private array $idle = [];
    /** @var \WeakMap<T, object{created: float, used: float}> */
    private \WeakMap $times;

    /**
     * @param \Closure(): T $factory
     * @param int $size Maximum number of open connections per worker.
     * @param float $timeout Seconds to wait for a free connection before a 503.
     * @param (\Closure(T): bool)|null $check Does the connection still work? Default: "SELECT 1" for PDO, otherwise no.
     * @param (\Closure(T): void)|null $reset Cleans a connection after use. Default: rolls back an open PDO transaction.
     * @param float $maxLifetime Seconds after which a connection is replaced.
     * @param float $checkAfter Seconds of idle time after which a connection is checked before use.
     */
    public function __construct(
        private readonly \Closure $factory,
        private readonly int $size = 10,
        private readonly float $timeout = 3.0,
        private readonly ?\Closure $check = null,
        private readonly ?\Closure $reset = null,
        private readonly float $maxLifetime = 1800.0,
        private readonly float $checkAfter = 30.0,
    ) {
        if ($size < 1) {
            throw new \InvalidArgumentException('Pool size must be at least 1');
        }
        $this->times = new \WeakMap();
    }

    /**
     * Borrow a connection. Prefer lease() or use(), which cannot forget to return it.
     *
     * @return T
     */
    public function get(): object
    {
        $this->acquire();
        try {
            while (($connection = array_pop($this->idle)) !== null) {
                $times = $this->times[$connection];
                $now = microtime(true);
                if ($now - $times->created < $this->maxLifetime
                    && ($now - $times->used < $this->checkAfter || $this->works($connection))) {
                    return $connection;
                }
                unset($connection);
            }

            $connection = ($this->factory)();
            $this->times[$connection] = (object) ['created' => microtime(true), 'used' => 0.0];

            return $connection;
        } catch (\Throwable $e) {
            $this->release();
            throw $e;
        }
    }

    /**
     * @param T $connection
     * @param bool $suspect Something went wrong while it was used, so check it.
     */
    public function put(object $connection, bool $suspect = false): void
    {
        if (!isset($this->times[$connection])) {
            throw new \LogicException('This connection does not come from this pool');
        }
        try {
            if ($this->reset !== null) {
                ($this->reset)($connection);
            } elseif ($connection instanceof \PDO && $connection->inTransaction()) {
                $connection->rollBack();
            }
            if (!$suspect || $this->works($connection)) {
                $this->times[$connection]->used = microtime(true);
                $this->idle[] = $connection;
            }
        } catch (\Throwable) {
            // Not usable any more. The next request opens a new one.
        } finally {
            $this->release();
        }
    }

    /** Request-scoped dependency: borrowed when needed, returned when the request ends. */
    public function lease(): \Generator
    {
        $connection = $this->get();
        $suspect = true;
        try {
            yield $connection;
            $suspect = false;
        } finally {
            $this->put($connection, $suspect);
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
        $suspect = true;
        try {
            $result = $callback($connection);
            $suspect = false;
            return $result;
        } finally {
            $this->put($connection, $suspect);
        }
    }

    /** Close all connections that are not in use. */
    public function clear(): void
    {
        $this->idle = [];
    }

    private function works(object $connection): bool
    {
        try {
            return match (true) {
                $this->check !== null => ($this->check)($connection),
                $connection instanceof \PDO => $connection->query('SELECT 1') !== false,
                default => false,
            };
        } catch (\Throwable) {
            return false;
        }
    }

    private function acquire(): void
    {
        if (Engine::coroutineId() < 0) {
            return; // Without coroutines nobody competes for connections.
        }
        if ($this->slots === null) {
            $this->slots = Engine::createChannel($this->size);
            for ($i = 0; $i < $this->size; $i++) {
                $this->slots->push(true);
            }
        }
        if ($this->slots->pop($this->timeout) === false) {
            throw new HttpException(503, 'No connection available');
        }
    }

    private function release(): void
    {
        if ($this->slots !== null && !$this->slots->isFull()) {
            $this->slots->push(true);
        }
    }
}
