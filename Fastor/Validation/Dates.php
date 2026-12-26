<?php

declare(strict_types=1);

namespace Fastor\Validation;

/** The dates that clients may send, the same for query parameters and input classes. @internal */
final class Dates
{
    /**
     * "2026-01-31", "2026-01-31T10:00" and "2026-01-31T10:00:00.5+02:00". Only
     * absolute dates: "tomorrow" is not something a client should send.
     */
    public static function parse(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d\d-\d\d([T ]\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)?)?$/D', $value)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        // Reject dates that PHP would roll over, such as February 30.
        return $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
    }

    /** Input classes also accept Unix timestamps. */
    public static function fromInput(string|int|float $value): ?\DateTimeImmutable
    {
        if (is_string($value) && !preg_match('/^-?\d+(\.\d+)?$/D', $value)) {
            return self::parse($value);
        }

        return (\DateTimeImmutable::createFromFormat('U', (string) $value)
            ?: \DateTimeImmutable::createFromFormat('U.u', (string) $value)) ?: null;
    }
}
