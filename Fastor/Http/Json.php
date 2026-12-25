<?php

declare(strict_types=1);

namespace Fastor\Http;

/** @internal */
final class Json
{
    private const int FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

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
