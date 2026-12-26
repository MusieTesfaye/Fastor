<?php

namespace Fastor\Attributes;

#[\Attribute(\Attribute::TARGET_FUNCTION | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class Tag
{
    public function __construct(public string $name)
    {
    }
}
