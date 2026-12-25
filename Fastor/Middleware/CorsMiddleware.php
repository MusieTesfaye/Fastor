<?php

declare(strict_types=1);

namespace Fastor\Middleware;

use Fastor\Http\Request;
use Fastor\Http\Response;

class CorsMiddleware
{
    private readonly array $config;

    /**
     * @param array{allow_origin?: string|list<string>, allow_methods?: string, allow_headers?: string,
     *     allow_credentials?: bool, expose_headers?: string, max_age?: int} $options
     */
    public function __construct(array $options = [])
    {
        $this->config = $options + [
            'allow_origin' => '*',
            'allow_methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'allow_headers' => 'Content-Type, Authorization, X-Requested-With',
            'allow_credentials' => false,
            'expose_headers' => '',
            'max_age' => 86400,
        ];
        if ($this->config['allow_credentials'] && $this->config['allow_origin'] === '*') {
            throw new \InvalidArgumentException('CORS: allow_credentials needs a list of allowed origins, not "*"');
        }
    }

    public function __invoke(Request $request, callable $next): mixed
    {
        if ($request->method() === 'OPTIONS') {
            $response = $request->scope->response->status(204)->end();
            $response
                ->header('Access-Control-Allow-Methods', $this->config['allow_methods'])
                ->header('Access-Control-Allow-Headers', $this->config['allow_headers'])
                ->header('Access-Control-Max-Age', (string) $this->config['max_age']);
        } else {
            $response = $next($request);
        }

        $this->allowOrigin($request, $response);

        return $response;
    }

    private function allowOrigin(Request $request, Response $response): void
    {
        $allowed = $this->config['allow_origin'];
        if (is_array($allowed)) {
            // The answer differs per origin, so shared caches must not mix them up.
            $response->header('Vary', 'Origin');
            $origin = $request->header('origin');
            if (!in_array($origin, $allowed, true)) {
                return;
            }
            $allowed = $origin;
        }

        $response->header('Access-Control-Allow-Origin', $allowed);
        if ($this->config['allow_credentials']) {
            $response->header('Access-Control-Allow-Credentials', 'true');
        }
        if ($this->config['expose_headers'] !== '') {
            $response->header('Access-Control-Expose-Headers', $this->config['expose_headers']);
        }
    }
}
