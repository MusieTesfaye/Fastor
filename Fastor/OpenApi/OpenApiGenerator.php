<?php

declare(strict_types=1);

namespace Fastor\OpenApi;

use Fastor\Attributes\Tag;
use Fastor\Auth\SecurityScheme;
use Fastor\DependencyInjection\Container;
use Fastor\Routing\Endpoint;
use Fastor\Routing\Parameter;
use Fastor\Routing\Source;
use Fastor\Validation\Attributes\Each;
use Fastor\Validation\Constraint;
use Fastor\Validation\DescribesSchema;
use FastRoute\RouteParser\Std;

/** Documents the same Parameter lists that handle requests, so the two cannot disagree. */
class OpenApiGenerator
{
    /** @var array<string, array> */
    private array $schemas = [];
    /** @var array<class-string, string> */
    private array $names = [];
    /** @var array<string, array> */
    private array $securitySchemes = [];
    /** @var array<string, int> How often an operation id was asked for. */
    private array $operationIds = [];

    public function __construct(
        private readonly Container $container,
        private readonly string $title = 'Fastor API',
        private readonly string $version = '0.1.0',
        private readonly string $description = '',
        private readonly array $extra = [],
    ) {}

    /** @param iterable<Endpoint> $endpoints */
    public function generate(iterable $endpoints): array
    {
        $paths = [];
        foreach ($endpoints as $endpoint) {
            if ($endpoint->options['hidden'] ?? false) {
                continue;
            }
            // A path with optional segments is several paths in OpenAPI.
            foreach (new Std()->parse($endpoint->path) as $variant) {
                $path = '';
                $pathParams = [];
                foreach ($variant as $part) {
                    $path .= is_array($part) ? '{' . $part[0] . '}' : $part;
                    if (is_array($part)) {
                        $pathParams[$part[0]] = $part[1];
                    }
                }
                $paths[$path][strtolower($endpoint->method)] = $this->operation($endpoint, $path, $pathParams);
            }
        }

        $components = array_filter(['schemas' => $this->schemas, 'securitySchemes' => $this->securitySchemes]);

        return array_replace_recursive([
            'openapi' => '3.1.0',
            'info' => array_filter([
                'title' => $this->title,
                'version' => $this->version,
                'description' => $this->description,
            ], static fn(string $text) => $text !== ''),
            'paths' => $paths === [] ? new \stdClass() : $paths,
        ] + ($components === [] ? [] : ['components' => $components]), $this->extra);
    }

    /** @param array<string, string> $pathParams Name => regular expression. */
    private function operation(Endpoint $endpoint, string $path, array $pathParams): array
    {
        $options = $endpoint->options;
        $operation = [
            'operationId' => $this->operationId($endpoint, $path),
            'summary' => $options['summary'] ?? $path,
        ];

        $tags = $options['tags'] ?? [];
        foreach ($endpoint->reflection->getAttributes(Tag::class) as $attribute) {
            $tags[] = $attribute->newInstance()->name;
        }
        if ($tags !== []) {
            $operation['tags'] = array_values(array_unique($tags));
        }
        if (preg_match('~^/\*\*\s*\n?\s*\*?\s*([^@\s*].*?)\s*(\*/|$)~m', (string) $endpoint->reflection->getDocComment(), $match)) {
            $operation['description'] = $match[1];
        }
        if (isset($options['description'])) {
            $operation['description'] = $options['description'];
        }
        if ($options['deprecated'] ?? false) {
            $operation['deprecated'] = true;
        }

        $parameters = [];
        $security = [];
        $body = null;
        $fields = [];
        $this->collect([...$endpoint->dependencies, ...$endpoint->params], $pathParams, $parameters, $body, $security, $fields);
        if ($fields !== []) {
            $body = $this->withFields($body, $fields);
        }
        foreach ($pathParams as $name => $_) {
            $parameters["path:$name"] ??= ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
        }
        if ($parameters !== []) {
            $operation['parameters'] = array_values($parameters);
        }
        if ($body !== null) {
            $operation['requestBody'] = $body;
        }

        $status = $options['status'] ?? 200;
        $response = ['description' => 'Successful Response'];
        if ($status !== 204) {
            $response['content']['application/json']['schema'] = $this->responseSchema($endpoint);
        }
        $operation['responses'][(string) $status] = $response;
        if ($parameters !== [] || $body !== null) {
            $operation['responses']['422'] = [
                'description' => 'Validation Error',
                'content' => ['application/json' => ['schema' => $this->errorSchema()]],
            ];
        }
        foreach ($options['responses'] ?? [] as $code => $description) {
            $operation['responses'][(string) $code] = ['description' => $description] + ($operation['responses'][(string) $code] ?? []);
        }
        if ($security !== []) {
            $operation['security'] = [$security];
        }

        return $operation;
    }

