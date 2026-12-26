<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Routing\HttpVerbs;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;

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

    /** @var list<array{method: string, path: string, handler: mixed, options: array, middleware: list<callable|string>, dependencies: list<string|\Closure>, name: ?string}> */
    private array $routes = [];
    /** @var list<array{path: string, message: ?callable, open: ?callable, close: ?callable, options: array, middleware: list<callable|string>, dependencies: list<string|\Closure>}> */
    private array $wsRoutes = [];
    /** @var list<array<string, string>> Regular expression of each path parameter, per route. */
    private array $patterns = [];
    /** @var list<array<string, string>> */
    private array $wsPatterns = [];
    private ?Dispatcher $dispatcher = null;
    private ?Dispatcher $wsDispatcher = null;

    /**
     * @param list<string> $tags
     * @param list<callable|class-string> $middleware Runs for every route of this router, WebSockets included.
     * @param list<string|\Closure> $dependencies Run before every handler: [current_user(...)]. For WebSockets, during the handshake.
     * @param array<int, string> $responses Other responses of all routes, for the documentation.
     */
    public function __construct(
        private readonly string $prefix = '',
        private readonly array $tags = [],
        private readonly array $middleware = [],
        private readonly array $dependencies = [],
        private readonly array $responses = [],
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
        array $responses = [],
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        $options += array_filter([
            'responses' => $responses + $this->responses,
            'response_model' => $response,
            'status' => $status,
            'tags' => $tags !== [] ? $tags : $this->tags,
            'summary' => $summary,
            'description' => $description,
            'deprecated' => $deprecated ?: null,
        ], static fn($option) => $option !== null && $option !== []);

        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => self::join($this->prefix, $path),
            'handler' => $handler,
            'options' => $options,
            'middleware' => [...$this->middleware, ...$middleware],
            'dependencies' => [...$this->dependencies, ...$dependencies],
            'name' => $name,
        ];
        $this->dispatcher = null;
        return $this;
    }

    /**
     * Handle WebSocket clients that connect to $path. Handlers take the same
     * parameters as routes, plus Frame and Connection.
     *
     * Middleware and $onOpen run before the client is connected. Both can refuse
     * it with an exception, which it receives as an HTTP error. Messages of a
     * client are handled one after another.
     *
     * @param callable|null $handler Called for every message. What it returns is sent to the client.
     * @param array $options Readable by middleware as the "route_options" attribute.
     * @param list<callable|class-string> $middleware Only for this route.
     */
    public function websocket(
        string $path,
        ?callable $handler = null,
        ?callable $onOpen = null,
        ?callable $onClose = null,
        array $options = [],
        array $middleware = [],
    ): self {
        $this->wsRoutes[] = [
            'path' => self::join($this->prefix, $path),
            'message' => $handler,
            'open' => $onOpen,
            'close' => $onClose,
            'options' => $options,
            'middleware' => [...$this->middleware, ...$middleware],
            'dependencies' => $this->dependencies,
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
            $route['dependencies'] = [...$this->dependencies, ...$route['dependencies']];
            if ($this->responses !== []) {
                $route['options']['responses'] = ($route['options']['responses'] ?? []) + $this->responses;
            }
            $this->routes[] = $route;
        }
        foreach ($router->wsRoutes as $route) {
            $route['path'] = self::join($prefix, $route['path']);
            $route['middleware'] = [...$this->middleware, ...$route['middleware']];
            $route['dependencies'] = [...$this->dependencies, ...$route['dependencies']];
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

    public function getWebSocketRoutes(): array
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

    /** @internal Options of the route that would handle a request. */
    public function preMatch(string $method, string $uri): array
    {
        [$index] = $this->match($method, $uri);
        return $index === null ? [] : $this->routes[$index]['options'];
    }

    /**
     * The path of a named route. Parameters that are not in the path become the query string.
     *
     * @param array<string, scalar|\Stringable|\BackedEnum|array> $params
     */
    public function url(string $name, array $params = []): string
    {
        $route = array_find($this->routes, static fn(array $route) => $route['name'] === $name)
            ?? throw new \InvalidArgumentException("No route is named '$name'.");

        // The longest variant that has all its parameters: optional segments come last.
        foreach (array_reverse(new Std()->parse($route['path'])) as $variant) {
            $path = '';
            $query = $params;
            foreach ($variant as $part) {
                if (is_string($part)) {
                    $path .= $part;
                    continue;
                }
                [$key, $regex] = $part;
                if (!isset($params[$key])) {
                    $missing = $key;
                    continue 2;
                }
                $value = (string) ($params[$key] instanceof \BackedEnum ? $params[$key]->value : $params[$key]);
                if (preg_match("~^(?:$regex)$~D", $value) !== 1) {
                    throw new \InvalidArgumentException("'$value' does not fit {{$key}} in the path of '$name'.");
                }
                // Only a pattern that allows slashes gets here with one.
                $path .= str_replace('%2F', '/', rawurlencode($value));
                unset($query[$key]);
            }

            return $path . ($query === [] ? '' : '?' . http_build_query($query, encoding_type: PHP_QUERY_RFC3986));
        }

        throw new \InvalidArgumentException("The path of '$name' needs a value for {{$missing}}.");
    }

    /**
     * Build the dispatchers. Rejects paths that conflict.
     *
     * @internal
     */
    public function boot(): void
    {
        $names = array_count_values(array_filter(array_column($this->routes, 'name'), is_string(...)));
        if (($twice = array_search(true, array_map(static fn(int $count) => $count > 1, $names), true)) !== false) {
            throw new \LogicException("Two routes are named '$twice'.");
        }
        [$this->dispatcher, $this->patterns] = self::compile($this->routes);
        [$this->wsDispatcher, $this->wsPatterns] = self::compile($this->wsRoutes);
    }

    /**
     * @internal
     * @return array{?int, array<string, string>, list<string>, ?string} Route index, path parameters,
     *     allowed methods, and the path to redirect to if only the trailing slash is wrong.
     */
    public function match(string $method, string $path): array
    {
        $this->dispatcher ?? $this->boot();

        return self::dispatch($this->dispatcher, $this->patterns, $method, $path);
    }

    /**
     * @internal
     * @return array{?int, array<string, string>, list<string>, ?string}
     */
    public function matchWebSocket(string $path): array
    {
        $this->wsDispatcher ?? $this->boot();

        return self::dispatch($this->wsDispatcher, $this->wsPatterns, 'GET', $path);
    }

    private static function compile(array $routes): array
    {
        $patterns = [];
        $dispatcher = simpleDispatcher(static function (RouteCollector $collector) use ($routes, &$patterns) {
            foreach ($routes as $index => $route) {
                $collector->addRoute($route['method'] ?? 'GET', $route['path'], $index);
                $patterns[$index] = [];
                foreach (new Std()->parse($route['path']) as $variant) {
                    foreach (array_filter($variant, is_array(...)) as [$name, $regex]) {
                        $patterns[$index][$name] = "~^(?:$regex)$~D";
                    }
                }
            }
        });

        return [$dispatcher, $patterns];
    }

    private static function dispatch(Dispatcher $dispatcher, array $patterns, string $method, string $path): array
    {
        $result = $dispatcher->dispatch($method, $path);

        if ($result[0] === Dispatcher::FOUND) {
            $params = $result[2];
            foreach ($params as $name => $value) {
                if (str_contains($value, '%')) {
                    // The pattern was matched against "%2e%2e%2f", but the handler gets "../".
                    $value = $params[$name] = rawurldecode($value);
                    if (str_contains($value, "\0") || preg_match($patterns[$result[1]][$name], $value) !== 1) {
                        return [null, [], [], null];
                    }
                }
            }
            return [$result[1], $params, [], null];
        }
        if ($result[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            return [null, [], $result[1], null];
        }

        // Browsers take "//host" and "/\\host" for another site.
        if ($path !== '/' && preg_match('~^/[\x00-\x20/\\\\]~', $path) !== 1) {
            $other = str_ends_with($path, '/') ? substr($path, 0, -1) : "$path/";
            if ($dispatcher->dispatch($method, $other)[0] === Dispatcher::FOUND) {
                return [null, [], [], $other];
            }
        }

        return [null, [], [], null];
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
