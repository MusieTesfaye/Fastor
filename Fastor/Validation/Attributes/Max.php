<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

/** The maximum number, string length, or number of items. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Max extends Range
{
    public function __construct(public int|float $value)
    {
        parent::__construct(max: $value);
    }
}
