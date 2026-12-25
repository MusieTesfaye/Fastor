<?php

declare(strict_types=1);

namespace Fastor\Logging;

use Fastor\Runtime\Context;
use Psr\Log\AbstractLogger;

/** Writes one JSON object per line to stdout. Pass any PSR-3 logger to the App to replace it. */
final class Logger extends AbstractLogger
{
    /** @param resource|null $stream */
    public function __construct(private readonly mixed $stream = null) {}

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $entry = [
            'timestamp' => date('Y-m-d\TH:i:sP'),
            'level' => strtoupper((string) $level),
            'request_id' => Context::current()?->id(),
            'message' => (string) $message,
        ];
        if (($context['exception'] ?? null) instanceof \Throwable) {
            $context['exception'] = self::describe($context['exception']);
        }
        if ($context !== []) {
            $entry['context'] = $context;
        }

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        if ($this->stream === null) {
            echo $line;
        } else {
            fwrite($this->stream, $line);
        }
    }

    /** Without the arguments that getTraceAsString() shows: they can be passwords. */
    private static function describe(\Throwable $e): array
    {
        $trace = array_map(
            static fn(array $frame) => ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0)
                . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()',
            $e->getTrace()
        );

        return [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'at' => $e->getFile() . ':' . $e->getLine(),
            'trace' => $trace,
        ] + ($e->getPrevious() === null ? [] : ['previous' => self::describe($e->getPrevious())]);
    }
}
