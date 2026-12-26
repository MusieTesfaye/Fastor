<?php

declare(strict_types=1);

namespace Fastor\Http;

/**
 * The response is buffered and sent once, after all middleware has run, so
 * middleware can still change headers and status on the way out.
 */
class Response
{
    private ?int $status = null;
    private string $body = '';
    private bool $hasBody = false;
    private bool $sent = false;
    /** @var array<string, string> Keyed by the name as it will be sent. */
    private array $headers = [];
    /** @var list<array> */
    private array $cookies = [];
    private ?string $file = null;
    private ?iterable $stream = null;

    /** @param object $raw The OpenSwoole or Swoole response. */
    public function __construct(private readonly object $raw) {}

    public function status(int $code): self
    {
        $this->status = $code;
        return $this;
    }

    public function header(string $key, string $value): self
    {
        if (strpbrk($key . $value, "\r\n") !== false) {
            throw new \InvalidArgumentException("Header '" . trim($key) . "' must not contain line breaks");
        }
        $this->headers[ucwords(strtolower($key), '-')] = $value;
        return $this;
    }

    public function json(mixed $data): self
    {
        return $this->body(Json::encode($data), 'application/json');
    }

    public function html(string $html): self
    {
        return $this->body($html, 'text/html; charset=utf-8');
    }

    public function text(string $text): self
    {
        return $this->body($text, 'text/plain; charset=utf-8');
    }

    public function end(string $content = ''): self
    {
        return $this->body($content);
    }

    public function redirect(string $url, int $code = 302): self
    {
        return $this->status($code)->header('Location', $url)->end();
    }

    /** Not readable by scripts or sent by other sites, unless you say so. Use $secure with HTTPS. */
    public function cookie(
        string $name,
        string $value = '',
        int $expire = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = true,
        string $samesite = 'Lax'
    ): self {
        $this->cookies[] = [$name, $value, $expire, $path, $domain, $secure, $httponly, $samesite];
        return $this;
    }

    /**
     * @param string|null $root Only send files inside this directory. Always use it when a client chooses the path.
     * @param string|null $download Have browsers save the file under this name instead of showing it.
     */
    public function file(string $path, ?string $contentType = null, ?string $root = null, ?string $download = null): self
    {
        if ($root !== null) {
            $root = realpath($root);
            $path = str_contains($path, "\0") ? false : realpath("$root/$path");
            if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                return $this->status(404)->text('File not found');
            }
        }
        if (!is_file($path)) {
            return $this->status(404)->text('File not found');
        }
        $this->clearBody();
        $this->file = $path;
        $this->hasBody = true;
        unset($this->headers['Content-Type']);
        if ($contentType !== null) {
            $this->header('Content-Type', $contentType);
        }
        if ($download !== null) {
            // Old clients get plain ASCII, all others the real name.
            $ascii = preg_replace('/[^\x20-\x7e]|["\\\\%\/]/', '_', $download);
            $this->header('Content-Disposition', "attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($download));
        }
        return $this;
    }

    /**
     * Server-sent events, for EventSource in browsers. Yield data, or an Event
     * to give it a name or an id:
     *
     *     return $response->events((function () {
     *         yield ['progress' => 50];
     *         yield new Event('bye', event: 'done');
     *     })());
     *
     * @param iterable<mixed> $events
     */
    public function events(iterable $events): self
    {
        $this->header('Cache-Control', 'no-cache')->header('X-Accel-Buffering', 'no');

        return $this->stream((static function () use ($events) {
            foreach ($events as $event) {
                yield (string) ($event instanceof Event ? $event : new Event($event));
            }
        })(), 'text/event-stream');
    }

    /**
     * Send chunks as they are produced. Iteration stops when the client leaves.
     *
     * @param iterable<string> $chunks
     */
    public function stream(iterable $chunks, ?string $contentType = null): self
    {
        $this->clearBody();
        $this->stream = $chunks;
        $this->hasBody = true;
        if ($contentType !== null || !isset($this->headers['Content-Type'])) {
            $this->header('Content-Type', $contentType ?? 'text/plain; charset=utf-8');
        }
        return $this;
    }

    public function getStatusCode(): int
    {
        return $this->status ?? 200;
    }

    public function getHeader(string $key): ?string
    {
        return $this->headers[ucwords(strtolower($key), '-')] ?? null;
    }

    public function getContent(): string
    {
        // A virtual (test) response collects streams and files in the raw object.
        return $this->sent ? $this->raw->content ?? $this->body : $this->body;
    }

    /** The underlying OpenSwoole or Swoole response. */
    public function swoole(): object
    {
        return $this->raw;
    }

    /** Add a value to a header that lists several, such as Vary. */
    public function append(string $key, string $value): self
    {
        $current = $this->getHeader($key);
        $values = $current === null ? [] : array_map(trim(...), explode(',', $current));

        return in_array($value, $values, true) ? $this : $this->header($key, implode(', ', [...$values, $value]));
    }

    /**
     * Forget everything, for a response to an error instead.
     *
     * @internal
     */
    public function reset(): self
    {
        $this->clearBody();
        $this->status = null;
        $this->hasBody = false;
        $this->headers = [];
        $this->cookies = [];
        return $this;
    }

    /** @internal */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /** @internal */
    public function hasStatus(): bool
    {
        return $this->status !== null;
    }

    /** @internal */
    public function hasBody(): bool
    {
        return $this->hasBody;
    }

    /** Whether the content is sent as it comes: files, streams and events. */
    public function isStream(): bool
    {
        return $this->stream !== null;
    }

    /** @internal */
    public function send(): void
    {
        if ($this->sent) {
            return;
        }
        $this->sent = true;

        // The handler may have used the raw response itself, or the client may be gone.
        if (method_exists($this->raw, 'isWritable') && !$this->raw->isWritable()) {
            $this->stream = null;
            return;
        }

        $this->raw->status($this->getStatusCode());
        foreach ($this->headers as $key => $value) {
            $this->raw->header($key, $value);
        }
        foreach ($this->cookies as $cookie) {
            $this->raw->cookie(...$cookie);
        }

        if ($this->file !== null) {
            $this->raw->sendfile($this->file);
        } elseif ($this->stream !== null) {
            try {
                foreach ($this->stream as $chunk) {
                    if ($chunk !== '' && $this->raw->write($chunk) === false) {
                        return;
                    }
                }
                $this->raw->end();
            } catch (\Throwable $e) {
                // Drop the connection, so that the client notices that the rest is missing.
                $this->raw->close();
                throw $e;
            } finally {
                $this->stream = null;
            }
        } else {
            $this->raw->end($this->body);
        }
    }

    private function body(string $body, ?string $contentType = null): self
    {
        $this->clearBody();
        $this->body = $body;
        $this->hasBody = true;
        if ($contentType !== null) {
            $this->header('Content-Type', $contentType);
        }
        return $this;
    }

    private function clearBody(): void
    {
        $this->body = '';
        $this->file = null;
        $this->stream = null;
    }
}