    /** @param list<Parameter> $params */
    private function collect(array $params, array $pathParams, array &$parameters, ?array &$body, array &$security, array &$fields): void
    {
        foreach ($params as $param) {
            switch ($param->source) {
                case Source::Dependency:
                case Source::Service:
                    $factory = $this->container->origin($param->key);
                    if ($factory instanceof SecurityScheme) {
                        foreach ($factory->securityScheme() as $name => $scheme) {
                            $this->securitySchemes[$name] = $scheme;
                            $security[$name] = [];
                        }
                    }
                    // Values set by hand have no parameters.
                    if ($factory !== null || !$this->container->has($param->key) || str_ends_with($param->key, '::__invoke')) {
                        $this->collect($this->container->parameters($param->key), $pathParams, $parameters, $body, $security, $fields);
                    }
                    break;

                case Source::Body:
                    $body = [
                        'required' => $param->isRequired(),
                        'content' => ['application/json' => ['schema' => $param->signature === null
                            ? ($param->type === 'array' ? new \stdClass() : ['type' => 'object'])
                            : ($this->signatureSchema($param->signature) ?: new \stdClass())]],
                    ];
                    break;

                case Source::File:
                    $fields[$param->key] = [['type' => 'string', 'format' => 'binary'], $param->isRequired()];
                    break;

                case Source::Files:
                    $fields[$param->key . '[]'] = [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']], $param->isRequired()];
                    break;

                case Source::BodyField:
                    $schema = $this->constrain($this->typeSchema($param->type), $param->constraints);
                    if (is_scalar($param->default) || $param->default instanceof \BackedEnum) {
                        $schema['default'] = $param->default;
                    }
                    $fields[$param->key] = [$schema, $param->isRequired()];
                    break;

                case Source::QueryObject:
                    $schema = $this->classSchema(new \ReflectionClass($param->signature));
                    foreach ($schema['properties'] as $name => $property) {
                        $parameters["query:$name"] = [
                            'name' => is_array($property) && in_array('array', (array) ($property['type'] ?? []), true) ? $name . '[]' : $name,
                            'in' => 'query',
                            'required' => in_array($name, $schema['required'] ?? [], true),
                            'schema' => $property,
                        ];
                    }
                    break;

                case Source::Path:
                case Source::Query:
                case Source::PathOrQuery:
                case Source::Header:
                case Source::Cookie:
                    $in = $param->source === Source::PathOrQuery
                        ? (isset($pathParams[$param->key]) ? 'path' : 'query')
                        : $param->location();
                    if ($in === 'path' && !isset($pathParams[$param->key])) {
                        break; // Optional segment that this variant of the path does not have.
                    }
                    $isList = $param->type === 'array' && $in === 'query';
                    $schema = $this->constrain($this->typeSchema($param->type ?? 'mixed'), $param->constraints);
                    if ($in === 'path' && $pathParams[$param->key] !== '[^/]+' && ($schema['type'] ?? '') === 'string') {
                        $schema['pattern'] = '^' . $pathParams[$param->key] . '$';
                    }
                    if ($param->hasDefault && $param->default !== null) {
                        $schema['default'] = $param->default;
                    }
                    $parameters["$in:{$param->key}"] = [
                        'name' => $isList ? $param->key . '[]' : $param->key,
                        'in' => $in,
                        'required' => $in === 'path' || $param->isRequired(),
                        'schema' => $schema ?: new \stdClass(),
                    ];
                    break;
            }
        }
    }

    /** Ids have to be unique, but "/a/b" and "/a_b" both become "a_b". */
    private function operationId(Endpoint $endpoint, string $path): string
    {
        $id = $endpoint->name ?? strtolower($endpoint->method) . preg_replace('/[^a-zA-Z0-9]+/', '_', rtrim($path, '}/'));
        while (($count = $this->operationIds[$id] = ($this->operationIds[$id] ?? 0) + 1) > 1) {
            $id .= "_$count";
        }

        return $id;
    }

    /**
     * The body with single fields and files added. Files make it a form.
     *
     * @param array<string, array{array, bool}> $fields Name => schema, required.
     */
    private function withFields(?array $body, array $fields): array
    {
        $schema = (array) ($body['content']['application/json']['schema'] ?? []);
        if (isset($schema['$ref'])) {
            $schema = $this->schemas[substr($schema['$ref'], strlen('#/components/schemas/'))];
        }
        $required = array_keys(array_filter($fields, static fn(array $field) => $field[1]));
        if ($body['required'] ?? false) {
            $required = [...$schema['required'] ?? [], ...$required];
        }
        $isForm = array_any($fields, static fn(array $field) => (((array) ($field[0]['items'] ?? $field[0]))['format'] ?? '') === 'binary');

        return [
            'required' => $required !== [],
            'content' => [$isForm ? 'multipart/form-data' : 'application/json' => ['schema' => [
                'type' => 'object',
                'properties' => (array) ($schema['properties'] ?? []) + array_map(static fn(array $field) => $field[0] ?: new \stdClass(), $fields),
            ] + ($required === [] ? [] : ['required' => $required])]],
        ];
    }

    private function responseSchema(Endpoint $endpoint): array|\stdClass
    {
        if ($endpoint->responseModel !== null) {
            return $this->signatureSchema($endpoint->responseModel) ?: new \stdClass();
        }
        $type = $endpoint->reflection->getReturnType();
        if ($type === null || ($type instanceof \ReflectionNamedType
            && (str_starts_with($type->getName(), 'Fastor\\') || in_array($type->getName(), ['array', 'mixed', 'void', 'never', 'Generator'], true)))) {
            return new \stdClass();
        }

        return $this->schemaOf($type) ?: new \stdClass();
    }

    private function signatureSchema(string $signature): array
    {
        if (preg_match('/^(?:list|array)<\s*(?:(?:int|string|array-key)\s*,\s*)?(.+?)\s*>$/', $signature, $match)) {
            return ['type' => 'array', 'items' => $this->signatureSchema($match[1]) ?: new \stdClass()];
        }

        return $this->typeSchema($signature);
    }

    private function schemaOf(\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            $schema = $this->typeSchema($type->getName());
            if (!$type->allowsNull() || $schema === [] || $type->getName() === 'null') {
                return $schema;
            }
            if (isset($schema['type']) && !isset($schema['enum'])) {
                return ['type' => [$schema['type'], 'null']] + $schema;
            }
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }
        if ($type instanceof \ReflectionUnionType) {
            return ['anyOf' => array_map(fn(\ReflectionType $part) => $this->schemaOf($part) ?: new \stdClass(), $type->getTypes())];
        }

        return [];
    }

