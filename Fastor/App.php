<?php

declare(strict_types=1);

namespace Fastor;

use Dotenv\Dotenv;
use Fastor\Cache\CacheConfigurator;
use Fastor\Exceptions\HttpException;
use Fastor\Exceptions\ValidationException;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Logging\Logger;
use Fastor\Middleware\MiddlewareStack;
use Fastor\Routing\Endpoint;
use Fastor\Routing\HttpVerbs;
use Fastor\Runtime\Context;
use Fastor\Runtime\Engine;
use Fastor\Testing\RawResponse;
use Fastor\Validation\Mapper;
use Fastor\WebSocket\Hub;
use Psr\SimpleCache\CacheInterface as Psr16CacheInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 *     $app = new App(title: 'My API');
 *     $app->get('/hello/{name}', fn(string $name) => ['hello' => $name]);
 *     $app->run();
 */
class App
{
    use HttpVerbs;

    /** How often a worker looks at its memory usage, in requests. */
    private const int MEMORY_CHECK_INTERVAL = 500;

    private static ?App $instance = null;

    private readonly Router $router;
    private readonly Mapper $mapper;
    private readonly ParameterResolver $resolver;
    private readonly Container $container;
    private ?Psr16CacheInterface $cache = null;
    private ?object $server = null;
    private bool $enableHttp = true;
    private bool $enableWs = true;
    private bool $enableLogging = true;
    private bool $debug;
    private bool $running = false;
    private string $env;
    private ?string $configuredHost = null;
    private ?int $configuredPort = null;

    /** @var list<callable|string> */
    private array $globalMiddleware = [];
    /** @var array<class-string<\Throwable>, callable> */
    private array $exceptionHandlers = [];
    /** @var list<callable> */
    private array $startup = [];
    /** @var list<callable> */
    private array $shutdown = [];

    // Built by boot() from the above, and dropped when something is added.
    /** @var list<Endpoint>|null */
    private ?array $endpoints = null;
    private ?\Closure $pipeline = null;
    private ?string $openApi = null;

    // State of a worker.
    private bool $ready = true;
    private int $requests = 0;
    private int $memoryLimit = PHP_INT_MAX;

    /**
     * @param string|null $docsUrl Path of the Swagger UI, null to turn it off.
     * @param string|null $openapiUrl Path of the OpenAPI document, null to turn both off.
     * @param bool|null $debug Show the messages of unexpected exceptions to clients. Default: only in development.
     * @param int|null $workers Worker processes. Default: FASTOR_WORKERS, or one per CPU core.
     * @param int $maxMemory Megabytes a worker may keep using before it is replaced. 0 to turn it off.
     * @param array<string, mixed> $settings Passed to OpenSwoole\Server::set(), after the defaults.
     */
    public function __construct(
        private readonly string $title = 'Fastor API',
        private readonly string $version = '0.1.0',
        private readonly string $description = '',
        private readonly ?string $docsUrl = '/docs',
        private readonly ?string $openapiUrl = '/openapi.json',
        ?bool $debug = null,
        private readonly ?int $workers = null,
        private readonly int $maxMemory = 256,
        private readonly array $settings = [],
    ) {
        if (is_file('.env')) {
            Dotenv::createImmutable((string) getcwd())->safeLoad();
        }
        $this->env = (string) env('FASTOR_ENV', 'production');
        $this->debug = $debug ?? $this->isDev();

        $this->router = new Router();
        $this->mapper = new Mapper();
        $this->resolver = new ParameterResolver($this->mapper, $this);
        $this->container = $this->resolver->container();
        $this->registerDocRoutes();

        self::$instance = $this;
    }

