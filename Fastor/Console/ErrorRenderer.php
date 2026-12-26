<?php

namespace Fastor\Console;

class ErrorRenderer
{
    /** Writes to stderr. */
    public static function render(\Throwable $e, string $env): void
    {
        $type = strtoupper((new \ReflectionClass($e))->getShortName());
        fwrite(STDERR, "\n\033[41;37m {$type} \033[0m \033[1m" . $e->getMessage() . "\033[0m\n");
        fwrite(STDERR, "\033[33mIn {$e->getFile()}:{$e->getLine()}\033[0m\n\n");

        if (file_exists($e->getFile())) {
            $lines = explode("\n", file_get_contents($e->getFile()));
            $start = max(0, $e->getLine() - 3);
            $end = min(count($lines), $e->getLine() + 2);
            
            for ($i = $start; $i < $end; $i++) {
                $num = $i + 1;
                $line = $lines[$i] ?? '';
                if ($num === $e->getLine()) {
                    fwrite(STDERR, "\033[41;37m " . str_pad($num, 3, ' ', STR_PAD_LEFT) . " \033[0m \033[31m>\033[0m {$line}\n");
                } else {
                    fwrite(STDERR, "\033[2m " . str_pad($num, 3, ' ', STR_PAD_LEFT) . " | \033[0m {$line}\n");
                }
            }
        }
        fwrite(STDERR, "\n");

        if ($env === 'development' || $env === 'dev') {
            fwrite(STDERR, "\033[2m" . $e->getTraceAsString() . "\033[0m\n\n");
        }
    }
}
