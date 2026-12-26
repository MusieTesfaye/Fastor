<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

/** The minimum number, string length, or number of items. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Min extends Range
{
    public function __construct(public int|float $value)
    {
        parent::__construct(min: $value);
    }
}
