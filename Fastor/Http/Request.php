<?php

declare(strict_types=1);

namespace Fastor\Http;

use Fastor\Exceptions\HttpException;

class Request
{
    public array $attributes = [];
    /** @internal */
    public readonly Scope $scope;
    private ?array $json = null;
    private ?string $virtualRawContent = null;
    private ?string $id = null;

    /** @param object $raw The OpenSwoole or Swoole request. */
    public function __construct(private readonly object $raw)
    {
        $this->scope = new Scope();
    }

    /** Unique id of this request, also found in the logs. */
    public function id(): string
    {
        return $this->id ??= bin2hex(random_bytes(8));
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    public function setAttribute(string $name, mixed $value): self
    {
        $this->attributes[$name] = $value;
        return $this;
    }

    /** One query parameter, or all of them. */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        $query = $this->raw->get ?? [];
        return $key === null ? $query : $query[$key] ?? $default;
    }

    /** One form field, or all of them. */
    public function post(?string $key = null, mixed $default = null): mixed
    {
        $post = $this->raw->post ?? [];
        return $key === null ? $post : $post[$key] ?? $default;
    }

    /** One path parameter, or all of them. */
    public function path(?string $key = null, mixed $default = null): mixed
    {
        $params = $this->scope->pathParams;
        return $key === null ? $params : $params[$key] ?? $default;
    }

    public function header(string $key, mixed $default = null): mixed
    {
        return $this->raw->header[strtolower($key)] ?? $default;
    }

    public function headers(): array
    {
        return $this->raw->header ?? [];
    }

    public function cookie(string $key, mixed $default = null): mixed
    {
        return $this->raw->cookie[$key] ?? $default;
    }

    public function cookies(): array
    {
        return $this->raw->cookie ?? [];
    }

    /** Uploaded files, in the shape of $_FILES. */
    public function files(): array
    {
        return $this->raw->files ?? [];
    }

    /**
     * The files of one form field: "photos" for <input type="file" name="photos[]" multiple>.
     *
     * @return list<UploadedFile> Check their $error.
     */
    public function uploads(string $key): array
    {
        $files = $this->files()[$key] ?? [];
        if (!is_array($files) || $files === []) {
            return [];
        }

        return array_map(
            UploadedFile::fromArray(...),
            array_values(array_filter(array_key_exists('tmp_name', $files) ? [$files] : $files, is_array(...)))
        );
    }

    /** The body decoded as JSON, whatever its content type says. */
    public function json(): array
    {
        if ($this->json === null) {
            $raw = $this->rawContent();
            if ($raw === '') {
                return [];
            }
            $decoded = Json::decode($raw);
            if ($decoded !== null && !is_array($decoded)) {
                throw new HttpException(400, 'Invalid JSON payload: expected an object or an array');
            }
            $this->json = $decoded ?? [];
        }
        return $this->json;
    }

    /** True when the body is a submitted form, whose values are all strings. */
    public function isForm(): bool
    {
        $type = (string) $this->header('content-type', '');

        // A multipart form may have files and no other fields.
        return (!empty($this->raw->post) && !str_contains($type, 'json')) || stripos($type, 'multipart/form-data') === 0;
    }

    /**
     * The decoded body: form fields or JSON.
     *
     * JSON has to be declared as such. Browsers let any website send other
     * content types here, along with the cookies of the user.
     */
    public function body(): array
    {
        if ($this->isForm()) {
            return $this->raw->post ?? [];
        }
        if ($this->rawContent() !== '' && preg_match('~^application/([\w.-]+\+)?json\s*(;|$)~i', (string) $this->header('content-type')) !== 1) {
            throw new HttpException(415, 'Send the body as application/json');
        }

        return $this->json();
    }

    public function method(): string
    {
        return $this->raw->server['request_method'];
    }

    /** Path of the request, without the query string. */
    public function uri(): string
    {
        return $this->raw->server['request_uri'];
    }

    /** Address of the client, or of the proxy in between. See TrustedProxyMiddleware. */
    public function ip(): ?string
    {
        return $this->attributes['fastor.ip'] ?? $this->raw->server['remote_addr'] ?? null;
    }

    /** "http" or "https". Behind a proxy, only TrustedProxyMiddleware can tell. */
    public function scheme(): string
    {
        return $this->attributes['fastor.scheme'] ?? 'http';
    }

    /** @internal An attribute, so that messages of a WebSocket client have it too. */
    public function setForwarded(string $ip, string $scheme): void
    {
        $this->attributes['fastor.ip'] = $ip;
        $this->attributes['fastor.scheme'] = $scheme;
    }

    public function rawContent(): string
    {
        return $this->virtualRawContent ?? ($this->raw->rawContent() ?: '');
    }

    /** @internal */
    public function setVirtualRawContent(string $content): self
    {
        $this->virtualRawContent = $content;
        $this->json = null;
        return $this;
    }

    /** The underlying OpenSwoole or Swoole request. */
    public function swoole(): object
    {
        return $this->raw;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'get', 'post', 'header' => $this->raw->$name,
            default => null,
        };
    }
}
