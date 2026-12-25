<?php

declare(strict_types=1);

namespace Fastor\Exceptions;

class HttpException extends \Exception
{
    /** @param array<string, string> $headers Sent with the error response. */
    public function __construct(
        int $statusCode,
        private readonly mixed $detail = null,
        ?\Throwable $previous = null,
        private readonly array $headers = [],
    ) {
        if ($statusCode < 400 || $statusCode > 599) {
            throw new \InvalidArgumentException("$statusCode is not an HTTP error status");
        }
        parent::__construct(is_string($detail) ? $detail : 'HTTP Exception', $statusCode, $previous);
    }

    public function getDetail(): mixed
    {
        return $this->detail;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }
}
