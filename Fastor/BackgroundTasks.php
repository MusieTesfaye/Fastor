<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Logging\Logger;

/**
 * Work to do after the response has been sent, in the same coroutine:
 *
 *     $app->post('/signup', function (Signup $data, BackgroundTasks $tasks) {
 *         $tasks->add(send_welcome_email(...), $data->email);
 *         return ['ok' => true];
 *     });
 */
class BackgroundTasks
{
    /** @var list<array{callable, array}> */
    private array $tasks = [];

    public function add(callable $task, mixed ...$args): self
    {
        $this->tasks[] = [$task, $args];
        return $this;
    }

    /** @internal */
    public function run(): void
    {
        // A task may add more tasks, so take them one by one.
        while ($next = array_shift($this->tasks)) {
            [$task, $args] = $next;
            try {
                $task(...$args);
            } catch (\Throwable $e) {
                Logger::error('Background task failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            }
        }
    }
}
