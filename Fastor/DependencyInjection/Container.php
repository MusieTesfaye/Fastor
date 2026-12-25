<?php

declare(strict_types=1);

namespace Fastor\DependencyInjection;

use Fastor\Attributes\Singleton;
use Fastor\Http\Request;
use Fastor\Routing\ParameterCompiler;
use Fastor\Routing\ParameterResolver;
use Fastor\Routing\Source;
use Fastor\Runtime\Context;
use Fastor\Runtime\Engine;

/**
 * Creates dependencies. Everything belongs to one request, except what was
 * explicitly declared shared with singleton() or #[Singleton].
 *
 * @internal
 */
final class Container
{
    /** @var array<string, Definition> Registered by the app. */
    private array $definitions = [];
    /** @var array<class-string, Definition> Classes nobody registered. */
    private array $autowired = [];
    /** @var array<string, mixed> Existing objects given to the container. */
    private array $values = [];
    /** @var array<string, mixed> Created singletons. */
    private array $shared = [];
    /** @var array<string, object{coroutine: int, done: ?object}> Singletons being created. */
    private array $creating = [];
    /** @var array<string, bool> Checked dependencies, and whether they need a request. */
    private array $checked = [];
    /** @var array<string, array{?Definition, bool, mixed}> What override() replaced. */
    private array $overridden = [];

    private ParameterCompiler $compiler;
    private ParameterResolver $resolver;

    /** Creating a dependency takes resolving its parameters, which are dependencies again. */
    public function connect(ParameterCompiler $compiler, ParameterResolver $resolver): void
    {
        $this->compiler = $compiler;
        $this->resolver = $resolver;
    }

    public function register(string $id, Definition $definition): void
    {
        $this->definitions[$id] = $definition;
        unset($this->values[$id], $this->shared[$id]);
        $this->invalidate();
    }

    /** Register something found while compiling. Changes nothing about what is known already. */
    public function derive(string $id, Definition $definition): void
    {
        $this->definitions[$id] ??= $definition;
    }

    public function set(string $id, mixed $value): void
    {
        $this->values[$id] = $value;
        $this->invalidate();
    }

    public function override(string $id, Definition $definition): void
    {
        $this->overridden[$id] ??= [$this->definitions[$id] ?? null, array_key_exists($id, $this->values), $this->values[$id] ?? null];
        $this->register($id, $definition);
        $this->shared = []; // Singletons may hold the original.
    }

    public function resetOverrides(): void
    {
        foreach ($this->overridden as $id => [$definition, $hasValue, $value]) {
            unset($this->definitions[$id], $this->values[$id], $this->shared[$id]);
            if ($definition !== null) {
                $this->definitions[$id] = $definition;
            }
            if ($hasValue) {
                $this->values[$id] = $value;
            }
        }
        $this->overridden = [];
        $this->shared = [];
        $this->invalidate();
    }

    /** Only what the app declared: classes that happened to be autowired do not count. */
    public function has(string $id): bool
    {
        return isset($this->definitions[$id]) || array_key_exists($id, $this->values);
    }

    /**
     * Drop created singletons. Workers do this when they start: a connection
     * opened before the fork would be shared by all of them.
     */
    public function forget(): void
    {
        $this->shared = [];
    }

