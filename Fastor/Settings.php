<?php

declare(strict_types=1);

namespace Fastor;

use Fastor\Exceptions\ValidationException;
use Fastor\Validation\Mapper;

/** Fills a class from environment variables. See App::settings(). @internal */
final class Settings
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public static function load(string $class, string $prefix, Mapper $mapper): object
    {
        $reflection = new \ReflectionClass($class);
        $values = [];
        $names = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? $reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $field) {
            $name = $field->getName();
            $variable = $prefix . strtoupper(preg_replace('/(?<=[a-z0-9])[A-Z]/', '_$0', $name));
            $names[$name] = $variable;
            $value = $_ENV[$variable] ?? $_SERVER[$variable] ?? getenv($variable);
            if (!is_scalar($value) || $value === false) {
                continue;
            }
            $type = $field->getType();
            $isList = $type instanceof \ReflectionNamedType && $type->getName() === 'array';
            $values[$name] = $isList ? array_values(array_filter(array_map(trim(...), explode(',', (string) $value)), strlen(...))) : (string) $value;
        }

        try {
            return $mapper->map($class, $values, cast: true);
        } catch (ValidationException $e) {
            $problems = [];
            foreach ($e->getErrors() as $error) {
                $field = explode('.', $error['path'])[0];
                // Never the value: it may be a password.
                $problems[] = ($names[$field] ?? $field) . ': ' . (array_key_exists($field, $values) ? 'is not valid' : 'is missing');
            }
            throw new \LogicException("Invalid settings for $class. " . implode(', ', array_unique($problems)));
        }
    }
}
