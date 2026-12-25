<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Email implements Constraint, DescribesSchema
{
    public function validate(mixed $value, string $property): ?string
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'Invalid email format' : null;
    }

    public function schema(string $type): array
    {
        return ['format' => 'email'];
    }
}
