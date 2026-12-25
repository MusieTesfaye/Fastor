<?php

declare(strict_types=1);

namespace Fastor\Routing;

use Fastor\Http\StaticFiles;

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
     * @param string|null $name For url(). Also the operation id in the documentation.
     * @param bool $deprecated Marked as such in the documentation.
     * @param list<string|\Closure> $dependencies Run before the handler, which does not get their result. The same
     *     as in #[Depends(...)]: current_user(...), a class with __invoke(), or a registered name.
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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self;

    /**
     * Serve the files of a directory: static('/assets', __DIR__ . '/public').
     * Not those that start with a dot, or PHP files.
     *
     * @param int|null $maxAge Seconds that browsers may use a file without asking again. By default they always ask.
     */
    public function static(string $path, string $directory, ?int $maxAge = null): self
    {
        return $this->addRoute('GET', rtrim($path, '/') . '/{path:.+}', new StaticFiles($directory, $maxAge), ['hidden' => true]);
    }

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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        return $this->addRoute('GET', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        return $this->addRoute('POST', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        return $this->addRoute('PUT', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        return $this->addRoute('PATCH', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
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
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        return $this->addRoute('DELETE', $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
    }
}
