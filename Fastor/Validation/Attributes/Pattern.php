<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;

/** The whole string must match: #[Pattern('[a-z0-9-]+')] */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Pattern implements Constraint, DescribesSchema
{
    private readonly string $regex;

    /** @param string $pattern Regular expression without delimiters. */
    public function __construct(public readonly string $pattern, private readonly string $message = 'Invalid format')
    {
        $this->regex = '~\A(?:' . str_replace('~', '\~', $pattern) . ')\z~u';
        if (@preg_match($this->regex, '') === false) {
            throw new \InvalidArgumentException("Invalid pattern: $pattern");
        }
    }

    public function validate(mixed $value, string $property): ?string
    {
        return is_string($value) && preg_match($this->regex, $value) === 1 ? null : $this->message;
    }

    public function schema(string $type): array
    {
        return ['pattern' => "^(?:{$this->pattern})$"];
    }
}
