<?php

declare(strict_types=1);

namespace Fastor\Console;

/**
 * Restarts the server when a file changes, for "fastor dev".
 *
 * This process only watches. The server is a child with a process group of its
 * own, so that all of its processes can be stopped before the next one needs
 * the port. If this process dies, the server notices and stops as well.
 *
 * @internal
 */
final class Reloader
{
    /** Tells the server the id of this process. */
    public const string PARENT = 'FASTOR_RELOADER';

    private const int SCAN_INTERVAL = 300_000;
    /** Seconds that running requests get to finish. */
    private const float GRACE = 2.0;
    private const array IGNORED = ['vendor', 'node_modules'];

    private bool $stopping = false;
    /** @var resource|null */
    private mixed $process = null;
    private int $pid = 0;

    /** @param list<string> $command */
    public function __construct(private readonly array $command, private readonly string $directory) {}

    public static function available(): bool
    {
        return function_exists('pcntl_signal') && function_exists('posix_setpgid');
    }

    /** The PHP binary with the options it was started with, such as -d extension=... */
    public static function php(string $script): array
    {
        $arguments = explode("\0", rtrim((string) @file_get_contents('/proc/self/cmdline'), "\0"));
        $end = array_search($script, $arguments, true);

        return [PHP_BINARY, ...($end === false ? [] : array_slice($arguments, 1, $end - 1))];
    }

    public function run(): void
    {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }

        $files = $this->scan();
        $this->start();
        echo "Watching $this->directory for changes\n";
        while (!$this->stopping) {
            usleep(self::SCAN_INTERVAL);
            $this->reportExit();
            $current = $this->scan();
            if ($current === $files) {
                continue;
            }
            // Editors and git write several files. Wait until they are done.
            do {
                $changed = $current;
                usleep(100_000);
                $current = $this->scan();
            } while ($current !== $changed && !$this->stopping);
            if ($this->stopping) {
                break;
            }

            $names = array_keys(array_diff_assoc($current, $files) + array_diff_key($files, $current));
            $more = count($names) - 1;
            echo 'Reloading: ' . substr($names[0] ?? '', strlen($this->directory) + 1) . ($more > 0 ? " and $more more" : '') . "\n";
            $files = $current;
            $this->stop();
            $this->start();
        }
        $this->stop();
    }

    private function start(): void
    {
        // Without descriptors, the server writes to where this process does.
        $process = proc_open($this->command, [], $pipes, null, [self::PARENT => (string) getmypid()] + getenv());
        if ($process === false) {
            throw new \RuntimeException('The server process could not be started');
        }
        $this->process = $process;
        $this->pid = proc_get_status($process)['pid'];
    }

    /** Returns when no process of the server is left. */
    private function stop(): void
    {
        if ($this->process !== null) {
            posix_kill($this->pid, SIGTERM);
            $this->waitUntil(fn() => !proc_get_status($this->process)['running'], self::GRACE)
                || posix_kill($this->pid, SIGKILL);
            proc_close($this->process);
            $this->process = null;
        }
        if ($this->pid !== 0) {
            // Workers that outlive their master would keep the port.
            posix_kill(-$this->pid, SIGKILL);
            $this->waitUntil(fn() => !posix_kill(-$this->pid, 0), 1.0);
            $this->pid = 0;
        }
    }

    /** The server stopped by itself, most likely because of a mistake in the code. It has said which. */
    private function reportExit(): void
    {
        if ($this->process !== null && !proc_get_status($this->process)['running']) {
            proc_close($this->process);
            $this->process = null;
            echo "The server stopped. Waiting for a change...\n";
        }
    }

    private function waitUntil(\Closure $condition, float $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $until) {
                return false;
            }
            usleep(20_000);
        }

        return true;
    }

    /** @return array<string, string> Path => what changes when the file does. */
    private function scan(): array
    {
        clearstatcache();
        $files = [];
        $directories = [$this->directory];
        while (($directory = array_pop($directories)) !== null) {
            foreach (@scandir($directory) ?: [] as $name) {
                $path = "$directory/$name";
                if (is_dir($path)) {
                    if ($name[0] !== '.' && !in_array($name, self::IGNORED, true) && !is_link($path)) {
                        $directories[] = $path;
                    }
                } elseif ($name === '.env' || str_ends_with($name, '.php')) {
                    // The file may be gone by now.
                    $stat = @stat($path);
                    $files[$path] = $stat === false ? '' : "$stat[mtime]:$stat[size]:$stat[ino]";
                }
            }
        }

        return $files;
    }
}
