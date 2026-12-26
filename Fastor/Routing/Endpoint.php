<?php

declare(strict_types=1);

namespace Fastor\Routing;

use Fastor\Attributes\Response as ResponseModel;
use Fastor\DependencyInjection\Container;
use Fastor\Http\Request;
use Fastor\Validation\Mapper;
use FastRoute\RouteParser\Std;

/**
 * A handler, analyzed and ready to be called.
 *
 * @internal
 */
final class Endpoint
{
    /** @var list<Parameter> */
    public readonly array $params;
    /** @var list<Parameter> Resolved before $params, for what they do and not for their value. */
    public readonly array $dependencies;
    public readonly \ReflectionFunctionAbstract $reflection;
    public readonly ?string $responseModel;
    /** Class whose instance the method needs, when it is not created yet. */
    private readonly ?string $controller;
    private readonly \Closure|string $target;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        mixed $handler,
        public readonly array $options,
        ParameterCompiler $compiler,
        private readonly ParameterResolver $resolver,
        private readonly Container $container,
        private readonly Mapper $mapper,
        array $dependencies = [],
        public readonly ?string $name = null,
    ) {
        if (is_string($handler) && str_contains($handler, '@')) {
            $handler = explode('@', $handler, 2);
        }

        if (is_array($handler) && is_string($handler[0] ?? null) && !is_callable($handler)
            && method_exists($handler[0], (string) ($handler[1] ?? ''))) {
            $this->reflection = new \ReflectionMethod($handler[0], $handler[1]);
            $this->controller = $handler[0];
            $this->target = $this->reflection->getName();
            $container->checkOne($handler[0]);
        } elseif (is_callable($handler)) {
            $this->target = $handler(...);
            $this->reflection = new \ReflectionFunction($this->target);
            $this->controller = null;
        } else {
            throw new \LogicException("The handler of $method $path is not callable.");
        }

        try {
            $this->dependencies = array_map(
                static fn(string|\Closure $target) => new Parameter('dependency', Source::Dependency, $compiler->dependencyId($target)),
                $dependencies
            );
            $this->params = $compiler->compileHandler($this->reflection, self::pathParams($path), $method);
        } catch (\LogicException $e) {
            throw new \LogicException("$method $path: " . $e->getMessage(), 0, $e);
        }

        $attribute = $this->reflection->getAttributes(ResponseModel::class)[0] ?? null;
        $this->responseModel = $options['response_model'] ?? $attribute?->newInstance()->model;
    }

    /** @return list<string> */
    public static function pathParams(string $path): array
    {
        $names = [];
        foreach (new Std()->parse($path) as $variant) {
            foreach ($variant as $part) {
                if (is_array($part)) {
                    $names[$part[0]] = $part[0];
                }
            }
        }

        return array_values($names);
    }

    public function call(Request $request): mixed
    {
        if ($this->dependencies !== []) {
            $this->resolver->resolve($this->dependencies, $request);
        }
        $args = $this->resolver->resolve($this->params, $request);
        $result = $this->controller === null
            ? ($this->target)(...$args)
            : $this->container->get($this->controller, $request)->{$this->target}(...$args);

        if ($result instanceof \Fastor\Http\Response || $request->scope->response === null) {
            return $result;
        }

        $response = $request->scope->response;
        if (isset($this->options['status']) && !$response->hasStatus()) {
            $response->status($this->options['status']);
        }
        if ($result === null && $response->getStatusCode() === 204) {
            return $response->end();
        }

        return $this->responseModel === null || ($result === null && $response->hasBody())
            ? $result
            : $this->mapper->toModel($this->responseModel, $result);
    }

    public function warmup(): void
    {
        foreach ($this->params as $param) {
            if ($param->signature !== null) {
                $this->mapper->warmup($param->signature);
            }
        }
        if ($this->responseModel !== null) {
            $this->mapper->warmup($this->responseModel);
        }
    }
}
