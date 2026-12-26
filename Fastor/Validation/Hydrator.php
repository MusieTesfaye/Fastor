<?php

declare(strict_types=1);

namespace Fastor\Validation;

/**
 * Fast path for ordinary data classes: scalar, enum, array and nested class
 * properties without PHPDoc types.
 *
 * It only ever answers "this input fits, here is the object" or null, meaning
 * "let Valinor decide". It must therefore never accept what Valinor rejects.
 *
 * @internal
 */
final class Hydrator
{
    private const array BUILTIN = ['int', 'float', 'string', 'bool', 'array', 'mixed'];

    /**
     * A plan is null for classes that Valinor has to handle, otherwise whether
     * to use the constructor, and per field: name, type, nullable, optional, default.
     *
     * @var array<string, array{bool, list<array{string, string, bool, bool, mixed}>}|null>
     */
    private array $plans = [];

    public function hydrate(string $class, array $source, bool $cast): ?object
    {
        $plan = array_key_exists($class, $this->plans) ? $this->plans[$class] : $this->plan($class);
        if ($plan === null) {
            return null;
        }

        [$useConstructor, $fields] = $plan;
        $values = [];
        foreach ($fields as [$name, $type, $nullable, $optional, $default]) {
            if (!array_key_exists($name, $source)) {
                if (!$optional) {
                    return null;
                }
                $values[$name] = $default;
                continue;
            }

            $value = $source[$name];
            if ($value === null) {
                if (!$nullable) {
                    return null;
                }
                $values[$name] = null;
                continue;
            }

            if ($cast && is_string($value) && $type !== 'string' && $type !== 'mixed') {
                $value = match ($type) {
                    'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                    'bool' => match ($value) {
                        '1', 'true' => true,
                        '0', 'false' => false,
                        default => null,
                    },
                    default => $value,
                };
            }

            if ($type === 'float' && is_int($value)) {
                $value = (float) $value;
            }

            $fits = match ($type) {
                'string' => is_string($value),
                'int' => is_int($value),
                'float' => is_float($value),
                'bool' => is_bool($value),
                'array' => is_array($value),
                'mixed' => true,
                default => null,
            };
            if ($fits === null) {
                $value = match (true) {
                    is_array($value) => enum_exists($type) ? null : $this->hydrate($type, $value, $cast),
                    is_string($value) => enum_exists($type) ? $type::tryFrom($value) : null,
                    default => null,
                };
                $fits = $value !== null;
            }
            if (!$fits) {
                return null;
            }
            $values[$name] = $value;
        }

        if ($useConstructor) {
            return new $class(...array_values($values));
        }

        $object = new $class();
        foreach ($values as $name => $value) {
            $object->$name = $value;
        }

        return $object;
    }

    /** @return array{bool, list<array{string, string, bool, bool, mixed}>}|null */
    public function plan(string $class): ?array
    {
        if (array_key_exists($class, $this->plans)) {
            return $this->plans[$class];
        }
        // Until the analysis is done, a class that contains itself is left to Valinor.
        $this->plans[$class] = null;

        return $this->plans[$class] = class_exists($class) ? $this->analyze(new \ReflectionClass($class)) : null;
    }

    private function analyze(\ReflectionClass $class): ?array
    {
        if ($class->isInternal() || !$class->isInstantiable() || $this->usesValinor($class)) {
            return null;
        }
        foreach ($class->getMethods(\ReflectionMethod::IS_STATIC) as $method) {
            if ($this->usesValinor($method)) {
                return null; // Named constructor.
            }
        }

        $constructor = $class->getConstructor();
        if ($constructor !== null && $constructor->getDocComment() !== false) {
            return null;
        }

        $fields = [];
        foreach ($constructor?->getParameters() ?? $class->getProperties() as $field) {
            $isProperty = $field instanceof \ReflectionProperty;
            if ($isProperty
                ? $field->isStatic() || !$field->isPublic() || $field->isReadOnly() || $field->isPrivateSet() || $field->isProtectedSet() || $field->hasHooks()
                : $field->isVariadic()) {
                return null;
            }

            // PHPDoc can narrow a type ("non-empty-string"), which only Valinor understands.
            $promoted = !$isProperty && $field->isPromoted() ? $field->getDeclaringClass()->getProperty($field->getName()) : null;
            $documented = $isProperty ? $field : $promoted;
            if (($documented !== null && $documented->getDocComment() !== false) || $this->usesValinor($field)) {
                return null;
            }

            $type = $field->getType();
            if (!$type instanceof \ReflectionNamedType) {
                return null;
            }
            $typeName = $type->getName();
            if (!in_array($typeName, self::BUILTIN, true)) {
                $isStringEnum = is_subclass_of($typeName, \BackedEnum::class)
                    && (string) new \ReflectionEnum($typeName)->getBackingType() === 'string';
                if (!$isStringEnum && $this->plan($typeName) === null) {
                    return null;
                }
            }

            $optional = $isProperty ? $field->hasDefaultValue() : $field->isDefaultValueAvailable();
            $fields[] = [
                $field->getName(),
                $typeName,
                $type->allowsNull(),
                $optional,
                $optional ? $field->getDefaultValue() : null,
            ];
        }

        return $fields === [] ? null : [$constructor !== null, $fields];
    }

    private function usesValinor(\ReflectionClass|\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $target): bool
    {
        foreach ($target->getAttributes() as $attribute) {
            if (str_starts_with($attribute->getName(), 'CuyZ\\')) {
                return true;
            }
            // Attributes marked #[AsConverter] change how Valinor reads the value.
            if (class_exists($attribute->getName())
                && new \ReflectionClass($attribute->getName())->getAttributes(\CuyZ\Valinor\Mapper\AsConverter::class) !== []) {
                return true;
            }
        }

        return false;
    }
}
