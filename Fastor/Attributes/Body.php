<?php

declare(strict_types=1);

namespace Fastor\Attributes;

use Attribute;

/**
 * Read a parameter from the request body. Classes don't need it. Use it for
 * plain arrays, or for a list of objects: #[Body(listOf: Item::class)] array $items
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Body
{
    /** @param class-string|null $listOf */
    public function __construct(public ?string $listOf = null) {}
}
