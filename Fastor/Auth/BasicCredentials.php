<?php

declare(strict_types=1);

namespace Fastor\Auth;

final readonly class BasicCredentials
{
    public function __construct(public string $username, #[\SensitiveParameter] public string $password) {}

    /** Takes the same time whatever is wrong, so nobody can guess it bit by bit. */
    public function matches(string $username, #[\SensitiveParameter] string $password): bool
    {
        $sameName = hash_equals($username, $this->username);

        return hash_equals($password, $this->password) && $sameName;
    }
}
