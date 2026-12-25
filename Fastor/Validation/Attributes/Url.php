<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

/** An absolute http or https address. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Url implements Constraint, DescribesSchema
{
    public function validate(mixed $value, string $property): ?string
    {
        return is_string($value) && preg_match('~^https?://~i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false
            ? null
            : 'Must be a http or https URL';
    }

    public function schema(string $type): array
    {
        return ['format' => 'uri'];
    }
}
