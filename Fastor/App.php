<?php

declare(strict_types=1);

namespace Fastor;

use Dotenv\Dotenv;
use Fastor\DependencyInjection\Container;
use Fastor\DependencyInjection\Definition;
use Fastor\Http\Json;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Http\StaticFiles;
use Fastor\Logging\Logger;
use Fastor\OpenApi\OpenApiGenerator;
use Fastor\OpenApi\SwaggerUi;
use Fastor\Routing\HttpVerbs;
use Fastor\Routing\ParameterCompiler;
use Fastor\Routing\ParameterResolver;
use Fastor\Runtime\Engine;
use Fastor\Runtime\ServerRunner;
use Fastor\Validation\Mapper;
use Fastor\WebSocket\Hub;
use Psr\Log\LoggerInterface;

/**
 *     $app = new App(title: 'My API');
 *     $app->get('/hello/{name}', fn(string $name) => ['hello' => $name]);
 *     $app->run();
 *
 * This class is only the public face: Kernel handles requests, ServerRunner
 * runs the server, and Container creates dependencies.
 */
final class App
{
    use HttpVerbs;

    private static ?App $instance = null;
    private static bool $serverDisabled = false;

    private readonly Router $router;
    private readonly Container $container;
    private readonly ParameterCompiler $compiler;
    private readonly Kernel $kernel;
    private readonly LoggerInterface $logger;
    private readonly string $env;
    private readonly \Closure $createRunner;
    private readonly Mapper $mapper;
    private readonly int $maxBodySize;
    private ?ServerRunner $runner = null;
    private ?Hub $testHub = null;
    private bool $running = false;
    private ?string $openApi = null;
    /** @var list<callable> */
    private array $startup = [];
    /** @var list<callable> */
    private array $shutdown = [];

