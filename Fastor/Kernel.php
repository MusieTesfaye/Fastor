<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\DependencyInjection\Container;
use Fastor\Exceptions\HttpException;
use Fastor\Exceptions\ValidationException;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Middleware\MiddlewareStack;
use Fastor\Routing\Endpoint;
use Fastor\Routing\ParameterCompiler;
use Fastor\Routing\ParameterResolver;
use Fastor\Routing\Source;
use Fastor\Runtime\Context;
use Fastor\Validation\Mapper;
use Fastor\WebSocket\WebSocketRoute;
use Psr\Log\LoggerInterface;

/**
 * Takes a request through middleware, handler, teardown and background tasks.
 * Knows nothing about the server.
 *
 * @internal
 */
final class Kernel
{
    /** @var list<callable|string> */
    private array $middleware = [];
    /** @var array<class-string<\Throwable>, callable> */
    private array $exceptionHandlers = [];

    // Built by boot().
    private bool $booted = false;
    /** @var list<Endpoint> */
    private array $endpoints = [];
    /** @var array<int, \Closure> */
    private array $handlers = [];
    /** @var array<int, \Closure> */
    private array $webSocketHandlers = [];
    private \Closure $pipeline;

    /** @param list<string>|null $webSocketOrigins Null for the same host only. */
    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
        private readonly ParameterCompiler $compiler,
        private readonly ParameterResolver $resolver,
        private readonly Mapper $mapper,
        private readonly LoggerInterface $logger,
        private readonly bool $debug,
        private readonly bool $accessLog,
        private readonly ?array $webSocketOrigins,
    ) {}

    public function addMiddleware(callable|string $middleware): void
    {
        $this->middleware[] = $middleware;
        $this->invalidate();
    }

    public function addExceptionHandler(string $class, callable $handler): void
    {
        $this->exceptionHandlers[$class] = $handler;
    }

    /** Routes or dependencies changed, so analyze them again. */
    public function invalidate(): void
    {
        $this->booted = false;
    }

    /** @return list<Endpoint> */
    public function endpoints(): array
    {
        return $this->endpoints;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->endpoints = $this->handlers = $this->webSocketHandlers = [];
        foreach ($this->router->getRoutes() as $index => $route) {
            $endpoint = $this->endpoint($route['method'], $route['path'], $route['handler'], $route['options'], $route['dependencies'], $route['name']);
            $this->endpoints[$index] = $endpoint;
            $this->handlers[$index] = $this->wrap($route['middleware'], $endpoint->call(...));
        }
        foreach ($this->router->getWebSocketRoutes() as $index => $route) {
            $this->webSocketHandlers[$index] = $this->webSocketHandler($route);
        }
        $this->router->boot();
        $this->container->check();

        $this->pipeline = $this->wrap($this->middleware, static fn(Request $request) => ($request->scope->handler)($request));
        $this->booted = true;
    }

    public function handle(Request $request, Response $response): void
    {
        $started = hrtime(true);
        $scope = $request->scope;
        $scope->response = $response;
        $failed = false;
        Context::set($request);

        try {
            $this->boot();
            $this->route($request);
            $response = ($this->pipeline)($request);
            $failed = $scope->error !== null;

            // Finish dependencies first, so that a failing commit is still an error for
            // the client. Only streams may need them while the response is being sent.
            if (!$response->isStream() && ($failure = $scope->close()) !== null) {
                $failed = true;
                $response = $this->errorResponse($failure, $request);
            }
            $scope->handshake?->commit($response);
            $response->send();
            $scope->handshake?->sent();
        } catch (\Throwable $e) {
            $failed = true;
            $scope->error = $e;
            $this->logger->error('Response failed: ' . $e->getMessage(), ['exception' => $e]);
            // Without this the client would wait forever. Does nothing if the response was started.
            $response->isSent() || $response->reset()->status(500)->json(self::error(500, 'Internal Server Error'))->send();
        } finally {
            if (($failure = $scope->close()) !== null) {
                $failed = true;
                $this->logger->error('Teardown failed: ' . $failure->getMessage(), ['exception' => $failure]);
            }
            if ($this->accessLog) {
                $this->logger->info(sprintf(
                    '%s %s %d %.1fms',
                    $request->method(),
                    $request->uri(),
                    $response->getStatusCode(),
                    (hrtime(true) - $started) / 1e6
                ));
            }
            $this->finish($request, $failed);
        }
    }

    /** Handle a message of an accepted WebSocket client, or that it left. */
    public function handleMessage(Request $request, Endpoint $endpoint): void
    {
        $scope = $request->scope;
        $failed = false;
        Context::set($request);

        try {
            $result = $endpoint->call($request);
            if ($result instanceof \Generator) {
                foreach ($result as $item) {
                    if (!$scope->connection->send($item)) {
                        break; // The client left.
                    }
                }
            } elseif ($result !== null) {
                $scope->connection->send($result);
            }
        } catch (\Throwable $e) {
            $failed = true;
            $scope->error = $e;
            $scope->connection->send($this->describeError($e));
        } finally {
            if (($failure = $scope->close()) !== null) {
                $failed = true;
                $scope->connection->send($this->describeError($failure));
            }
            $this->finish($request, $failed);
        }
    }

    private function endpoint(string $method, string $path, mixed $handler, array $options, array $dependencies = [], ?string $name = null): Endpoint
    {
        $endpoint = new Endpoint($method, $path, $handler, $options, $this->compiler, $this->resolver, $this->container, $this->mapper, $dependencies, $name);
        foreach ([...$endpoint->dependencies, ...$endpoint->params] as $param) {
            if ($param->source === Source::Service || $param->source === Source::Dependency) {
                $this->container->checkOne($param->key);
            }
        }
        $endpoint->warmup();

        return $endpoint;
    }

    private function webSocketHandler(array $route): \Closure
    {
        $dependencies = $route['dependencies'];
        // Dependencies of the router can refuse a client, so they run during the handshake.
        $open = $route['open'] ?? ($dependencies === [] ? null : static function (): void {});
        $open = $open === null ? null : $this->endpoint('WS', $route['path'], $open, $route['options'], $dependencies);
        [$message, $close] = array_map(
            fn(?callable $handler) => $handler === null ? null : $this->endpoint('WS', $route['path'], $handler, $route['options']),
            [$route['message'], $route['close']]
        );

        $webSocket = new WebSocketRoute($message, $close);

        return $this->wrap($route['middleware'], function (Request $request) use ($webSocket, $open) {
            $this->checkOrigin($request);
            $result = $open?->call($request);
            if ($result instanceof Response) {
                return $result; // Refused.
            }
            if ($result !== null) {
                $request->scope->connection->send($result);
            }
            $request->scope->handshake->accept($webSocket);

            return $request->scope->response->status(101)->end();
        });
    }

    /**
     * Browsers let every website open WebSockets to every server, and send the
     * user's cookies along. Only the Origin header tells them apart.
     */
    private function checkOrigin(Request $request): void
    {
        $origin = $request->header('origin');
        if ($origin === null || in_array('*', $this->webSocketOrigins ?? [], true)) {
            return; // Not a browser, or anyone is welcome.
        }
        $allowed = in_array($origin, $this->webSocketOrigins ?? [], true)
            || preg_replace('~^https?://~i', '', $origin) === $request->header('host');
        if (!$allowed) {
            throw new HttpException(403, 'Origin not allowed');
        }
    }

    private function route(Request $request): void
    {
        $scope = $request->scope;
        $isWebSocket = $scope->handshake !== null;
        [$index, $scope->pathParams, $allowed, $canonical] = $isWebSocket
            ? $this->router->matchWebSocket($request->uri())
            : $this->router->match($request->method(), $request->uri());

        if ($index !== null) {
            $scope->handler = $isWebSocket ? $this->webSocketHandlers[$index] : $this->handlers[$index];
            $request->setAttribute('route_options', $isWebSocket
                ? $this->router->getWebSocketRoutes()[$index]['options']
                : $this->endpoints[$index]->options);
            return;
        }

        $request->setAttribute('route_options', []);
        $scope->handler = match (true) {
            // Redirecting, rather than serving both, keeps one path per route: middleware
            // that compares paths would not expect "/admin/" to be "/admin".
            $canonical !== null && !$isWebSocket => static function (Request $request) use ($canonical) {
                $query = $request->swoole()->server['query_string'] ?? '';
                return $request->scope->response->redirect($canonical . ($query === '' ? '' : "?$query"), 308);
            },
            $allowed !== [] => static fn() => throw new HttpException(405, 'Method Not Allowed', headers: ['Allow' => implode(', ', $allowed)]),
            default => static fn() => throw new HttpException(404, 'Not Found'),
        };
    }

    /** @param list<callable|string> $middleware */
    private function wrap(array $middleware, callable $core): \Closure
    {
        $stack = new MiddlewareStack();
        foreach ($middleware as $item) {
            if (is_string($item) && !is_callable($item)) {
                $this->container->checkOne($item);
                $class = $item;
                $item = fn(Request $request, callable $next) => $this->container->get($class, $request)($request, $next);
            }
            $stack->add($item);
        }

        return $stack->compose($core, $this->toResponse(...));
    }

    /** Run a middleware or handler, and turn its result or exception into a response. */
    private function toResponse(callable $step, Request $request): Response
    {
        try {
            $result = $step();
            $response = $request->scope->response;

            return match (true) {
                $result instanceof Response => $result,
                $result === null && $response->hasBody() => $response,
                $result instanceof \Generator => $response->stream($result),
                default => $response->json($result),
            };
        } catch (\Throwable $e) {
            return $this->errorResponse($e, $request);
        }
    }

    private function errorResponse(\Throwable $e, Request $request): Response
    {
        $request->scope->error = $e;
        // What the handler prepared, such as cookies and cache headers, was for a success.
        $response = $request->scope->response->reset();

        $handler = $this->exceptionHandler($e);
        if ($handler !== null) {
            try {
                $result = $handler($e, $request);
                if (!$response->hasStatus()) {
                    $response->status(match (true) {
                        $e instanceof HttpException => $e->getCode(),
                        $e instanceof ValidationException => 422,
                        default => 500,
                    });
                }
                return $result instanceof Response ? $result : $response->json($result);
            } catch (\Throwable $e) {
                $response->reset(); // Treat the new exception like any other.
            }
        }

        if ($e instanceof HttpException) {
            foreach ($e->getHeaders() as $key => $value) {
                $response->header($key, $value);
            }
        }
        $error = $this->describeError($e);

        return $response->status($error['code'])->json($error);
    }

    /** The handler for the class of the exception, or else its closest parent. */
    private function exceptionHandler(\Throwable $e): ?callable
    {
        foreach ([$e::class, ...array_values(class_parents($e)), ...array_values(class_implements($e))] as $class) {
            if (isset($this->exceptionHandlers[$class])) {
                return $this->exceptionHandlers[$class];
            }
        }

        return null;
    }

    /** What the client gets to know. Logs what it does not. */
    private function describeError(\Throwable $e): array
    {
        if ($e instanceof HttpException) {
            return self::error($e->getCode(), $e->getDetail() ?? $e->getMessage());
        }
        if ($e instanceof ValidationException) {
            return self::error(422, 'Validation Failed') + ['details' => $e->getErrors()];
        }

        $this->logger->error('Uncaught exception: ' . $e->getMessage(), ['exception' => $e]);

        // The id finds the log entry.
        return self::error(500, 'Internal Server Error') + ['request_id' => Context::current()?->id()]
            + ($this->debug ? ['message' => $e->getMessage()] : []);
    }

    private static function error(int $code, mixed $error): array
    {
        return ['error' => $error, 'code' => $code];
    }

    private function finish(Request $request, bool $failed): void
    {
        $scope = $request->scope;
        if (!$failed) {
            $scope->tasks?->run($this->logger);
            if (($failure = $scope->close()) !== null) {
                $this->logger->error('Teardown failed: ' . $failure->getMessage(), ['exception' => $failure]);
            }
        }

        // The request, its response and what they hold refer to each other. Break
        // the cycle, so all of it is freed now and not at some later GC run.
        $scope->tasks = null;
        $scope->response = null;
        $scope->handler = null;
        $scope->handshake = null;
        $scope->connection = null;
        $scope->frame = null;
        $request->attributes = [];
        Context::set(null);
    }
}
