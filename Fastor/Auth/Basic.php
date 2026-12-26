<?php

declare(strict_types=1);

namespace Fastor\Auth;

use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;

/** Extracts user name and password of HTTP Basic. Checking them is up to the app. */
class Basic implements SecurityScheme
{
    /** @param bool $optional Give null, instead of an error, to clients that send nothing. */
    public function __construct(private readonly string $realm = 'API', private readonly bool $optional = false) {}

    public function __invoke(Request $request): ?BasicCredentials
    {
        $header = (string) $request->header('Authorization', '');
        if ($header === '' && $this->optional) {
            return null;
        }
        $decoded = strncasecmp($header, 'Basic ', 6) === 0 ? base64_decode(trim(substr($header, 6)), true) : false;
        if ($decoded === false || !str_contains($decoded, ':')) {
            throw new HttpException(
                401,
                'Missing or invalid Authorization Basic header',
                headers: ['WWW-Authenticate' => 'Basic realm="' . addcslashes($this->realm, '"\\') . '", charset="UTF-8"']
            );
        }

        return new BasicCredentials(...explode(':', $decoded, 2));
    }

    public function securityScheme(): array
    {
        return ['BasicAuth' => ['type' => 'http', 'scheme' => 'basic']];
    }
}