    /** The app created last. Creates one with default settings if there is none. */
    public static function getInstance(): App
    {
        return self::$instance ?? new self();
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    /** Host and port to use when run() is called without them. */
    public function configure(?string $host = null, ?int $port = null): self
    {
        $this->configuredHost = $host;
        $this->configuredPort = $port;
        return $this;
    }

    public function isDev(): bool
    {
        return $this->env === 'development' || $this->env === 'dev';
    }

    public function router(): Router
    {
        return $this->router;
    }

    /** The running OpenSwoole or Swoole server, null before run(). */
    public function server(): ?object
    {
        return $this->server;
    }

    /** @param callable|class-string $middleware fn(Request $request, callable $next): mixed */
    public function addMiddleware(callable|string $middleware): self
    {
        $this->globalMiddleware[] = $middleware;
        return $this->changed();
    }

    /**
     * Turn an exception into a response. The handler receives the exception and the request.
     *
     * @param class-string<\Throwable> $class Also handles its subclasses.
     */
    public function exceptionHandler(string $class, callable $handler): self
    {
        $this->exceptionHandlers[$class] = $handler;
        return $this;
    }

    /** Run something in every worker before it handles requests. */
    public function onStartup(callable $callback): self
    {
        $this->startup[] = $callback;
        return $this;
    }

    /** Run something in every worker when it stops. */
    public function onShutdown(callable $callback): self
    {
        $this->shutdown[] = $callback;
        return $this;
    }

    public function disableHttp(): self
    {
        $this->enableHttp = false;
        return $this;
    }

    public function disableWs(): self
    {
        $this->enableWs = false;
        return $this;
    }

    public function disableLogging(): self
    {
        $this->enableLogging = false;
        Logger::disable();
        return $this;
    }

    public function enableDebug(): self
    {
        $this->debug = true;
        return $this;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function useCache(AdapterInterface $adapter): self
    {
        $this->cache = new Psr16Cache($adapter);
        return $this;
    }

    public function useFileCache(string $directory = 'cache'): self
    {
        return $this->useCache(new FilesystemAdapter('', 0, $directory));
    }

    public function useRedisCache(string $dsn = 'redis://localhost'): self
    {
        return $this->useCache(new RedisAdapter(RedisAdapter::createConnection($dsn)));
    }

    public function cache(): CacheConfigurator
    {
        return new CacheConfigurator($this);
    }

    /** Cache for the application. Files by default, created on first use. */
    public function getCache(): Psr16CacheInterface
    {
        if ($this->cache === null) {
            $this->useFileCache();
        }
        return $this->cache;
    }

    public function getMapper(): Mapper
    {
        return $this->mapper;
    }

    /**
     * Register a dependency that is created for every request that uses it.
     * Use yield instead of return to run code when the request is done:
     *
     *     $app->provide(Session::class, function (Request $request) {
     *         $session = Session::open($request->cookie('sid'));
     *         yield $session;
     *         $session->save();
     *     });
     */
    public function provide(string $name, callable $factory): self
    {
        $this->container->register($name, $factory, shared: false);
        return $this->changed();
    }

    /**
     * Register a dependency that is created once per worker and shared by all
     * requests. Never use it for a database connection: see Runtime\Pool.
     */
    public function singleton(string $name, callable $factory): self
    {
        if (new \ReflectionFunction($factory(...))->isGenerator()) {
            throw new \LogicException("Singleton '$name' cannot use yield, because it is never released. Register it with provide().");
        }
        $this->container->register($name, $factory, shared: true);
        return $this->changed();
    }

    /**
     * Register a dependency and derive its lifetime: provide() when the factory
     * takes parameters or yields, singleton() when it does not.
     */
    public function registerDependency(string $name, callable $factory): self
    {
        $reflection = new \ReflectionFunction($factory(...));

        return $reflection->getNumberOfParameters() > 0 || $reflection->isGenerator()
            ? $this->provide($name, $factory)
            : $this->singleton($name, $factory);
    }

    public function getFactory(string $name): ?callable
    {
        return $this->container->factory($name);
    }

    public function getDependency(string $name): mixed
    {
        return $this->container->instance($name);
    }

    /** Use an existing object. Also replaces a registered dependency, for example in tests. */
    public function setDependency(string $name, mixed $instance): void
    {
        $this->container->set($name, $instance);
        $this->changed();
    }

    /**
     * @template T of object
     * @param class-string<T>|string $name
     * @return ($name is class-string<T> ? T : mixed)
     */
    public function resolve(string $name): mixed
    {
        return $this->container->get($name);
    }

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
        $this->router->addRoute($method, $path, $handler, $options, $response, $status, $tags, $summary, $middleware);
        return $this->changed();
    }

    /**
     * Handle WebSocket clients that connect to $path. Handlers take the same
     * parameters as routes, plus Frame and Connection. What they return is sent
     * to the client.
     *
     * @param callable|null $handler Called for every message.
     * @param callable|null $onOpen Called when a client connects. Throw an HttpException to refuse it.
     */
    public function websocket(string $path, ?callable $handler = null, ?callable $onOpen = null, ?callable $onClose = null): self
    {
        $this->router->addWsRoute($path, $handler, $onOpen, $onClose);
        return $this;
    }

    public function include(Router $router, string $prefix = ''): self
    {
        $this->router->includeRouter($router, $prefix);
        return $this->changed();
    }

    /**
     * "Boutique Importer" - recursively loads PHP files in a directory.
     * If a file returns an array of classes, it treats them as entities and syncs them.
     */
    public function mount(string $directory, string $prefix = ''): void
    {
        $directory = rtrim($directory, '/');
        if (!is_dir($directory)) return;

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $this->includeFile($file->getPathname(), $prefix);
            }
        }
    }

    private function includeFile(string $file, string $prefix = ''): mixed
    {
        // Inject $app into the included file scope
        $app = $this;
        $params = [$app, $prefix];
        
        $result = include $file;

        if (is_callable($result)) {
            return $result($this, ...$params);
        }

        return $result;
    }

    /**
     * Analyze all routes. Mistakes such as a dependency that does not exist
     * surface here, at startup, and not when a user hits the route.
     */
    public function boot(): void
    {
        if ($this->endpoints !== null) {
            return;
        }

        $endpoints = [];
        $handlers = [];
        foreach ($this->router->getRoutes() as $index => $route) {
            $endpoint = $endpoints[$index] = new Endpoint(
                $route['method'],
                $route['path'],
                $route['handler'],
                $route['options'],
                $this->resolver,
                $this->mapper,
            );
            $endpoint->warmup();
            $handlers[$index] = $this->wrap($route['middleware'], $endpoint->call(...));
        }
        // Builds the dispatcher, which rejects conflicting paths.
        $this->router->match('GET', '/');

        $this->pipeline = $this->wrap($this->globalMiddleware, static function (Request $request) use ($handlers) {
            $scope = $request->scope;
            if ($scope->route >= 0) {
                return $handlers[$scope->route]($request);
            }
            throw $scope->allowedMethods === null
                ? new HttpException(404, 'Not Found')
                : new HttpException(405, 'Method Not Allowed', headers: ['Allow' => implode(', ', $scope->allowedMethods)]);
        });
        $this->endpoints = $endpoints;
    }

    /** Handle a request without a server, for tests. */
    public function handleVirtualRequest(Request $request): Response
    {
        $response = new Response(new RawResponse());
        $this->handleRequest($request, $response);

        return $response;
    }

    public function run(?string $host = null, ?int $port = null, string $mode = 'http'): void
    {
        $host ??= $this->configuredHost ?? (string) env('FASTOR_HOST', '0.0.0.0');
        $port ??= $this->configuredPort ?? (int) env('PORT', 8000);

        $this->boot();
        $hub = $this->enableWs && $this->router->getWsRoutes() !== [] ? $this->createHub() : null;

        $this->server = $server = Engine::createServer($host, $port, $hub !== null);
        $server->set($this->settings + [
            'worker_num' => $this->workers ?? (int) env('FASTOR_WORKERS', Engine::cpuCount()),
            'enable_coroutine' => true,
            // Safety net for leaks that $maxMemory does not see, such as those of extensions.
            'max_request' => 1_000_000,
            // Let running requests finish when a worker is replaced or stopped.
            'reload_async' => true,
            'max_wait_time' => 10,
            'package_max_length' => 10 * 1024 * 1024,
        ]);

        $server->on('Start', function () use ($host, $port, $hub) {
            $protocols = implode(' & ', array_keys(array_filter(['HTTP' => $this->enableHttp, 'WS' => $hub !== null])));
            echo "Fastor server [$protocols] started at http://$host:$port\n";
        });
        $server->on('WorkerStart', $this->startWorker(...));
        $server->on('WorkerStop', function () use ($hub) {
            $hub?->closeAll();
            foreach ($this->shutdown as $callback) {
                $callback($this);
            }
        });

        $server->on('Request', function (object $rawRequest, object $rawResponse) {
            if (!$this->enableHttp) {
                $rawResponse->status(404);
                $rawResponse->end();
                return;
            }
            $this->waitUntilReady();
            $this->handleRequest(new Request($rawRequest), new Response($rawResponse));
            $this->watchMemory();
        });

        if ($hub !== null) {
            $server->on('Open', function (object $server, object $rawRequest) use ($hub) {
                $this->waitUntilReady();
                $hub->open($server, $rawRequest);
            });
            $server->on('Message', function (object $server, object $frame) use ($hub) {
                $hub->message($server, $frame);
                $this->watchMemory();
            });
            $server->on('Close', static fn(object $server, int $fd) => $hub->close($fd));
        }

        $this->running = true;
        if ($server->start() === false) {
            throw new \RuntimeException("The server could not start on $host:$port");
        }
    }

    private function handleRequest(Request $request, Response $response): void
    {
        $started = hrtime(true);
        $scope = $request->scope;
        $scope->response = $response;
        Context::set($request);

        try {
            $this->boot();
            [$index, $scope->pathParams, $allowed] = $this->router->match($request->method(), $request->uri());
            $scope->route = $index ?? -1;
            $scope->allowedMethods = $allowed === [] ? null : $allowed;
            $request->setAttribute('route_options', $index === null ? [] : $this->endpoints[$index]->options);

            $response = ($this->pipeline)($request);

            // Finish dependencies first, so that a failing commit is still an error for
            // the client. Only streams may need them while the response is being sent.
            if (!$response->isStream() && ($failure = $scope->close()) !== null) {
                $response = $this->errorResponse($failure, $request);
            }
            $response->send();
        } catch (\Throwable $e) {
            $scope->error ??= $e;
            $this->logException($e);
            // Without this the client would wait forever. Does nothing if the response was started.
            $response->status(500)->json(['error' => 'Internal Server Error', 'code' => 500])->send();
        } finally {
            if (($failure = $scope->close()) !== null) {
                $this->logException($failure);
            }
            if ($this->enableLogging) {
                Logger::info(sprintf(
                    '%s %s %d %.1fms',
                    $request->method(),
                    $request->uri(),
                    $response->getStatusCode(),
                    (hrtime(true) - $started) / 1e6
                ));
            }
            $scope->tasks?->run();

            // The request, its response and what they hold refer to each other. Break
            // the cycle, so all of it is freed now and not at some later GC run.
            $scope->tasks = null;
            $scope->error = null;
            $scope->response = null;
            $request->attributes = [];
            Context::set(null);
        }
    }

    /** @param list<callable|string> $middleware */
    private function wrap(array $middleware, callable $core): \Closure
    {
        $stack = new MiddlewareStack();
        foreach ($middleware as $item) {
            if (is_string($item) && !is_callable($item)) {
                $this->container->has($item) || $this->container->parameters($item);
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
        $response = $request->scope->response;

        foreach ($this->exceptionHandlers as $class => $handler) {
            if ($e instanceof $class) {
                try {
                    $result = $handler($e, $request);
                    return $result instanceof Response ? $result : $response->json($result);
                } catch (\Throwable $e) {
                    break; // Treat the new exception like any other.
                }
            }
        }

        if ($e instanceof HttpException) {
            foreach ($e->getHeaders() as $key => $value) {
                $response->header($key, $value);
            }
            return $response->status($e->getCode())->json([
                'error' => $e->getDetail() ?? $e->getMessage(),
                'code' => $e->getCode(),
            ]);
        }
        if ($e instanceof ValidationException) {
            return $response->status(422)->json(['error' => 'Validation Failed', 'details' => $e->getErrors()]);
        }

        $this->logException($e);

        return $response->status(500)->json([
            'error' => 'Internal Server Error',
            'message' => $this->debug ? mb_scrub($e->getMessage()) : null,
        ]);
    }

    private function logException(\Throwable $e): void
    {
        if ($this->enableLogging) {
            Logger::error('Uncaught Exception: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }
    }

    private function createHub(): Hub
    {
        $routes = [];
        foreach ($this->router->getWsRoutes() as $route) {
            $routes[] = array_map(
                fn(?callable $handler) => $handler === null
                    ? null
                    : new Endpoint('WS', $route['path'], $handler, [], $this->resolver, $this->mapper),
                ['open' => $route['open'], 'message' => $route['message'], 'close' => $route['close']]
            );
        }

        return new Hub($this->router, $routes);
    }

    private function startWorker(): void
    {
        $this->ready = false;
        $this->container->forget();
        Engine::enableHooks();

        if ($this->maxMemory > 0) {
            // Stay well below memory_limit: reaching that kills all requests of the worker.
            $limit = ini_parse_quantity((string) ini_get('memory_limit'));
            $this->memoryLimit = (int) min($this->maxMemory * 1024 * 1024, $limit > 0 ? $limit * 0.8 : PHP_INT_MAX);
        }

        try {
            foreach ($this->startup as $callback) {
                $callback($this);
            }
            $this->ready = true;
        } catch (\Throwable $e) {
            fwrite(STDERR, "Startup failed: $e\n");
            $this->server->shutdown();
        }
    }

    /** Startup callbacks may wait for I/O, while the first requests already arrive. */
    private function waitUntilReady(): void
    {
        while (!$this->ready) {
            usleep(1000); // Hooked: only this coroutine waits.
        }
    }

    /** Replace this worker when its memory keeps growing, after its running requests are done. */
    private function watchMemory(): void
    {
        if (++$this->requests % self::MEMORY_CHECK_INTERVAL !== 0 || memory_get_usage() < $this->memoryLimit) {
            return;
        }
        gc_collect_cycles();
        if (memory_get_usage() >= $this->memoryLimit) {
            Logger::warning(sprintf('Worker uses %d MB and will be replaced', memory_get_usage() >> 20));
            $this->memoryLimit = PHP_INT_MAX;
            $this->server->stop($this->server->worker_id, true);
        }
    }

    private function changed(): self
    {
        $this->endpoints = null;
        $this->openApi = null;
        return $this;
    }

    private function registerDocRoutes(): void
    {
        if ($this->openapiUrl === null) {
            return;
        }

        $this->get($this->openapiUrl, function (Response $response) {
            $this->openApi ??= Http\Json::encode(
                new OpenApiGenerator($this->container, $this->title, $this->version, $this->description)->generate($this->endpoints)
            );
            return $response->end($this->openApi)->header('Content-Type', 'application/json');
        }, ['hidden' => true]);

        if ($this->docsUrl !== null) {
            $this->get($this->docsUrl, fn(Response $response) => $response->html($this->getSwaggerHtml()), ['hidden' => true]);
        }
    }

    private function getSwaggerHtml(): string
    {
        $title = htmlspecialchars($this->title);
        $url = json_encode($this->openapiUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>$title</title>
    <link rel="stylesheet" type="text/css" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css" >
    <style>
      html { box-sizing: border-box; overflow: -moz-scrollbars-vertical; overflow-y: scroll; }
      *, *:before, *:after { box-sizing: inherit; }
      body { margin:0; background: #fafafa; }
    </style>
</head>
<body>
    <div id="swagger-ui"></div>
    <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"> </script>
    <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-standalone-preset.js"> </script>
    <script>
    window.onload = function() {
      const ui = SwaggerUIBundle({
        url: $url,
        dom_id: '#swagger-ui',
        deepLinking: true,
        presets: [
          SwaggerUIBundle.presets.apis,
          SwaggerUIStandalonePreset
        ],
        plugins: [
          SwaggerUIBundle.plugins.DownloadUrl
        ],
        layout: "StandaloneLayout"
      });
      window.ui = ui;
    };
    </script>
</body>
</html>
HTML;
    }
}
