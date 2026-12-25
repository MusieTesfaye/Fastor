<?php

declare(strict_types=1);

namespace Fastor\Runtime;

use Fastor\App;
use Fastor\Console\Reloader;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Kernel;
use Fastor\WebSocket\Hub;
use Psr\Log\LoggerInterface;

/** Connects the kernel to an OpenSwoole or Swoole server, and looks after its workers. @internal */
final class ServerRunner
{
    /** How often a worker looks at its memory usage, in requests. */
    private const int MEMORY_CHECK_INTERVAL = 100;

    private object $server;
    private ?Hub $hub = null;
    private ?int $pingTimer = null;
    private ?int $reloaderTimer = null;
    private bool $ready = false;
    private int $requests = 0;
    private int $memoryLimit = PHP_INT_MAX;

    /** @param array<string, mixed> $settings */
    public function __construct(
        private readonly App $app,
        private readonly Kernel $kernel,
        private readonly LoggerInterface $logger,
        private readonly int $workers,
        private readonly int $maxMemory,
        private readonly int $maxBodySize,
        private readonly int $idleTimeout,
        private readonly array $settings,
    ) {}

    public function hub(): ?Hub
    {
        return $this->hub;
    }

    public function run(string $host, int $port, bool $webSocket): void
    {
        $this->server = Engine::createServer($host, $port, $webSocket);
        $this->server->set($this->settings + [
            'worker_num' => $this->workers,
            'enable_coroutine' => true,
            // Safety net for leaks that $maxMemory does not see, such as those of extensions.
            'max_request' => 1_000_000,
            // Let running requests finish when a worker is replaced or stopped.
            'reload_async' => true,
            'max_wait_time' => 10,
            'package_max_length' => $this->maxBodySize,
        ] + ($this->idleTimeout > 0 ? [
            // Closes connections that send nothing, such as half a request.
            'heartbeat_idle_time' => $this->idleTimeout,
            // The server only stops between two checks, so more seconds here would delay every deployment.
            'heartbeat_check_interval' => 1,
        ] : []));

        // Exceptions would keep the arguments of every call alive, and show them in traces.
        ini_set('zend.exception_ignore_args', '1');
        $this->raiseMemoryLimit();

        $this->server->on('Start', static function () use ($host, $port) {
            echo "Fastor is running on http://$host:$port\n";
        });
        $this->server->on('WorkerStart', $this->startWorker(...));
        $this->server->on('WorkerStop', function () {
            $this->hub?->closeAll();
            $this->app->shutdown();
        });
        $this->server->on('WorkerExit', function () {
            // A running timer would keep the worker from exiting.
            foreach (array_filter([$this->pingTimer, $this->reloaderTimer]) as $timer) {
                Engine::name('Timer')::clear($timer);
            }
            $this->pingTimer = $this->reloaderTimer = null;
        });
        $this->server->on('Request', $this->onRequest(...));

        if ($webSocket) {
            $this->hub = new Hub($this->kernel, $this->server, $this->maxBodySize);
            $this->server->on('Handshake', function (object $request, object $response) {
                $this->waitUntilReady();
                $this->hub->handshake($request, $response);
            });
            $this->server->on('Message', function (object $server, object $frame) {
                $this->hub->message($frame);
                $this->watchMemory();
            });
            $this->server->on('Close', fn(object $server, int $fd) => $this->hub->close($fd));
            $this->server->on('PipeMessage', fn(object $server, int $worker, mixed $message) => $this->hub->relay($message));
        }

        if ($this->server->start() === false) {
            throw new \RuntimeException("The server could not start on $host:$port");
        }
    }

    private function onRequest(object $rawRequest, object $rawResponse): void
    {
        $this->waitUntilReady();

        // The idle timeout is for clients. It must not cut off a slow handler or a stream.
        $protect = $this->idleTimeout > 0;
        $protect && $this->server->protect($rawRequest->fd, true);
        $this->kernel->handle(new Request($rawRequest), new Response($rawResponse));
        if ($protect && $this->server->exists($rawRequest->fd)) {
            $this->server->protect($rawRequest->fd, false);
        }

        $this->watchMemory();
    }

    private function startWorker(): void
    {
        Engine::enableHooks();
        try {
            $this->app->startup();
            $this->ready = true;
        } catch (\Throwable $e) {
            $this->logger->critical('Startup failed: ' . $e->getMessage(), ['exception' => $e]);
            $this->server->shutdown();
            return;
        }

        $reloader = (int) getenv(Reloader::PARENT);
        if ($reloader > 0 && $this->server->worker_id === 0) {
            // Stop when "fastor dev" was killed, or the server would keep the port forever.
            $this->reloaderTimer = Engine::name('Timer')::tick(1000, function () use ($reloader) {
                posix_kill($reloader, 0) || $this->server->shutdown();
            });
        }

        if ($this->hub !== null && $this->idleTimeout > 0) {
            $this->pingTimer = Engine::name('Timer')::tick(max(1, intdiv($this->idleTimeout, 3)) * 1000, $this->hub->ping(...));
        }
    }

    /** Startup callbacks may wait for I/O, while the first requests already arrive. */
    private function waitUntilReady(): void
    {
        while (!$this->ready) {
            usleep(1000); // Hooked: only this coroutine waits.
        }
    }

    /**
     * Reaching memory_limit kills all requests of a worker at once. PHP's
     * default is meant for one request per process, so leave some room above
     * the point where a worker is replaced.
     */
    private function raiseMemoryLimit(): void
    {
        if ($this->maxMemory === 0) {
            return;
        }
        $this->memoryLimit = $this->maxMemory * 1024 * 1024;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < 2 * $this->memoryLimit && ini_set('memory_limit', (string) (2 * $this->memoryLimit)) === false) {
            $this->memoryLimit = intdiv($limit, 2);
        }
    }

    /** Replace this worker when its memory keeps growing, after its running requests are done. */
    private function watchMemory(): void
    {
        if (++$this->requests % self::MEMORY_CHECK_INTERVAL !== 0 || memory_get_usage() < $this->memoryLimit) {
            return;
        }
        gc_collect_cycles();
        if (memory_get_usage() >= $this->memoryLimit) {
            $this->logger->warning(sprintf('Worker uses %d MB and will be replaced', memory_get_usage() >> 20));
            $this->memoryLimit = PHP_INT_MAX;
            Engine::stopWorker($this->server);
        }
    }
}
