<?php

declare(strict_types=1);

namespace Fastor\Routing;

use Fastor\App;
use Fastor\Attributes\Auth;
use Fastor\Attributes\Body;
use Fastor\Attributes\Cookie;
use Fastor\Attributes\Header;
use Fastor\Attributes\Query;
use Fastor\Attributes\Singleton;
use Fastor\BackgroundTasks;
use Fastor\DependencyInjection\Container;
use Fastor\DependencyInjection\Definition;
use Fastor\Depends\Depends;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Http\UploadedFile;
use Fastor\Runtime\Engine;
use Fastor\Validation\Constraint;
use Fastor\WebSocket\Broadcast;
use Fastor\WebSocket\Connection;
use Fastor\WebSocket\Frame;

/**
 * Decides, once per function, where each of its parameters comes from. All
 * reflection happens here, and all mistakes surface here, at boot.
 *
 * @internal
 */
final class ParameterCompiler
{
    private const array SCALARS = ['int', 'float', 'string', 'bool', 'array', 'mixed'];
    private const array SPECIAL = [
        Request::class => Source::Request,
        Response::class => Source::Response,
        App::class => Source::App,
        BackgroundTasks::class => Source::BackgroundTasks,
        Broadcast::class => Source::Broadcast,
        Connection::class => Source::Connection,
        Frame::class => Source::Frame,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @param list<string> $pathParams Names of the parameters in the route's path.
     * @return list<Parameter>
     */
    public function compileHandler(\ReflectionFunctionAbstract $handler, array $pathParams, string $method): array
    {
        $params = [];
        $inferred = [];
        foreach ($handler->getParameters() as $reflection) {
            $param = $params[] = $this->compile($reflection, $pathParams, $method);
            if ($param->source === Source::Body && $reflection->getAttributes(Body::class) === []) {
                $inferred[] = "\${$param->name}";
            }
        }
        // There is one body. Most likely the other class is a service that nobody registered.
        if (count($inferred) > 1) {
            throw new \LogicException(implode(' and ', $inferred) . ' would all be read from the request body.'
                . ' Register the ones that are services with provide() or singleton(), or mark the data with #[Body].');
        }

        return $params;
    }

    /**
     * Factories always received the request, so an untyped parameter gets it.
     *
     * @return list<Parameter>
     */
    public function compileFactory(\ReflectionFunctionAbstract $factory): array
    {
        return array_map(
            fn(\ReflectionParameter $param) => $param->hasType() || $param->getAttributes() !== []
                ? $this->compile($param, null, null)
                : new Parameter($param->getName(), Source::Request, '', nullable: $param->isDefaultValueAvailable()),
            $factory->getParameters()
        );
    }

    /** @return list<Parameter> */
    public function compileConstructor(\ReflectionMethod $constructor): array
    {
        $params = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $this->typeOf($param);
            $isClass = $type !== null && !in_array($type, self::SCALARS, true);
            $optional = $param->isDefaultValueAvailable() || $param->allowsNull();

            if ($param->getAttributes(Depends::class) !== [] || $param->getAttributes(Auth::class) !== [] || isset(self::SPECIAL[$type])) {
                $params[] = $this->compile($param, null, null);
            } elseif ($isClass && ($this->container->has($type) || (!$optional && !enum_exists($type)))) {
                $params[] = new Parameter($param->getName(), Source::Service, $type, $type);
            } elseif ($param->isVariadic()) {
                break;
            } elseif ($optional) {
                $params[] = $this->fallback($param, $type);
            } else {
                throw new \LogicException(sprintf(
                    "Cannot autowire %s: parameter \$%s has no value. Register the class with provide() or singleton().",
                    $constructor->class,
                    $param->getName()
                ));
            }
        }

        return $params;
    }

    /**
     * @param list<string>|null $pathParams Null when the route is not known (dependencies).
     */
    private function compile(\ReflectionParameter $param, ?array $pathParams, ?string $method): Parameter
    {
        $name = $param->getName();
        $type = $this->typeOf($param);
        $constraints = array_map(
            static fn(\ReflectionAttribute $attribute) => $attribute->newInstance(),
            $param->getAttributes(Constraint::class, \ReflectionAttribute::IS_INSTANCEOF)
        );
        if ($constraints !== [] && $type === null) {
            // "5" is a number or a text of one character, and only the type can tell.
            throw new \LogicException("Parameter \$$name has constraints, so it needs a type.");
        }
        $make = fn(Source $source, string $key = '', ?string $signature = null): Parameter => new Parameter(
            $name,
            $source,
            $key === '' ? $name : $key,
            $type,
            $signature,
            $param->allowsNull() && $param->hasType(),
            $param->isDefaultValueAvailable(),
            $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null,
            $constraints,
        );

        foreach ($param->getAttributes() as $attribute) {
            switch ($attribute->getName()) {
                case Query::class:
                    return $this->isInputScalar($type)
                        ? $make(Source::Query, $attribute->newInstance()->name ?? $name)
                        : $make(Source::QueryObject, signature: $type);
                case Header::class:
                    return $make(Source::Header, strtolower(
                        $attribute->newInstance()->name ?? str_replace('_', '-', preg_replace('/(?<=[a-z0-9])[A-Z]/', '-$0', $name))
                    ));
                case Cookie::class:
                    return $make(Source::Cookie, $attribute->newInstance()->name ?? $name);
                case Body::class:
                    $body = $attribute->newInstance();
                    $listOf = $body->listOf === null ? null : ltrim($body->listOf, '\\');
                    if ($listOf === UploadedFile::class || $type === UploadedFile::class) {
                        return $make($listOf === null ? Source::File : Source::Files, $body->name ?? $name);
                    }
                    if ($listOf === null && $type !== null && $type !== 'array' && $type !== 'mixed' && $this->isInputScalar($type)) {
                        return $make(Source::BodyField, $body->name ?? $name);
                    }
                    return $make(Source::Body, signature: match (true) {
                        $listOf !== null => "list<$listOf>",
                        $this->isInputScalar($type) => null,
                        default => $type,
                    });
                case Auth::class:
                    $this->container->has('auth') || throw new \LogicException(
                        "#[Auth] needs a dependency named 'auth', for example \$app->provide('auth', new Bearer())"
                    );
                    return $make(Source::Dependency, 'auth');
                case Depends::class:
                    return $make(Source::Dependency, $this->dependencyId($attribute->newInstance()->name));
            }
        }

        if ($pathParams !== null && in_array($name, $pathParams, true)) {
            return $make(Source::Path);
        }

        if ($type !== null && !in_array($type, self::SCALARS, true) && !$this->isInputScalar($type)) {
            return $this->compileClass($param, $type, $pathParams, $method, $make);
        }

        // WebSocket handlers get the frame in an untyped first parameter.
        if ($method === 'WS' && $type === null && $param->getPosition() === 0) {
            return $make(Source::Frame);
        }

        return $make($pathParams === null ? Source::PathOrQuery : Source::Query);
    }

