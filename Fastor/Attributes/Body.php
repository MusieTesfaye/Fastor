<?php

declare(strict_types=1);

namespace Fastor\Attributes;

use Attribute;

/**
 * Read a parameter from the request body. Classes don't need it. Use it for
 *
 *  - the whole body as an array: #[Body] array $data
 *  - a list of objects: #[Body(listOf: Item::class)] array $items
 *  - one field of JSON or a form: #[Body] string $title
 *  - several files of one form field: #[Body(listOf: UploadedFile::class)] array $photos
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Body
{
    /**
     * @param class-string|null $listOf
     * @param string|null $name Of the field, if it is not the name of the parameter.
     */
    public function __construct(public ?string $listOf = null, public ?string $name = null) {}
}
