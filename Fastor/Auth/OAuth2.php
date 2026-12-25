<?php

declare(strict_types=1);

namespace Fastor\Auth;

/**
 * A bearer token that /docs can get by itself. Issuing and checking tokens is
 * up to the app:
 *
 *     $app->provide('auth', OAuth2::password(tokenUrl: '/token'));
 *     $app->post('/token', fn(PasswordForm $form) => ['access_token' => ..., 'token_type' => 'bearer']);
 */
class OAuth2 extends Bearer
{
    /** @param array<string, array> $flows OpenAPI flows, by name. */
    public function __construct(private readonly array $flows, bool $optional = false)
    {
        parent::__construct($optional);
    }

    /** @param array<string, string> $scopes Name => description. */
    public static function password(string $tokenUrl, array $scopes = [], bool $optional = false): self
    {
        return new self(['password' => ['tokenUrl' => $tokenUrl, 'scopes' => (object) $scopes]], $optional);
    }

    /** @param array<string, string> $scopes Name => description. */
    public static function authorizationCode(string $authorizationUrl, string $tokenUrl, array $scopes = [], bool $optional = false): self
    {
        return new self(['authorizationCode' => [
            'authorizationUrl' => $authorizationUrl,
            'tokenUrl' => $tokenUrl,
            'scopes' => (object) $scopes,
        ]], $optional);
    }

    public function securityScheme(): array
    {
        return ['OAuth2' => ['type' => 'oauth2', 'flows' => $this->flows]];
    }
}