    private function typeSchema(string $type): array
    {
        $type = ltrim($type, '\\');

        return match (true) {
            $type === 'int' => ['type' => 'integer'],
            $type === 'float' => ['type' => 'number'],
            $type === 'string' => ['type' => 'string'],
            in_array($type, ['bool', 'true', 'false'], true) => ['type' => 'boolean'],
            in_array($type, ['array', 'iterable'], true) => ['type' => 'array', 'items' => new \stdClass()],
            $type === 'null' => ['type' => 'null'],
            is_a($type, \DateTimeInterface::class, true) => ['type' => 'string', 'format' => 'date-time'],
            is_subclass_of($type, \BackedEnum::class) => [
                'type' => (string) new \ReflectionEnum($type)->getBackingType() === 'int' ? 'integer' : 'string',
                'enum' => array_column($type::cases(), 'value'),
            ],
            class_exists($type) && !new \ReflectionClass($type)->isInternal() => $this->reference($type),
            default => [],
        };
    }

    /** @param list<Constraint> $constraints */
    private function constrain(array $schema, array $constraints): array
    {
        $type = is_array($schema['type'] ?? null) ? $schema['type'][0] : $schema['type'] ?? '';
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Each && isset($schema['items'])) {
                $schema['items'] = $this->constrain((array) $schema['items'], $constraint->constraints) ?: new \stdClass();
            }
            if ($constraint instanceof DescribesSchema) {
                $schema = $constraint->schema($type) + $schema;
            }
        }

        return $schema;
    }

    private function reference(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        $class = $reflection->getName();
        if (!isset($this->names[$class])) {
            // Two classes may have the same short name in different namespaces.
            $name = $reflection->getShortName();
            if (isset($this->schemas[$name])) {
                $name = str_replace('\\', '.', $class);
            }
            $this->names[$class] = $name;
            $this->schemas[$name] = []; // Reserved, so a class can refer to itself.
            $this->schemas[$name] = $this->classSchema($reflection);
        }

        return ['$ref' => '#/components/schemas/' . $this->names[$class]];
    }

    private function classSchema(\ReflectionClass $class): array
    {
        $properties = [];
        $required = [];
        $constructor = $class->getConstructor();
        foreach ($constructor?->getParameters() ?? $class->getProperties(\ReflectionProperty::IS_PUBLIC) as $field) {
            if ($field instanceof \ReflectionProperty && $field->isStatic()) {
                continue;
            }
            $name = $field->getName();
            $optional = $field instanceof \ReflectionProperty ? $field->hasDefaultValue() : $field->isOptional();
            $property = $class->hasProperty($name) ? $class->getProperty($name) : null;

            $schema = $field->getType() === null ? [] : $this->schemaOf($field->getType());
            $item = $this->documentedItem($class, $name, $property, $constructor);
            if ($item !== null && isset($schema['items'])) {
                $schema['items'] = $this->typeSchema($item) ?: new \stdClass();
            }
            $schema = $this->constrain($schema, array_map(
                static fn(\ReflectionAttribute $attribute) => $attribute->newInstance(),
                ($property ?? $field)->getAttributes(Constraint::class, \ReflectionAttribute::IS_INSTANCEOF)
            ));
            if ($optional) {
                $default = $field->getDefaultValue();
                if (is_scalar($default) || $default instanceof \BackedEnum) {
                    $schema['default'] = $default;
                }
            } else {
                $required[] = $name;
            }
            $properties[$name] = $schema === [] ? new \stdClass() : $schema;
        }

        return ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties]
            + ($required === [] ? [] : ['required' => $required]);
    }

    /** The Foo of a documented list<Foo>, array<Foo> or Foo[]. */
    private function documentedItem(\ReflectionClass $class, string $name, ?\ReflectionProperty $property, ?\ReflectionMethod $constructor): ?string
    {
        $type = '(?:(?:non-empty-)?(?:list|array)<(?:[\w-]+\s*,\s*)?([\w\\\\]+)>|([\w\\\\]+)\[\])';
        if (!preg_match("/@var\s+(?:\?|null\|)?$type/", (string) $property?->getDocComment(), $match)
            && !preg_match("/@param\s+(?:\?|null\|)?$type(?:\|null)?\s+\\\$$name\b/", (string) $constructor?->getDocComment(), $match)) {
            return null;
        }
        $item = $match[1] !== '' ? $match[1] : $match[2];
        $sameNamespace = $class->getNamespaceName() . '\\' . $item;

        return class_exists($sameNamespace) || enum_exists($sameNamespace) ? $sameNamespace : $item;
    }

    private function errorSchema(): array
    {
        $this->schemas['Fastor.ValidationError'] ??= [
            'type' => 'object',
            'properties' => [
                'error' => ['type' => 'string'],
                'code' => ['type' => 'integer'],
                'details' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'in' => ['type' => 'string', 'enum' => ['path', 'query', 'header', 'cookie', 'body']],
                        'path' => ['type' => 'string'],
                        'message' => ['type' => 'string'],
                    ],
                ]],
            ],
        ];

        return ['$ref' => '#/components/schemas/Fastor.ValidationError'];
    }
}
