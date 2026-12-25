<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class MultipleOf implements Constraint, DescribesSchema
{
    public function __construct(public readonly int|float $factor)
    {
        if ($factor <= 0) {
            throw new \InvalidArgumentException('MultipleOf needs a number above 0');
        }
    }

    public function validate(mixed $value, string $property): ?string
    {
        if (is_int($value) && is_int($this->factor)) {
            $fits = $value % $this->factor === 0;
        } else {
            // 0.3 / 0.1 is 2.9999999999999996.
            $quotient = $value / $this->factor;
            $fits = abs($quotient - round($quotient)) <= 1e-9 * max(1.0, abs($quotient));
        }

        return $fits ? null : "Must be a multiple of {$this->factor}";
    }

    public function schema(string $type): array
    {
        return ['multipleOf' => $this->factor];
    }
}
