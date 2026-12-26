<?php

declare(strict_types=1);

namespace Fastor\Exceptions;

class HttpException extends \Exception
{
    /** Shown when the exception has no message. */
    private const array REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        402 => 'Payment Required',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        408 => 'Request Timeout',
        409 => 'Conflict',
        410 => 'Gone',
        412 => 'Precondition Failed',
        413 => 'Content Too Large',
        415 => 'Unsupported Media Type',
        418 => "I'm a teapot",
        422 => 'Unprocessable Content',
        423 => 'Locked',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
        451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
    ];

    private readonly mixed $detail;

    /** @param array<string, string> $headers Sent with the error response. */
    public function __construct(
        int $statusCode,
        mixed $detail = null,
        ?\Throwable $previous = null,
        private readonly array $headers = [],
    ) {
        if ($statusCode < 400 || $statusCode > 599) {
            throw new \InvalidArgumentException("$statusCode is not an HTTP error status");
        }
        $this->detail = $detail === '' ? null : $detail;
        parent::__construct(
            is_string($this->detail) ? $this->detail : self::REASONS[$statusCode] ?? "HTTP Error $statusCode",
            $statusCode,
            $previous
        );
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
