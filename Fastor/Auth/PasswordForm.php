<?php

declare(strict_types=1);

namespace Fastor\Auth;

/** The form that OAuth2 clients send to get a token for a user name and password. */
final class PasswordForm
{
    public function __construct(
        public string $username,
        #[\SensitiveParameter] public string $password,
        public string $scope = '',
        public ?string $grant_type = null,
        public ?string $client_id = null,
        #[\SensitiveParameter] public ?string $client_secret = null,
    ) {}

    /** @return list<string> */
    public function scopes(): array
    {
        return preg_split('/\s+/', $this->scope, flags: PREG_SPLIT_NO_EMPTY);
    }
}
