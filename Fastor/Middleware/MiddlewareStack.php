<?php

declare(strict_types=1);

namespace Fastor\Middleware;

use Fastor\Http\Request;

/**
 * Composes middleware around a handler: fn(Request $request, callable $next): mixed
 */
class MiddlewareStack
{
    /** @var list<callable> */
    private array $middlewares = [];

    public function add(callable $middleware): void
    {
        $this->middlewares[] = $middleware;
    }

    /**
     * Build the chain once and reuse it for every request.
     *
     * @param \Closure(callable(): mixed, Request): mixed $guard Runs each step. The app uses it to turn
     *     results and exceptions into responses, so $next() always returns a response in middleware.
     */
    public function compose(callable $core, \Closure $guard): \Closure
    {
        $next = static fn(Request $request) => $guard(static fn() => $core($request), $request);
        foreach (array_reverse($this->middlewares) as $middleware) {
            $next = static fn(Request $request) => $guard(static fn() => $middleware($request, $next), $request);
        }

        return $next;
    }

    public function handle(Request $request, callable $coreHandler): mixed
    {
        return $this->compose($coreHandler, static fn(callable $step) => $step())($request);
    }
}
