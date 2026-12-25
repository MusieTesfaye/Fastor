<?php

declare(strict_types=1);

namespace Fastor\Logging;

use Fastor\Runtime\Context;

class Logger
{
    private static bool $enabled = true;

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        if (!self::$enabled) {
            return;
        }

        $log = [
            'timestamp' => date('Y-m-d\TH:i:sP'),
            'level' => strtoupper($level),
            'request_id' => Context::request()?->id() ?? 'none',
            'message' => $message,
        ];

        if ($context !== []) {
            $log['context'] = $context;
        }

        echo json_encode($log, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
    }

    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }
}
