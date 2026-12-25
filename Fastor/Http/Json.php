<?php

declare(strict_types=1);

namespace Fastor\Http;

use Fastor\Exceptions\HttpException;

/** @internal */
final class Json
{
    private const int FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** 1 000 000 numbers, or 50 000 objects. */
    private const int MAX_COMPLEXITY = 1_000_000;
    private const int MAX_DEPTH = 64;

    public static function encode(mixed $data): string
    {
        $json = json_encode($data, self::FLAGS);

        // json_encode() writes dates as {"date":...,"timezone_type":...}. They are
        // rare, so only walk the data when the output shows that there is one.
        if (str_contains($json, '"timezone_type":')) {
            $json = json_encode(self::formatDates($data), self::FLAGS);
        }

        return $json;
    }

    /**
     * Decode input of a client. A few kilobytes of JSON can take up megabytes
     * once decoded, so its size is estimated first: every list or object costs
     * about as much as 20 plain values.
     */
    public static function decode(string $json): mixed
    {
        $containers = substr_count($json, '[') + substr_count($json, '{');
        if ($containers * 20 + substr_count($json, ',') > self::MAX_COMPLEXITY) {
            throw new HttpException(413, 'JSON payload is too complex');
        }
        try {
            $data = json_decode($json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new HttpException(400, 'Invalid JSON payload: ' . $e->getMessage());
        }
        // Numbers like 1e999 decode to INF, which no JSON response can express.
        if (preg_match('/\d[eE]\+?\d{3}/', $json) === 1 && self::hasInfinity($data)) {
            throw new HttpException(400, 'Invalid JSON payload: number out of range');
        }

        return $data;
    }

    private static function hasInfinity(mixed $data): bool
    {
        return is_array($data) ? array_any($data, self::hasInfinity(...)) : is_float($data) && !is_finite($data);
    }

    private static function formatDates(mixed $data): mixed
    {
        if ($data instanceof \DateTimeInterface) {
            return $data->format(\DateTimeInterface::RFC3339_EXTENDED);
        }
        if ($data instanceof \JsonSerializable) {
            return self::formatDates($data->jsonSerialize());
        }
        if (is_array($data)) {
            return array_map(self::formatDates(...), $data);
        }
        if (is_object($data) && !$data instanceof \UnitEnum) {
            return (object) array_map(self::formatDates(...), get_object_vars($data));
        }
        return $data;
    }
}
