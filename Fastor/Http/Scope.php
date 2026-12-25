<?php

declare(strict_types=1);

namespace Fastor\Http;

use Fastor\BackgroundTasks;

/**
 * Everything that belongs to one request: its response, the dependencies
 * created for it, and their teardown. Closing it breaks every reference
 * between them, so memory is freed at once instead of waiting for the GC.
 *
 * @internal
 */
final class Scope
{
    /** @var array<string, mixed> */
    public array $instances = [];
    /** @var list<\Generator> Dependencies that yielded and still have to finish. */
    public array $generators = [];
    public ?BackgroundTasks $tasks = null;
    /** The exception the request ended with, if any. */
    public ?\Throwable $error = null;
    public array $pathParams = [];
    /** Handles the request once global middleware let it pass. */
    public ?\Closure $handler = null;
    public ?\Fastor\WebSocket\Handshake $handshake = null;
    /** WebSocket connection and frame, for WebSocket handlers. */
    public ?\Fastor\WebSocket\Connection $connection = null;
    public ?\Fastor\WebSocket\Frame $frame = null;

    public function __construct(public ?Response $response = null) {}

    /**
     * Finish yielded dependencies, last one first. They see the request's
     * exception, so a transaction can roll back. Returns a new failure, if any.
     */
    public function close(): ?\Throwable
    {
        $failure = null;

        while ($generator = array_pop($this->generators)) {
            $error = $this->error ?? $failure;
            try {
                if ($error !== null) {
                    $generator->throw($error);
                } else {
                    $generator->next();
                }
            } catch (\Throwable $e) {
                if ($e !== $error) {
                    $failure ??= $e;
                }
            }
        }
        $this->instances = [];
        $this->error = null;

        return $failure;
    }
}
