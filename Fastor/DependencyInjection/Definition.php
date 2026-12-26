<?php

declare(strict_types=1);

namespace Fastor\DependencyInjection;

use Fastor\Routing\Parameter;

/** How to create a dependency. @internal */
final class Definition
{
    /** @var list<Parameter>|null Analyzed on first use. */
    public ?array $params = null;

    /**
     * @param callable|null $factory Returns the value, or yields it.
     * @param class-string|null $class Without a factory: the class to create.
     * @param bool $invoke Call __invoke() of the class, and use what it returns.
     */
    public function __construct(
        public readonly mixed $factory,
        public readonly ?string $class,
        public readonly bool $shared,
        public readonly bool $invoke = false,
    ) {}

    /** Null for a class without a constructor. */
    public function reflection(): ?\ReflectionFunctionAbstract
    {
        return match (true) {
            $this->factory !== null => new \ReflectionFunction(($this->factory)(...)),
            $this->invoke => new \ReflectionMethod($this->class, '__invoke'),
            default => new \ReflectionClass($this->class)->getConstructor(),
        };
    }
}
