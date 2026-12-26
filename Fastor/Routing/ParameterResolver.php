<?php

declare(strict_types=1);

namespace Fastor\Routing;

use Fastor\App;
use Fastor\BackgroundTasks;
use Fastor\DependencyInjection\Container;
use Fastor\Exceptions\ValidationException;
use Fastor\Http\Request;
use Fastor\Http\UploadedFile;
use Fastor\Validation\Dates;
use Fastor\Validation\Mapper;
use Fastor\WebSocket\Broadcast;

/**
 * Fills in the parameters of a function for one request. Keeps no state.
 *
 * @internal
 */
final class ParameterResolver
{
    public function __construct(
        private readonly App $app,
        private readonly Container $container,
        private readonly Mapper $mapper,
    ) {}

    /**
     * Fill in the parameters for a request.
     *
     * @param list<Parameter> $params
     */
    public function resolve(array $params, ?Request $request): array
    {
        $args = [];
        $errors = [];

        foreach ($params as $param) {
            switch ($param->source) {
                case Source::Service:
                case Source::Dependency:
                    $value = $this->container->get($param->key, $request);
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
                    $args[] = new Broadcast($this->app->hub());
                    continue 2;
            }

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
                $args[] = match ($param->source) {
                    Source::Body, Source::QueryObject => $this->resolveObject($param, $request),
                    Source::File => $this->resolveFile($param, $request),
                    Source::Files => $this->resolveFiles($param, $request),
                    default => $this->resolveScalar($param, $request),
                };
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
        if ((!$isBody || $request->isForm()) && !mb_check_encoding($data, 'UTF-8')) {
            throw new ValidationException([['path' => '', 'message' => 'Must be valid UTF-8']]);
        }

        if ($data === [] && $isBody && !$param->isRequired() && ($request->isForm() || $request->rawContent() === '')) {
            return $param->default;
        }
        if ($param->signature === null) {
            $this->validate($param, $data);
            return $data;
        }

        $value = $this->mapper->map($param->signature, $data, !$isBody || $request->isForm());
        $this->validate($param, $value);

        return $value;
    }

    private function resolveFile(Parameter $param, Request $request): ?UploadedFile
    {
        $files = $request->uploads($param->key);
        if (count($files) > 1) {
            throw new ValidationException([['path' => $param->key, 'message' => 'Must be a single file']]);
        }
        // Browsers send an empty entry for a file input that was left empty.
        $file = $files[0] ?? null;
        if ($file === null || $file->error === UPLOAD_ERR_NO_FILE) {
            return $param->isRequired()
                ? throw new ValidationException([['path' => $param->key, 'message' => 'This file is required']])
                : null;
        }
        if ($file->error !== UPLOAD_ERR_OK) {
            throw new ValidationException([['path' => $param->key, 'message' => 'The upload failed']]);
        }
        $this->validate($param, $file);

        return $file;
    }

    /** @return list<UploadedFile> */
    private function resolveFiles(Parameter $param, Request $request): ?array
    {
        $files = array_values(array_filter(
            $request->uploads($param->key),
            static fn(UploadedFile $file) => $file->error !== UPLOAD_ERR_NO_FILE
        ));
        if ($files === []) {
            return $param->isRequired()
                ? throw new ValidationException([['path' => $param->key, 'message' => 'At least one file is required']])
                : $param->default;
        }
        if (array_any($files, static fn(UploadedFile $file) => $file->error !== UPLOAD_ERR_OK)) {
            throw new ValidationException([['path' => $param->key, 'message' => 'The upload failed']]);
        }
        $this->validate($param, $files);

        return $files;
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
            Source::BodyField => $request->body()[$key] ?? null,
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

        $value = $param->source === Source::BodyField && !$request->isForm()
            ? $this->fromJson($value, $param->type, $key)
            : $this->cast($value, $param->type, $key);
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

        if (is_array($value) !== ($type === 'array') || !mb_check_encoding($value, 'UTF-8')) {
            $result = null;
        } else {
            $result = match ($type) {
                'string', 'array' => $value,
                'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
                // '' is falsy for filter_var(), but "?flag=" is not a boolean.
                'bool' => $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
                default => enum_exists($type) ? $this->castEnum($value, $type) : Dates::parse($value),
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

    /** JSON has types, so "5" is not a number here. Texts still become dates and enums. */
    private function fromJson(mixed $value, string $type, string $key): mixed
    {
        $fits = match ($type) {
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'bool' => is_bool($value),
            'string' => is_string($value),
            default => is_string($value) || (is_int($value) && enum_exists($type)),
        };
        if (!$fits) {
            $value = []; // Not valid for any of these types, so cast() reports it.
        }

        return match (true) {
            $fits && $type === 'float' => (float) $value,
            $fits && in_array($type, ['int', 'bool', 'string'], true) => $value,
            default => $this->cast(is_int($value) ? (string) $value : $value, $type, $key),
        };
    }

    private function castEnum(string $value, string $type): ?\BackedEnum
    {
        $isInt = (string) new \ReflectionEnum($type)->getBackingType() === 'int';
        $value = $isInt ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : $value;

        return $value === null ? null : $type::tryFrom($value);
    }
}
