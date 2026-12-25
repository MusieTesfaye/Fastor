<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Http\Request;
use Fastor\Routing\Parameter;
use Fastor\Runtime\Context;

/**
 * Resolves dependencies with one of two lifetimes:
 *
 *  - singleton: created once per worker. Must not hold anything of a request.
 *  - request:   created once per request, released when the request ends.
 *
 * Unregistered classes are autowired. They are singletons, unless they need a
 * request-scoped dependency: then they are request-scoped as well, so one
 * user's data can never stay behind in a shared object.
 */
final class Container
{
    /** @var array<string, array{factory: ?callable, class: ?class-string, shared: bool, params: ?list<Parameter>}> */
    private array $factories = [];
    /** @var array<string, mixed> */
    private array $singletons = [];
    /** @var array<string, true> Singletons set by hand rather than created here. */
    private array $fixed = [];
    /** @var array<class-string, list<Parameter>> */
    private array $constructors = [];
    /** @var array<class-string, true> */
    private array $analyzing = [];

    public function __construct(private readonly ParameterResolver $resolver) {}

    public function register(string $id, callable $factory, bool $shared): void
    {
        $this->factories[$id] = ['factory' => $factory, 'class' => null, 'shared' => $shared, 'params' => null];
        unset($this->singletons[$id], $this->fixed[$id]);
    }

    /** A dependency whose value is what the __invoke() of a class returns. */
    public function registerInvokable(string $id, string $class): void
    {
        $this->factories[$id] ??= ['factory' => null, 'class' => $class, 'shared' => false, 'params' => null];
    }

    public function set(string $id, mixed $instance): void
    {
        $this->singletons[$id] = $instance;
        $this->fixed[$id] = true;
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || array_key_exists($id, $this->singletons);
    }

    public function factory(string $id): ?callable
    {
        return $this->factories[$id]['factory'] ?? null;
    }

    public function instance(string $id): mixed
    {
        return $this->singletons[$id] ?? null;
    }

    /**
     * Drop what factories created. Workers call this when they start: a
     * connection opened before the fork would be shared by all of them.
     */
    public function forget(): void
    {
        $this->singletons = array_intersect_key($this->singletons, $this->fixed);
    }

    /** @param bool $scoped Set to true when the value belongs to the request. */
    public function get(string $id, ?Request $request = null, bool &$scoped = false): mixed
    {
        if (array_key_exists($id, $this->singletons)) {
            return $this->singletons[$id];
        }

        $request ??= Context::request();
        $scope = $request?->scope;
        if ($scope !== null && array_key_exists($id, $scope->instances)) {
            $scoped = true;
            return $scope->instances[$id];
        }

        $usesRequest = false;
        if (isset($this->factories[$id])) {
            $factory = $this->factories[$id]['factory'] ?? $this->get($this->factories[$id]['class'], $request);
            $value = $factory(...$this->resolver->resolve($this->parameters($id), $request, $usesRequest));
            $shared = $this->factories[$id]['shared'];
            if ($shared && $usesRequest) {
                throw new \LogicException("Singleton '$id' depends on something that belongs to a request. Register it with provide() instead.");
            }
        } else {
            $value = new $id(...$this->resolver->resolve($this->parameters($id), $request, $usesRequest));
            $shared = !$usesRequest;
        }

        if ($shared) {
            // Another coroutine may have finished creating it while this one waited for I/O.
            if (array_key_exists($id, $this->singletons)) {
                return $this->singletons[$id];
            }
            return $this->singletons[$id] = $value;
        }

        $scoped = true;
        if ($value instanceof \Generator) {
            if ($scope === null) {
                throw new \LogicException("Dependency '$id' uses yield, so it is only available inside a request.");
            }
            $generator = $value;
            $value = $generator->current();
            if ($generator->valid()) {
                $scope->generators[] = $generator;
            }
        }
        if ($scope !== null) {
            $scope->instances[$id] = $value;
        }

        return $value;
    }

    /**
     * What a dependency needs, analyzed on first use. Fails when it can never
     * be created, which boot() turns into an error at startup.
     *
     * @return list<Parameter>
     */
    public function parameters(string $id): array
    {
        if (isset($this->factories[$id])) {
            return $this->factories[$id]['params'] ??= $this->resolver->compileFactory(
                $this->factories[$id]['class'] !== null
                    ? new \ReflectionMethod($this->factories[$id]['class'], '__invoke')
                    : new \ReflectionFunction($this->factories[$id]['factory'](...))
            );
        }
        if (isset($this->constructors[$id])) {
            return $this->constructors[$id];
        }

        if (!class_exists($id)) {
            throw new \LogicException(interface_exists($id)
                ? "No dependency is registered for the interface '$id'."
                : "Dependency '$id' is not registered.");
        }
        $class = new \ReflectionClass($id);
        if (!$class->isInstantiable() || $class->isInternal()) {
            throw new \LogicException("Class '$id' cannot be created automatically. Register it with provide() or singleton().");
        }
        if (isset($this->analyzing[$id])) {
            throw new \LogicException('Circular dependency: ' . implode(' -> ', [...array_keys($this->analyzing), $id]));
        }

        $this->analyzing[$id] = true;
        try {
            $constructor = $class->getConstructor();
            $params = $constructor === null ? [] : $this->resolver->compileConstructor($constructor);
            foreach ($params as $param) {
                if ($param->source === Routing\Source::Service) {
                    $this->has($param->key) || $this->parameters($param->key);
                }
            }
        } finally {
            unset($this->analyzing[$id]);
        }

        return $this->constructors[$id] = $params;
    }
}
