<?php

declare(strict_types=1);

namespace Fastor\Auth;

use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;

/** Extracts an API key from a header or the query string. Checking it is up to the app. */
class ApiKey implements SecurityScheme
{
    /** @param 'header'|'query' $in */
    public function __construct(
        private readonly string $name = 'X-API-Key',
        private readonly string $in = 'header'
    ) {}

    public function __invoke(Request $request): string
    {
        $value = $this->in === 'header' ? $request->header($this->name) : $request->query($this->name);
        if (!is_string($value) || $value === '') {
            throw new HttpException(401, "Missing API Key ({$this->name} in {$this->in})");
        }

        return $value;
    }

    public function securityScheme(): array
    {
        // Named after the key: an API can have several.
        return [preg_replace('/[^\w.-]/', '_', "ApiKey_{$this->in}_{$this->name}") => ['type' => 'apiKey', 'in' => $this->in, 'name' => $this->name]];
    }
}
