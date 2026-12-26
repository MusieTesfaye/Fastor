<?php

declare(strict_types=1);

namespace Fastor\Depends;

use Attribute;

/**
 * Inject the result of a dependency:
 *
 *     #[Depends('db')]              registered with provide() or singleton()
 *     #[Depends(current_user(...))] any function or static method
 *     #[Depends(CurrentUser::class)] a class with __invoke()
 *
 * The callable can declare parameters just like a route handler can.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Depends
{
    public function __construct(
        public string|\Closure $name
    ) {}
}
