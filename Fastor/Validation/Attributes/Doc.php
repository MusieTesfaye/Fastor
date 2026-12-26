<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

/** Only for the documentation: #[Doc('Shown on the invoice', example: 'ACME')] */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Doc implements Constraint, DescribesSchema
{
    public function __construct(private readonly string $description = '', private readonly mixed $example = null) {}

    public function validate(mixed $value, string $property): ?string
    {
        return null;
    }

    public function schema(string $type): array
    {
        return ($this->description === '' ? [] : ['description' => $this->description])
            + ($this->example === null ? [] : ['examples' => [$this->example]]);
    }
}
