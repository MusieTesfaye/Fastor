<?php

declare(strict_types=1);

namespace Fastor\Validation;

use CuyZ\Valinor\Mapper\MappingError;
use CuyZ\Valinor\Mapper\TreeMapper;
use CuyZ\Valinor\MapperBuilder;
use Fastor\Exceptions\ValidationException;

/**
 * Turns decoded input into typed objects, then checks their constraints.
 *
 * Valinor defines what is valid. Input that plainly fits an ordinary class is
 * hydrated directly by the Hydrator, which is several times faster; everything
 * else, and every error, goes through Valinor.
 */
class Mapper
{
    /** @var array<int, TreeMapper> Strict and casting mapper. */
    private array $mappers = [];
    /** @var array<class-string, list<array{\ReflectionProperty, list<Constraint>, bool}>> */
    private array $validationPlans = [];
    private readonly Hydrator $hydrator;

    public function __construct()
    {
        $this->hydrator = new Hydrator();
    }

    /**
     * @template T of object
     * @param class-string<T>|string $signature A class, or a Valinor type such as "list<Foo>".
     * @param bool $cast Accept "5" for 5, for sources that only have strings.
     * @return ($signature is class-string<T> ? T : mixed)
     */
    public function map(string $signature, mixed $source, bool $cast = false): mixed
    {
        if (!is_array($source)) {
            throw new ValidationException([['path' => '', 'message' => 'Must be an object']]);
        }

        $value = $this->hydrator->hydrate($signature, $source, $cast);
        if ($value === null) {
            try {
                $value = $this->valinor($cast)->map($signature, $source);
            } catch (MappingError $e) {
                throw new ValidationException($this->describe($e, $signature, $source));
            }
        }

        $errors = [];
        $this->validate($value, '', $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $value;
    }

    /**
     * Convert what a handler returned to a response model. Properties that the
     * model does not have are dropped, so they cannot leak to the client.
     */
    public function toModel(string $signature, mixed $result): mixed
    {
        if (is_object($result) && $result::class === ltrim($signature, '\\')) {
            return $result;
        }

        try {
            return $this->map($signature, json_decode(\Fastor\Http\Json::encode($result), true, 512, JSON_THROW_ON_ERROR));
        } catch (ValidationException $e) {
            // The client did nothing wrong: the handler broke its own contract.
            throw new \UnexpectedValueException("The response does not match $signature: " . json_encode($e->getErrors()), 0, $e);
        }
    }

    /** Analyze a type ahead of the first request. */
    public function warmup(string $signature): void
    {
        $class = preg_match('/^list<(.+)>$/', $signature, $match) ? $match[1] : $signature;
        if (class_exists($class)) {
            $this->hydrator->plan($class);
            $this->getValidationPlan($class);
        }
        try {
            $this->valinor(false)->map($signature, []);
        } catch (MappingError) {
            // Expected: only the type analysis matters here.
        } catch (\Throwable $e) {
            // An invalid type should stop the boot. A constructor that rejects its defaults should not.
            if (str_starts_with($e::class, 'CuyZ\\')) {
                throw $e;
            }
        }
    }

    /**
     * Per property: the property, its constraints, and whether it may hold more objects.
     *
     * @return list<array{\ReflectionProperty, list<Constraint>, bool}>
     */
    public function getValidationPlan(string $className): array
    {
        if (isset($this->validationPlans[$className])) {
            return $this->validationPlans[$className];
        }

        $plan = [];
        $class = new \ReflectionClass($className);
        if (!$class->isInternal() && !$class->isEnum()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $constraints = array_map(
                    static fn(\ReflectionAttribute $attribute) => $attribute->newInstance(),
                    $property->getAttributes(Constraint::class, \ReflectionAttribute::IS_INSTANCEOF)
                );
                $type = $property->getType();
                $nested = !$type instanceof \ReflectionNamedType
                    || in_array($type->getName(), ['array', 'iterable', 'object', 'mixed', 'self'], true)
                    || (!$type->isBuiltin() && !enum_exists($type->getName()));
                if ($constraints !== [] || $nested) {
                    $plan[] = [$property, $constraints, $nested];
                }
            }
        }

        return $this->validationPlans[$className] = $plan;
    }

    /** @param list<array{path: string, message: string}> $errors */
    private function validate(mixed $value, string $path, array &$errors): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_object($item) || is_array($item)) {
                    $this->validate($item, $path === '' ? (string) $key : "$path.$key", $errors);
                }
            }
            return;
        }

        foreach ($this->getValidationPlan($value::class) as [$property, $constraints, $nested]) {
            if (!$property->isInitialized($value)) {
                continue;
            }
            $item = $property->getValue($value);
            if ($item === null) {
                continue; // Whether null is allowed is up to the type.
            }
            $itemPath = $path === '' ? $property->name : "$path.{$property->name}";
            foreach ($constraints as $constraint) {
                if (($message = $constraint->validate($item, $property->name)) !== null) {
                    $errors[] = ['path' => $itemPath, 'message' => $message];
                }
            }
            if ($nested && (is_object($item) || is_array($item))) {
                $this->validate($item, $itemPath, $errors);
            }
        }
    }

    private function valinor(bool $cast): TreeMapper
    {
        if (!isset($this->mappers[(int) $cast])) {
            $builder = new MapperBuilder()
                ->allowSuperfluousKeys()
                ->allowPermissiveTypes();
            $this->mappers[(int) $cast] = ($cast ? $builder->allowScalarValueCasting() : $builder)->mapper();
        }

        return $this->mappers[(int) $cast];
    }

    /** @return list<array{path: string, message: string}> */
    private function describe(MappingError $error, string $signature, array $source): array
    {
        $errors = [];
        foreach ($error->messages()->errors() as $message) {
            $path = $message->path() === '*root*' ? '' : $message->path();
            $missing = $message->sourceValue() === '*missing*';

            // Valinor unwraps classes with one property, and then reports the
            // whole input instead of the property that is missing from it.
            if ($path === '' && class_exists($signature)) {
                $class = new \ReflectionClass($signature);
                $fields = $class->getConstructor()?->getParameters() ?? $class->getProperties();
                if (count($fields) === 1 && !array_key_exists($fields[0]->getName(), $source)) {
                    $path = $fields[0]->getName();
                    $missing = true;
                }
            }

            $errors[] = [
                'path' => $path,
                'message' => $missing ? 'This field is required' : $message->toString(),
            ];
        }

        return $errors;
    }
}