    private function compileClass(\ReflectionParameter $param, string $type, ?array $pathParams, ?string $method, \Closure $make): Parameter
    {
        if (isset(self::SPECIAL[$type])) {
            return $make(self::SPECIAL[$type]);
        }
        if ($type === UploadedFile::class) {
            if ($method !== null && !in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                throw new \LogicException("\${$param->getName()} is an uploaded file, which needs POST, PUT or PATCH.");
            }
            return $make(Source::File);
        }
        if ($this->container->has($type)) {
            return $make(Source::Service, $type);
        }
        foreach (['Http\Request' => Source::RawRequest, 'Http\Response' => Source::RawResponse, 'WebSocket\Frame' => Source::RawFrame] as $short => $source) {
            if (Engine::is($type, $short)) {
                return $make($source);
            }
        }
        // Data is only inferred where a body is expected, and never for dependencies:
        // a service that nobody registered must not be filled in by the client.
        if ($pathParams !== null && class_exists($type) && $this->isData($type)) {
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                return $make(Source::Body, signature: $type);
            }
            throw new \LogicException("Where does \${$param->getName()} come from? Mark $type with #[Query] or #[Body] if it is"
                . ' input, or register it with provide() or singleton() if it is a service.');
        }

        try {
            $this->container->parameters($type);
        } catch (\LogicException $e) {
            if ($param->isDefaultValueAvailable() || $param->allowsNull()) {
                return $this->fallback($param, $type);
            }
            throw $e;
        }

        return $make(Source::Service, $type);
    }

    public function dependencyId(string|\Closure $target): string
    {
        if (is_string($target)) {
            if ($this->container->has($target)) {
                return $target;
            }
            if (function_exists($target) || (str_contains($target, '::') && is_callable($target))) {
                $target = $target(...);
            } elseif (class_exists($target) && method_exists($target, '__invoke')) {
                // Injecting the class itself still gives the object, so use another id.
                $id = "$target::__invoke";
                $this->container->derive($id, new Definition(null, $target, shared: false, invoke: true));
                return $id;
            } else {
                $this->container->parameters($target);
                return $target;
            }
        }

        // The same function is resolved once per request, however often it is used.
        $function = new \ReflectionFunction($target);
        $id = $function->isAnonymous()
            ? 'closure#' . spl_object_id($target)
            : ($function->getClosureCalledClass()?->getName() ?? '') . '::' . $function->getName();
        $this->container->derive($id, new Definition($target, null, shared: false));

        return $id;
    }

    /**
     * Data or service? A class is data when it has public properties and none
     * of them is itself a service.
     */
    private function isData(string $class, array $seen = []): bool
    {
        $reflection = new \ReflectionClass($class);
        if ($reflection->isInternal() || $reflection->isEnum() || !$reflection->isInstantiable()
            || $reflection->getAttributes(Singleton::class) !== []) {
            return false;
        }

        $properties = array_filter(
            $reflection->getProperties(\ReflectionProperty::IS_PUBLIC),
            static fn(\ReflectionProperty $property) => !$property->isStatic()
        );
        foreach ($properties as $property) {
            $type = $property->getType();
            $name = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
            if ($name === null || $name === 'self' || isset($seen[$name]) || $name === $class) {
                continue;
            }
            if ($this->container->has($name) || (interface_exists($name) && !new \ReflectionClass($name)->isInternal())) {
                return false;
            }
            if (class_exists($name) && !enum_exists($name) && !new \ReflectionClass($name)->isInternal()
                && !$this->isData($name, $seen + [$class => true])) {
                return false;
            }
        }

        return $properties !== [];
    }

    private function isInputScalar(?string $type): bool
    {
        return $type === null
            || in_array($type, self::SCALARS, true)
            || $type === \DateTimeImmutable::class
            || $type === \DateTimeInterface::class
            || is_subclass_of($type, \BackedEnum::class);
    }

    private function typeOf(\ReflectionParameter $param): ?string
    {
        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        return match ($type->getName()) {
            'self', 'static' => $param->getDeclaringClass()?->getName(),
            'true', 'false' => 'bool',
            'iterable' => 'array',
            default => $type->getName(),
        };
    }

    private function fallback(\ReflectionParameter $param, ?string $type): Parameter
    {
        return new Parameter(
            $param->getName(),
            Source::Fallback,
            $param->getName(),
            $type,
            nullable: true,
            default: $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null,
        );
    }
}
