<?php

declare(strict_types=1);

namespace Fastor\Runtime;

/**
 * The only place that knows which server extension is loaded.
 *
 * ext-openswoole and ext-swoole expose the same classes under different
 * namespaces, so the rest of the framework asks for "Http\Server" and friends
 * by their short name.
 */
final class Engine
{
    /** Same values in both extensions. */
    private const int PROCESS_MODE = 2;
    private const int SOCK_TCP = 1;

    private static ?string $namespace = null;

    /** Namespace prefix of the loaded extension, or '' when there is none. */
    public static function namespace(): string
    {
        return self::$namespace ??= match (true) {
            class_exists('OpenSwoole\Http\Server', false) => 'OpenSwoole\\',
            class_exists('Swoole\Http\Server', false) => 'Swoole\\',
            default => '',
        };
    }

    public static function available(): bool
    {
        return self::namespace() !== '';
    }

    /** @return class-string */
    public static function name(string $short): string
    {
        if (!self::available()) {
            throw new \RuntimeException(
                'Fastor needs the openswoole or swoole extension to run a server. '
                . 'Install one with "pecl install openswoole" (PHP 8.5 and 8.6) or "pecl install swoole".'
            );
        }

        return self::namespace() . $short;
    }

    /** True when $class is $short in either extension, whichever is loaded. */
    public static function is(string $class, string $short): bool
    {
        return $class === "OpenSwoole\\$short" || $class === "Swoole\\$short";
    }

    /**
     * Process mode keeps client connections in the master process, so recycling
     * a worker to reclaim memory does not drop anybody's connection.
     */
    public static function createServer(string $host, int $port, bool $webSocket): object
    {
        $class = self::name($webSocket ? 'WebSocket\Server' : 'Http\Server');

        return new $class($host, $port, self::PROCESS_MODE, self::SOCK_TCP);
    }

    /** Replace the current worker once its running requests are done. */
    public static function stopWorker(object $server): void
    {
        // OpenSwoole has to be told to wait. Swoole does so with reload_async, and rejects the argument.
        $canWait = new \ReflectionMethod($server, 'stop')->getNumberOfParameters() > 1;
        $canWait ? $server->stop($server->worker_id, true) : $server->stop($server->worker_id);
    }

    /** Make blocking PHP I/O (streams, curl, mysqlnd, sleep...) yield to other coroutines. */
    public static function enableHooks(): void
    {
        $runtime = self::name('Runtime');

        if (self::namespace() === 'OpenSwoole\\') {
            $runtime::enableCoroutine(true, constant("$runtime::HOOK_ALL"));
        } else {
            $runtime::enableCoroutine(constant('SWOOLE_HOOK_ALL'));
        }
    }

    public static function coroutineId(): int
    {
        return self::available() ? self::name('Coroutine')::getCid() : -1;
    }

    public static function parentCoroutineId(int $id): int
    {
        return (int) self::name('Coroutine')::getPcid($id);
    }

    /** Run something in a new coroutine, or right away where there are none (tests). */
    public static function go(\Closure $callback): void
    {
        if (self::coroutineId() < 0) {
            $callback();
        } else {
            self::name('Coroutine')::create($callback);
        }
    }

    /** Storage that is freed together with the coroutine. */
    public static function coroutineContext(int $id): ?\ArrayObject
    {
        return self::name('Coroutine')::getContext($id);
    }

    public static function createChannel(int $size): object
    {
        $class = self::name('Coroutine\Channel');

        return new $class($size);
    }

    public static function cpuCount(): int
    {
        return match (self::namespace()) {
            'OpenSwoole\\' => \OpenSwoole\Util::getCPUNum(),
            'Swoole\\' => \swoole_cpu_num(),
            default => 1,
        };
    }
}
