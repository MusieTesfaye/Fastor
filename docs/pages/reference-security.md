# Security classes

In `Fastor\Auth`. Register one with `$app->provide('auth', ...)`, and read the credentials with `#[Auth]`.
See [Security](security.md).

All have `bool $optional`. With it, clients that send nothing give null and not a 401.

## Schemes { #schemes }

| Class | `#[Auth]` gives |
|---|---|
| `new Bearer(bool $optional)` | the token from `Authorization: Bearer ...` |
| `new Basic(string $realm, bool $optional)` | `BasicCredentials` |
| `new ApiKey(string $name, string $in, bool $optional)` | the key. `in` is `header`, `query` or `cookie` |
| `OAuth2::password(string $tokenUrl, array $scopes, bool $optional)` | the token. `/docs` can log in with name and password |
| `OAuth2::authorizationCode(string $authorizationUrl, string $tokenUrl, array $scopes, bool $optional)` | the token. `/docs` sends users to the login page of another service |
| `new OAuth2(array $flows, bool $optional)` | the token. The flows are those of OpenAPI |

Scopes are only for the documentation. Check them in a dependency.

## Your own scheme { #own }

Any class with `__invoke(Request $request)` can be registered. Add `securityScheme(): array`, which returns a
security scheme of OpenAPI, and `/docs` knows it.

## BasicCredentials { #basiccredentials }

| Property or method | Meaning |
|---|---|
| `string $username`, `string $password` | what was sent |
| `matches(string $username, string $password): bool` | compares both in constant time |

## PasswordForm { #passwordform }

The form that OAuth2 clients send to the token route.

| Property or method | Meaning |
|---|---|
| `string $username`, `string $password` | what the user entered |
| `string $scope` | what is asked for, separated by spaces |
| `scopes(): array` | the same as a list |
| `?string $grant_type` | `password` |
| `?string $client_id`, `?string $client_secret` | of the program, if it has them |
