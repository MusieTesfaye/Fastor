<?php

declare(strict_types=1);

namespace Fastor\Testing;

/** Stands in for the server's request, so tests need no extension. */
final class RawRequest
{
    public int $fd = 0;
    public array $server;
    public array $get = [];
    public array $cookie = [];

    public function __construct(
        string $method,
        string $uri,
        public array $header = [],
        public ?array $post = null,
        private readonly string $body = '',
        public array $files = [],
    ) {
        $this->server = [
            'request_method' => strtoupper($method),
            'request_uri' => (string) parse_url($uri, PHP_URL_PATH),
            'query_string' => (string) parse_url($uri, PHP_URL_QUERY),
            'remote_addr' => '127.0.0.1',
        ];
        parse_str($this->server['query_string'], $this->get);
        foreach (explode(';', $header['cookie'] ?? '') as $cookie) {
            if (str_contains($cookie, '=')) {
                [$name, $value] = explode('=', trim($cookie), 2);
                $this->cookie[$name] = urldecode($value);
            }
        }
    }

    public function rawContent(): string
    {
        return $this->body;
    }
}
