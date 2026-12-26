<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Http\UploadedFile;
use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

/** Limits a number, the length of a string, the number of items in a list, or the bytes of a file. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Range implements Constraint, DescribesSchema
{
    public function __construct(
        public int|float|null $min = null,
        public int|float|null $max = null,
    ) {}

    public function validate(mixed $value, string $property): ?string
    {
        [$size, $unit] = match (true) {
            is_string($value) => [mb_strlen($value), ' characters'],
            is_array($value) => [count($value), ' items'],
            $value instanceof UploadedFile => [$value->size, ' bytes'],
            default => [$value, ''],
        };
        $tooSmall = $this->min !== null && $size < $this->min;
        $tooLarge = $this->max !== null && $size > $this->max;

        return match (true) {
            !$tooSmall && !$tooLarge => null,
            $this->min !== null && $this->max !== null => "Must be between {$this->min} and {$this->max}$unit",
            $tooSmall => "Must be at least {$this->min}$unit",
            default => "Must be no more than {$this->max}$unit",
        };
    }

    public function schema(string $type): array
    {
        [$min, $max] = match ($type) {
            'string' => ['minLength', 'maxLength'],
            'array' => ['minItems', 'maxItems'],
            default => ['minimum', 'maximum'],
        };

        return array_filter([$min => $this->min, $max => $this->max], static fn($limit) => $limit !== null);
    }
}
