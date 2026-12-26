<?php

declare(strict_types=1);

namespace Fastor\Testing;

/** Stands in for the server's response and records what is sent. */
final class RawResponse
{
    public int $status = 200;
    /** @var array<string, string> */
    public array $headers = [];
    /** @var array<string, array> */
    public array $cookies = [];
    public string $content = '';
    /** True when the connection was dropped before the response was complete. */
    public bool $aborted = false;
    /** @internal */
    public ?\Closure $onEnd = null;

    public function status(int $code): bool
    {
        $this->status = $code;
        return true;
    }

    public function header(string $key, string $value): bool
    {
        $this->headers[$key] = $value;
        return true;
    }

    public function cookie(string $name, string $value = '', mixed ...$options): bool
    {
        $this->cookies[$name] = [$value, ...$options];
        return true;
    }

    public function write(string $content): bool
    {
        $this->content .= $content;
        return true;
    }

    public function end(string $content = ''): bool
    {
        $this->content .= $content;
        $this->onEnd !== null && ($this->onEnd)();
        return true;
    }

    public function sendfile(string $path): bool
    {
        $this->content = (string) file_get_contents($path);
        return true;
    }

    public function close(): bool
    {
        $this->aborted = true;
        return true;
    }
}
