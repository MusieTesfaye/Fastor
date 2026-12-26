<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class GreaterThan implements Constraint, DescribesSchema
{
    public function __construct(public readonly int|float $limit) {}

    public function validate(mixed $value, string $property): ?string
    {
        return $value > $this->limit ? null : "Must be greater than {$this->limit}";
    }

    public function schema(string $type): array
    {
        return ['exclusiveMinimum' => $this->limit];
    }
}
