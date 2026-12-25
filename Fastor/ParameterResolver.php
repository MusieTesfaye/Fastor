<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Attributes\Auth;
use Fastor\Attributes\Body;
use Fastor\Attributes\Cookie;
use Fastor\Attributes\Header;
use Fastor\Attributes\Query;
use Fastor\Depends\Depends;
use Fastor\Exceptions\ValidationException;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Routing\Parameter;
use Fastor\Routing\Source;
use Fastor\Runtime\Engine;
use Fastor\Validation\Constraint;
use Fastor\Validation\Mapper;
use Fastor\WebSocket\Broadcast;
use Fastor\WebSocket\Connection;
use Fastor\WebSocket\Frame;

/**
 * Turns function signatures into Parameter lists once (compile*), then fills
 * them in for every request (resolve). It keeps no state of any request.
 */
class ParameterResolver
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

    private readonly Container $container;

    public function __construct(private readonly Mapper $mapper, private readonly ?App $app = null)
    {
        $this->container = new Container($this);
    }

    public function container(): Container
    {
        return $this->container;
    }

    /**
     * @param list<string> $pathParams Names of the parameters in the route's path.
     * @return list<Parameter>
     */
    public function compileHandler(\ReflectionFunctionAbstract $handler, array $pathParams, string $method): array
    {
        return array_map(
            fn(\ReflectionParameter $param) => $this->compile($param, $pathParams, $method),
            $handler->getParameters()
        );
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
        $make = fn(Source $source, string $key = '', ?string $signature = null): Parameter => new Parameter(
            $name,
            $source,
            $key === '' ? $name : $key,
            $type,
            $signature,
            $param->allowsNull() && $param->hasType(),
            $param->isDefaultValueAvailable(),
            $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null,
            array_map(
                static fn(\ReflectionAttribute $attribute) => $attribute->newInstance(),
                $param->getAttributes(Constraint::class, \ReflectionAttribute::IS_INSTANCEOF)
            ),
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
                    $listOf = $attribute->newInstance()->listOf;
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
            return $this->compileClass($param, $type, $method, $make);
        }

        // WebSocket handlers get the frame in an untyped first parameter.
        if ($method === 'WS' && $type === null && $param->getPosition() === 0) {
            return $make(Source::Frame);
        }

        return $make($pathParams === null ? Source::PathOrQuery : Source::Query);
    }

    private function compileClass(\ReflectionParameter $param, string $type, ?string $method, \Closure $make): Parameter
    {
        if (isset(self::SPECIAL[$type])) {
            return $make(self::SPECIAL[$type]);
        }
        if ($this->container->has($type)) {
            return $make(Source::Service, $type);
        }
        foreach (['Http\Request' => Source::RawRequest, 'Http\Response' => Source::RawResponse, 'WebSocket\Frame' => Source::RawFrame] as $short => $source) {
            if (Engine::is($type, $short)) {
                return $make($source);
            }
        }
        if (class_exists($type) && $this->isData($type)) {
            // GET has no body, so its data object is read from the query string.
            return in_array($method, ['GET', 'HEAD', 'WS', null], true)
                ? $make(Source::QueryObject, signature: $type)
                : $make(Source::Body, signature: $type);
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

    /**
     * Fill in the parameters for a request.
     *
     * @param list<Parameter> $params
     * @param bool $scoped Set to true when an argument belongs to the request.
     */
    public function resolve(array $params, ?Request $request, bool &$scoped = false): array
    {
        $args = [];
        $errors = [];

        foreach ($params as $param) {
            switch ($param->source) {
                case Source::Service:
                case Source::Dependency:
                    $value = $this->container->get($param->key, $request, $scoped);
                    if ($value === null && $param->hasDefault) {
                        $value = $param->default;
                    }
                    $args[] = $value;
                    continue 2;
                case Source::App:
                    $args[] = $this->app;
                    continue 2;
                case Source::Fallback:
                    $args[] = $param->default;
                    continue 2;
                case Source::Broadcast:
                    $args[] = new Broadcast($this->app?->server());
                    continue 2;
            }

            $scoped = true;
            if ($request === null) {
                if ($param->source === Source::Request && $param->nullable) {
                    $args[] = null;
                    continue;
                }
                throw new \LogicException("Parameter \${$param->name} is only available inside a request.");
            }

            $scope = $request->scope;
            if (!$param->source->isInput()) {
                $args[] = match ($param->source) {
                    Source::Request => $request,
                    Source::Response => $scope->response,
                    Source::BackgroundTasks => $scope->tasks ??= new BackgroundTasks(),
                    Source::Connection => $scope->connection,
                    Source::Frame => $scope->frame,
                    Source::RawRequest => $request->swoole(),
                    Source::RawResponse => $scope->response?->swoole(),
                    Source::RawFrame => $scope->frame?->swoole(),
                };
                continue;
            }

            try {
                $args[] = $param->source === Source::Body || $param->source === Source::QueryObject
                    ? $this->resolveObject($param, $request)
                    : $this->resolveScalar($param, $request);
            } catch (ValidationException $e) {
                foreach ($e->getErrors() as $error) {
                    $errors[] = ['in' => $param->location()] + $error;
                }
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $args;
    }

    private function resolveObject(Parameter $param, Request $request): mixed
    {
        $isBody = $param->source === Source::Body;
        $data = $isBody ? $request->body() : $request->query();

        if ($data === [] && $isBody && !$param->isRequired() && $request->rawContent() === '') {
            return $param->default;
        }
        if ($param->signature === null) {
            $this->validate($param, $data);
            return $data;
        }

        return $this->mapper->map($param->signature, $data, !$isBody || $request->isForm());
    }

    private function resolveScalar(Parameter $param, Request $request): mixed
    {
        $key = $param->key;
        $value = match ($param->source) {
            Source::Path => $request->scope->pathParams[$key] ?? null,
            Source::Query => $request->query($key),
            Source::PathOrQuery => $request->scope->pathParams[$key] ?? $request->query($key),
            Source::Header => $request->header($key),
            Source::Cookie => $request->cookie($key),
        };

        if ($value === null) {
            if ($param->hasDefault) {
                return $param->default;
            }
            if ($param->nullable) {
                return null;
            }
            throw new ValidationException([['path' => $key, 'message' => 'This value is required']]);
        }

        $value = $this->cast($value, $param->type, $key);
        if ($param->constraints !== []) {
            $this->validate($param, $value);
        }

        return $value;
    }

    private function validate(Parameter $param, mixed $value): void
    {
        $errors = [];
        foreach ($param->constraints as $constraint) {
            if (($message = $constraint->validate($value, $param->key)) !== null) {
                $errors[] = ['path' => $param->key, 'message' => $message];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /** Inputs arrive as strings, or as arrays for keys like "tags[]". */
    private function cast(string|array $value, ?string $type, string $key): mixed
    {
        if ($type === null || $type === 'mixed') {
            return $value;
        }

        if (is_array($value) !== ($type === 'array')) {
            $result = null;
        } else {
            $result = match ($type) {
                'string', 'array' => $value,
                'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
                // '' is falsy for filter_var(), but "?flag=" is not a boolean.
                'bool' => $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
                default => enum_exists($type) ? $this->castEnum($value, $type) : $this->castDate($value),
            };
        }

        return $result ?? throw new ValidationException([['path' => $key, 'message' => match ($type) {
            'int' => 'Must be an integer',
            'float' => 'Must be a number',
            'bool' => 'Must be a boolean',
            'array' => 'Must be a list',
            'string' => 'Must be a string',
            default => enum_exists($type)
                ? 'Must be one of: ' . implode(', ', array_column($type::cases(), 'value'))
                : 'Must be a valid date',
        }]]);
    }

    private function castEnum(string $value, string $type): ?\BackedEnum
    {
        $isInt = (string) new \ReflectionEnum($type)->getBackingType() === 'int';
        $value = $isInt ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : $value;

        return $value === null ? null : $type::tryFrom($value);
    }

    /** Only absolute dates: "tomorrow" is not something a client should send. */
    private function castDate(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d\d-\d\d([T ]\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)?)?$/', $value)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        // Reject dates that PHP would roll over, such as February 30.
        return $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
    }

    private function dependencyId(string|\Closure $target): string
    {
        if (is_string($target)) {
            if ($this->container->has($target)) {
                return $target;
            }
            if (function_exists($target) || (str_contains($target, '::') && is_callable($target))) {
                $target = $target(...);
            } elseif (class_exists($target) && method_exists($target, '__invoke')) {
                // Injecting the class itself still gives the object, so use another id.
                $this->container->has($target) || $this->container->parameters($target);
                $this->container->registerInvokable("$target::__invoke", $target);
                return "$target::__invoke";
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
        if (!$this->container->has($id)) {
            $this->container->register($id, $target, shared: false);
        }

        return $id;
    }

    /**
     * Data or service? A class is data when it has public properties and none
     * of them is itself a service.
     */
    private function isData(string $class, array $seen = []): bool
    {
        $reflection = new \ReflectionClass($class);
        if ($reflection->isInternal() || $reflection->isEnum() || !$reflection->isInstantiable()) {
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
