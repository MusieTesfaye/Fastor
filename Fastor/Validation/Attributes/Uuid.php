<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Uuid implements Constraint, DescribesSchema
{
    public function validate(mixed $value, string $property): ?string
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value) === 1 ? null : 'Must be a UUID';
    }

    public function schema(string $type): array
    {
        return ['format' => 'uuid'];
    }
}
