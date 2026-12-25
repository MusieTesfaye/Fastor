<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Routing\HttpVerbs;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;

use function FastRoute\simpleDispatcher;

/**
 * A group of routes. Use it to split an application into files:
 *
 *     $users = new Router(prefix: '/users', tags: ['users']);
 *     $users->get('/{id}', ...);
 *     $app->include($users);
 */
class Router
{
    use HttpVerbs;

    /** @var list<array{method: string, path: string, handler: mixed, options: array, middleware: list<callable|string>}> */
    private array $routes = [];
    /** @var list<array{path: string, message: ?callable, open: ?callable, close: ?callable}> */
    private array $wsRoutes = [];
    private ?Dispatcher $dispatcher = null;
    private ?Dispatcher $wsDispatcher = null;

    /**
     * @param list<string> $tags
     * @param list<callable|class-string> $middleware Runs for every route of this router.
     */
    public function __construct(
        private readonly string $prefix = '',
        private readonly array $tags = [],
        private readonly array $middleware = [],
    ) {}

    public function addRoute(
        string $method,
        string $path,
        callable|string|array $handler,
        array $options = [],
        ?string $response = null,
        ?int $status = null,
        array $tags = [],
        ?string $summary = null,
        array $middleware = [],
    ): self {
        $options += array_filter([
            'response_model' => $response,
            'status' => $status,
            'tags' => $tags !== [] ? $tags : $this->tags,
            'summary' => $summary,
        ], static fn($option) => $option !== null && $option !== []);

        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => self::join($this->prefix, $path),
            'handler' => $handler,
            'options' => $options,
            'middleware' => [...$this->middleware, ...$middleware],
        ];
        $this->dispatcher = null;
        return $this;
    }

    /**
     * What $handler returns is sent to the client, unless it is null.
     *
     * @param callable|null $handler Called for every message.
     * @param callable|null $onOpen Called when a client connects. Throw to refuse it.
     */
    public function addWsRoute(string $path, ?callable $handler, ?callable $onOpen = null, ?callable $onClose = null): self
    {
        $this->wsRoutes[] = [
            'path' => self::join($this->prefix, $path),
            'message' => $handler,
            'open' => $onOpen,
            'close' => $onClose,
        ];
        $this->wsDispatcher = null;
        return $this;
    }

    public function includeRouter(Router $router, string $prefix = ''): self
    {
        $prefix = self::join($this->prefix, $prefix);
        foreach ($router->routes as $route) {
            $route['path'] = self::join($prefix, $route['path']);
            $route['middleware'] = [...$this->middleware, ...$route['middleware']];
            $this->routes[] = $route;
        }
        foreach ($router->wsRoutes as $route) {
            $route['path'] = self::join($prefix, $route['path']);
            $this->wsRoutes[] = $route;
        }

        $this->dispatcher = null;
        $this->wsDispatcher = null;
        return $this;
    }

    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function getWsRoutes(): array
    {
        return $this->wsRoutes;
    }

    /** Add middleware to the last added route. */
    public function middleware(callable|string $middleware): self
    {
        if ($this->routes !== []) {
            $this->routes[array_key_last($this->routes)]['middleware'][] = $middleware;
        }
        return $this;
    }

    /** Set the "public" option of the last added route. */
    public function public(): self
    {
        if ($this->routes !== []) {
            $this->routes[array_key_last($this->routes)]['options']['public'] = true;
        }
        return $this;
    }

    /** Options of the route that would handle a request. */
    public function preMatch(string $method, string $uri): array
    {
        [$index] = $this->match($method, $uri);
        return $index === null ? [] : $this->routes[$index]['options'];
    }

    /**
     * @internal
     * @return array{?int, array<string, string>, list<string>} Route index, path parameters, allowed methods.
     */
    public function match(string $method, string $path): array
    {
        $this->dispatcher ??= simpleDispatcher(function (RouteCollector $collector) {
            foreach ($this->routes as $index => $route) {
                $collector->addRoute($route['method'], $route['path'], $index);
            }
        });

        return self::dispatch($this->dispatcher, $method, $path);
    }

    /**
     * @internal
     * @return array{?int, array<string, string>, list<string>}
     */
    public function matchWs(string $path): array
    {
        $this->wsDispatcher ??= simpleDispatcher(function (RouteCollector $collector) {
            foreach ($this->wsRoutes as $index => $route) {
                $collector->addRoute('GET', $route['path'], $index);
            }
        });

        return self::dispatch($this->wsDispatcher, 'GET', $path);
    }

    private static function dispatch(Dispatcher $dispatcher, string $method, string $path): array
    {
        $result = $dispatcher->dispatch($method, $path);
        if ($result[0] === Dispatcher::NOT_FOUND && $path !== '/') {
            // "/users" and "/users/" are the same resource.
            $result = $dispatcher->dispatch($method, str_ends_with($path, '/') ? substr($path, 0, -1) : "$path/");
        }

        return match ($result[0]) {
            Dispatcher::FOUND => [$result[1], array_map(rawurldecode(...), $result[2]), []],
            Dispatcher::METHOD_NOT_ALLOWED => [null, [], $result[1]],
            default => [null, [], []],
        };
    }

    private static function join(string $prefix, string $path): string
    {
        $prefix = rtrim($prefix, '/');
        $path = ltrim($path, '/');

        return match (true) {
            $prefix === '' => "/$path",
            $path === '' => $prefix,
            // "/users" + "[/{id}]"
            $path[0] === '[' => $prefix . $path,
            default => "$prefix/$path",
        };
    }
}