    /**
     * @param bool|null $docs Serve the documentation. Default: only in development.
     * @param bool|null $debug Show the messages of unexpected exceptions to clients. Default: only in development.
     * @param int|null $workers Worker processes. Default: FASTOR_WORKERS, or one per CPU core.
     * @param int $maxMemory Megabytes a worker may keep using before it is replaced. 0 to turn it off.
     * @param int $maxBodySize Largest request body and WebSocket message, in bytes. 413 or a closed connection above it.
     * @param int $idleTimeout Seconds after which a client that sends nothing is disconnected. 0 to turn it off.
     * @param list<string>|null $webSocketOrigins Websites that may connect, such as "https://example.com", or "*" for all.
     *     Default: only the website on the same host.
     * @param LoggerInterface|null $logger Default: JSON lines on stdout.
     * @param bool $accessLog Log every request. Errors are always logged.
     * @param array<string, mixed> $settings Passed to OpenSwoole\Server::set(), over the defaults.
     * @param array<string, mixed> $openapi Added to the OpenAPI document: ['servers' => [...], 'info' => ['contact' => [...]]]
     */
    public function __construct(
        private readonly string $title = 'Fastor API',
        private readonly string $version = '0.1.0',
        private readonly string $description = '',
        ?bool $docs = null,
        private readonly string $docsUrl = '/docs',
        private readonly string $openapiUrl = '/openapi.json',
        ?bool $debug = null,
        ?int $workers = null,
        int $maxMemory = 256,
        int $maxBodySize = 2 * 1024 * 1024,
        int $idleTimeout = 60,
        ?array $webSocketOrigins = null,
        ?LoggerInterface $logger = null,
        bool $accessLog = true,
        array $settings = [],
        private readonly array $openapi = [],
    ) {
        // Next to main.php, wherever it was started from.
        $directory = dirname((string) realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (is_file("$directory/.env")) {
            Dotenv::createImmutable($directory)->load();
        }
        $this->env = (string) env('FASTOR_ENV', 'production');
        $this->logger = $logger ?? new Logger();

        $mapper = $this->mapper = new Mapper();
        $this->maxBodySize = $maxBodySize;
        $this->router = new Router();
        $this->container = new Container();
        $this->compiler = new ParameterCompiler($this->container);
        $resolver = new ParameterResolver($this, $this->container, $mapper);
        $this->container->connect($this->compiler, $resolver);
        $this->container->set(LoggerInterface::class, $this->logger);
        $this->kernel = new Kernel(
            $this->router,
            $this->container,
            $this->compiler,
            $resolver,
            $mapper,
            $this->logger,
            $debug ?? $this->isDev(),
            $accessLog,
            $webSocketOrigins,
        );
        $this->createRunner = fn() => new ServerRunner(
            $this,
            $this->kernel,
            $this->logger,
            self::number('workers', $workers ?? env('FASTOR_WORKERS'), Engine::cpuCount(), PHP_INT_MAX),
            $maxMemory,
            $maxBodySize,
            $idleTimeout,
            $settings,
        );

        if ($docs ?? $this->isDev()) {
            $this->registerDocRoutes();
        }
        self::$instance = $this;
    }

    /** The app created last. Creates one with default settings if there is none. */
    public static function getInstance(): App
    {
        return self::$instance ?? new self();
    }

    /** @internal */
    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function isDev(): bool
    {
        return $this->env === 'development' || $this->env === 'dev';
    }

    public function router(): Router
    {
        return $this->router;
    }

    /** @param callable|class-string $middleware fn(Request $request, callable $next): mixed. Also runs for WebSocket handshakes. */
    public function addMiddleware(callable|string $middleware): self
    {
        $this->kernel->addMiddleware($middleware);
        return $this;
    }

    /**
     * Turn an exception into a response. The handler receives the exception and
     * the request. Unless it sets a status, that is 500.
     *
     * @param class-string<\Throwable> $class Also for its subclasses, if they have no handler themselves.
     */
    public function exceptionHandler(string $class, callable $handler): self
    {
        $this->kernel->addExceptionHandler($class, $handler);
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
    public function provide(string $name, ?callable $factory = null): self
    {
        $this->container->register($name, new Definition($factory, $factory === null ? $name : null, shared: false));
        return $this->changed();
    }

    /**
     * Register a dependency that is created once per worker and shared by all
     * requests. Not for database connections: see Runtime\Pool.
     *
     * @param callable|null $factory Can be left out for a class that needs no setting up.
     */
    public function singleton(string $name, ?callable $factory = null): self
    {
        if ($factory !== null && new \ReflectionFunction($factory(...))->isGenerator()) {
            throw new \LogicException("Singleton '$name' cannot use yield, because it is never released. Register it with provide().");
        }
        $this->container->register($name, new Definition($factory, $factory === null ? $name : null, shared: true));
        return $this->changed();
    }

    /**
     * Fill a class from environment variables or .env, and use it as a dependency.
     * $databaseUrl is DATABASE_URL, and arrays are separated by commas. What is
     * missing or invalid stops the start.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param string $prefix "APP_" for APP_DATABASE_URL.
     * @return T
     */
    public function settings(string $class, string $prefix = ''): object
    {
        $settings = Settings::load($class, $prefix, $this->mapper);
        $this->setDependency($class, $settings);

        return $settings;
    }

    /** The path of a named route. @see Router::url() */
    public function url(string $name, array $params = []): string
    {
        return $this->router->url($name, $params);
    }

    /** Use an existing object as a dependency. */
    public function setDependency(string $name, mixed $instance): self
    {
        $this->container->set($name, $instance);
        return $this->changed();
    }

    /**
     * Replace a dependency in a test. resetOverrides() brings the original back.
     *
     * @param string|\Closure $dependency Its name, or the function in #[Depends(...)], like current_user(...)
     */
    public function override(string|\Closure $dependency, callable $factory): self
    {
        $id = $dependency instanceof \Closure ? $this->compiler->dependencyId($dependency) : $dependency;
        $this->container->override($id, new Definition($factory, null, shared: false));
        return $this->changed();
    }

    public function resetOverrides(): self
    {
        $this->container->resetOverrides();
        return $this->changed();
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
        array $responses = [],
        ?string $name = null,
        ?string $description = null,
        bool $deprecated = false,
        array $dependencies = [],
    ): self {
        $this->router->addRoute($method, $path, $handler, $options, $response, $status, $tags, $summary, $middleware, $responses, $name, $description, $deprecated, $dependencies);
        return $this->changed();
    }

    /**
     * @see Router::websocket()
     * @param callable|null $handler Called for every message. What it returns is sent to the client.
     * @param callable|null $onOpen Called before the client is connected. Throw an HttpException to refuse it.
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
        $this->router->websocket($path, $handler, $onOpen, $onClose, $options, $middleware);
        return $this->changed();
    }

    public function include(Router $router, string $prefix = ''): self
    {
        $this->router->includeRouter($router, $prefix);
        return $this->changed();
    }

    /**
     * Analyze all routes and dependencies. Mistakes surface here, at startup,
     * and not when a user hits the route.
     */
    public function boot(): void
    {
        $this->kernel->boot();
    }

    /** Start the server. Does not return until it is stopped. */
    public function run(?string $host = null, ?int $port = null): void
    {
        $this->boot();
        if (self::$serverDisabled) {
            return;
        }
        $host ??= (string) env('FASTOR_HOST', $this->isDev() ? '127.0.0.1' : '0.0.0.0');
        $port = self::number('port', $port ?? env('PORT'), 8000, 65535);

        $this->runner = ($this->createRunner)();
        $this->running = true;
        $this->runner->run($host, $port, $this->router->getWebSocketRoutes() !== []);
    }

    /** @internal Handle a request without a server. See Testing\TestClient. */
    public function handle(Request $request, Response $response): void
    {
        $this->kernel->handle($request, $response);
    }

    /** @internal */
    public function hub(): ?Hub
    {
        return $this->runner?->hub() ?? $this->testHub;
    }

    /** @internal For WebSockets in tests. */
    public function connectHub(object $server): Hub
    {
        return $this->testHub = new Hub($this->kernel, $server, $this->maxBodySize);
    }

    /** @internal Called in every worker. */
    public function startup(): void
    {
        // What was created before the fork, such as a connection, would be shared by all workers.
        $this->container->forget();
        foreach ($this->startup as $callback) {
            $callback($this);
        }
    }

    /** @internal */
    public function shutdown(): void
    {
        foreach ($this->shutdown as $callback) {
            $callback($this);
        }
    }

    /**
     * Load a main.php without starting its server.
     *
     * @internal
     */
    public static function load(string $file): self
    {
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $_SERVER['SCRIPT_FILENAME'] = $file;
        self::$serverDisabled = true;
        self::$instance = null;
        try {
            (static function () {
                require func_get_arg(0);
            })($file);
        } finally {
            $_SERVER['SCRIPT_FILENAME'] = $script;
            self::$serverDisabled = false;
        }

        return self::$instance ?? throw new \LogicException("$file does not create an App");
    }

    /** A typo must not become 0, which the server takes for "any free port". */
    private static function number(string $name, mixed $value, int $default, int $max): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($number === false) {
            throw new \InvalidArgumentException("Invalid $name " . var_export($value, true) . ': expected a number '
                . ($max === PHP_INT_MAX ? 'of at least 1' : "from 1 to $max"));
        }

        return $number;
    }

    private function changed(): self
    {
        $this->kernel->invalidate();
        $this->openApi = null;
        return $this;
    }

    private function registerDocRoutes(): void
    {
        $this->get($this->openapiUrl, function (Response $response) {
            $this->openApi ??= Json::encode(
                new OpenApiGenerator($this->container, $this->title, $this->version, $this->description, $this->openapi)->generate($this->kernel->endpoints())
            );
            return $response->end($this->openApi)->header('Content-Type', 'application/json');
        }, ['hidden' => true]);

        $filesUrl = rtrim($this->docsUrl, '/');
        $this->get(
            $this->docsUrl,
            fn(Response $response) => $response->html(SwaggerUi::html($this->title, $this->openapiUrl, $filesUrl)),
            ['hidden' => true]
        );
        $files = new StaticFiles(SwaggerUi::DIRECTORY, maxAge: 31_536_000);
        foreach (array_keys(SwaggerUi::FILES) as $file) {
            $this->get(
                "$filesUrl/$file",
                static fn(Request $request, Response $response) => $files($request, $response, $file),
                ['hidden' => true]
            );
        }
    }
}
