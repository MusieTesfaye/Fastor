<?php

declare(strict_types=1);

namespace Fastor\Auth;

/** An auth dependency that describes itself in the OpenAPI document. */
interface SecurityScheme
{
    /** @return array<string, array> Scheme name => OpenAPI security scheme. */
    public function securityScheme(): array;
}
