<?php

declare(strict_types=1);

namespace Fastor\Auth;

use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;

/** Extracts the token of the Authorization header. Checking it is up to the app. */
class Bearer implements SecurityScheme
{
    public function __invoke(Request $request): string
    {
        $header = (string) $request->header('Authorization', '');
        if (strncasecmp($header, 'Bearer ', 7) !== 0 || ($token = trim(substr($header, 7))) === '') {
            throw new HttpException(
                401,
                'Missing or invalid Authorization Bearer header',
                headers: ['WWW-Authenticate' => 'Bearer']
            );
        }

        return $token;
    }

    public function securityScheme(): array
    {
        return ['BearerAuth' => ['type' => 'http', 'scheme' => 'bearer']];
    }
}