    public function get(string $id, ?Request $request = null): mixed
    {
        if (array_key_exists($id, $this->values)) {
            return $this->values[$id];
        }
        if (array_key_exists($id, $this->shared)) {
            return $this->shared[$id];
        }

        $definition = $this->definition($id);
        if ($definition->shared) {
            return $this->share($id, $definition);
        }

        $request ??= Context::current();
        $scope = $request?->scope;
        if ($scope !== null && array_key_exists($id, $scope->instances)) {
            return $scope->instances[$id];
        }

        $value = $this->create($id, $definition, $request);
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

    /** @return list<\Fastor\Routing\Parameter> */
    public function parameters(string $id): array
    {
        $definition = $this->definition($id);
        if ($definition->params === null) {
            $reflection = $definition->reflection();
            $definition->params = match (true) {
                $reflection === null => [],
                $definition->factory === null && !$definition->invoke => $this->compiler->compileConstructor($reflection),
                default => $this->compiler->compileFactory($reflection),
            };
        }

        return $definition->params;
    }

    /** The object or function registered for an id, for documentation. */
    public function origin(string $id): mixed
    {
        return ($this->definitions[$id] ?? null)?->factory;
    }

    /** Check everything that is registered, so that mistakes stop the boot. */
    public function check(): void
    {
        foreach (array_keys($this->definitions) as $id) {
            $this->checkOne($id);
        }
    }

    /**
     * Check a dependency and all that it needs: does it exist, is there a
     * cycle, and does something shared depend on a request?
     *
     * @param list<string> $path
     * @return bool Whether it needs a request.
     */
    public function checkOne(string $id, array $path = []): bool
    {
        if (array_key_exists($id, $this->values)) {
            return false;
        }
        if (isset($this->checked[$id])) {
            return $this->checked[$id];
        }
        if (in_array($id, $path, true)) {
            throw new \LogicException('Circular dependency: ' . implode(' -> ', [...$path, $id]));
        }
        $path[] = $id;

        $definition = $this->definition($id);
        $needsRequest = null;
        if (!$definition->shared && $definition->factory !== null && $definition->reflection()->isGenerator()) {
            $needsRequest = 'yield';
        }
        if ($definition->invoke && $this->checkOne($definition->class, $path)) {
            $needsRequest = $definition->class;
        }
        foreach ($this->parameters($id) as $param) {
            $isDependency = $param->source === Source::Service || $param->source === Source::Dependency;
            if ($isDependency ? $this->checkOne($param->key, $path) : $param->source->needsRequest()) {
                $needsRequest = "\${$param->name}";
            }
        }
        if ($definition->shared && $needsRequest !== null) {
            throw new \LogicException("Singleton '$id' uses $needsRequest, which belongs to one request. Register it with provide() instead.");
        }

        return $this->checked[$id] = $needsRequest !== null;
    }

    private function definition(string $id): Definition
    {
        if (isset($this->definitions[$id])) {
            return $this->definitions[$id];
        }
        if (isset($this->autowired[$id])) {
            return $this->autowired[$id];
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

        return $this->autowired[$id] = new Definition(null, $id, $class->getAttributes(Singleton::class) !== []);
    }

    private function create(string $id, Definition $definition, ?Request $request): mixed
    {
        $args = $this->resolver->resolve($this->parameters($id), $request);

        return match (true) {
            $definition->factory !== null => ($definition->factory)(...$args),
            $definition->invoke => $this->get($definition->class, $request)(...$args),
            default => new ($definition->class)(...$args),
        };
    }

    /** Create a singleton once, even when several requests ask for it at the same time. */
    private function share(string $id, Definition $definition): mixed
    {
        $coroutine = Engine::coroutineId();
        while (isset($this->creating[$id])) {
            $creation = $this->creating[$id];
            if ($creation->coroutine === $coroutine) {
                throw new \LogicException("Circular dependency: '$id' needs itself.");
            }
            $creation->done ??= Engine::createChannel(1);
            $creation->done->pop();
            if (array_key_exists($id, $this->shared)) {
                return $this->shared[$id];
            }
        }

        $creation = $this->creating[$id] = (object) ['coroutine' => $coroutine, 'done' => null];
        try {
            // Nothing in here may see the current request: the result outlives it.
            return $this->shared[$id] = Context::detached(fn() => $this->create($id, $definition, null));
        } finally {
            unset($this->creating[$id]);
            $creation->done?->close();
        }
    }

    /** Whether a class is data or a service depends on what is registered. */
    private function invalidate(): void
    {
        $this->autowired = [];
        $this->checked = [];
        foreach ($this->definitions as $definition) {
            $definition->params = null;
        }
    }
}
