<?php

declare(strict_types=1);

namespace Fastor\Validation;

/** Optional for constraints: adds the rule to the OpenAPI document. */
interface DescribesSchema
{
    /**
     * @param string $type JSON schema type of the value: "string", "integer", "array"...
     * @return array<string, mixed> Keywords to merge into the schema.
     */
    public function schema(string $type): array;
}
