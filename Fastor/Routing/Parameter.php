<?php

declare(strict_types=1);

namespace Fastor\Routing;

use Fastor\Validation\Constraint;

/**
 * A handler parameter, analyzed once so that no reflection runs per request.
 *
 * @internal
 */
final readonly class Parameter
{
    /**
     * @param string $key Name of the input, or id of the dependency.
     * @param string|null $type Type name, null when there is none or it is a union.
     * @param string|null $signature Type to map a body or query object to.
     * @param list<Constraint> $constraints
     */
    public function __construct(
        public string $name,
        public Source $source,
        public string $key,
        public ?string $type = null,
        public ?string $signature = null,
        public bool $nullable = false,
        public bool $hasDefault = false,
        public mixed $default = null,
        public array $constraints = [],
    ) {}

    public function isRequired(): bool
    {
        return !$this->hasDefault && !$this->nullable;
    }

    /** "body", "query", ... as reported in validation errors. */
    public function location(): string
    {
        return match ($this->source) {
            Source::Path => 'path',
            Source::Header => 'header',
            Source::Cookie => 'cookie',
            Source::Body, Source::BodyField, Source::File, Source::Files => 'body',
            default => 'query',
        };
    }
}
