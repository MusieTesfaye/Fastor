<?php

declare(strict_types=1);

namespace Fastor\Routing;

/**
 * get(), post(), ... for App and Router.
 *
 * A handler is a closure, a function, an invokable object, [Controller::class, 'method']
 * or 'Controller@method'. Controllers are created by the container.
 */
trait HttpVerbs
{
    /**
     * @param string $path "/users/{id}", or "/users/{id:\d+}" to restrict what matches.
     * @param array $options Free-form, readable by middleware as the "route_options" attribute.
     * @param string|null $response Response model: a class, or "list<Class>". Other properties are dropped.
     * @param int|null $status Status of a successful response, 200 by default.
     * @param list<string> $tags Groups in the documentation.
     * @param list<callable|class-string> $middleware Only for this route.
     * @param array<int, string> $responses Other responses for the documentation: [404 => 'No such user'].
     */
    abstract public function addRoute(
        string $method,
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self;

    /** @see addRoute() */
    public function get(
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self {
        return $this->addRoute('GET', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses);
    }

    /** @see addRoute() */
    public function post(
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self {
        return $this->addRoute('POST', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses);
    }

    /** @see addRoute() */
    public function put(
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self {
        return $this->addRoute('PUT', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses);
    }

    /** @see addRoute() */
    public function patch(
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self {
        return $this->addRoute('PATCH', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses);
    }

    /** @see addRoute() */
    public function delete(
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
        array $responses = [],
    ): self {
        return $this->addRoute('DELETE', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses);
    }
}
