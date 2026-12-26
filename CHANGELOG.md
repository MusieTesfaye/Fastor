# Changelog

## 0.2.0 - 2026-12-26

The core was rebuilt for PHP 8.5 and 8.6. "Upgrading from 0.1" in the [README](README.md) lists
what changes for existing apps.

### Added

- One `fastor` command for all projects, installed with `composer global require fastor/fastor`. A project
  needs no `vendor` directory, and one that has its own Fastor gets that version.
- Documentation site in `docs/`, with a tutorial, guides and a reference. Its examples are tests.
- `examples/shop.php`, an API with logins, uploads and validation to try in Swagger UI.
- `/docs` works without internet access. Swagger UI is part of the package.
- `UploadedFile` parameters for files in multipart forms, `$request->uploads()` for several, and
  `TestClient::upload()`. They are in the OpenAPI document too.
- `fastor dev` starts the server again when a file changes.
- Authentication: `Basic`, `OAuth2`, `PasswordForm`, API keys in cookies, and `optional: true`.
- `dependencies:` for routers and routes, and `responses:` for routers.
- `#[Body] string $title` for one field of a body, and `#[Body(listOf: UploadedFile::class)]`.
- Constraints `Url`, `Uuid`, `GreaterThan`, `LessThan`, `MultipleOf`, `Each` and `Doc`, and the
  interface `ValidatesItself` for rules about several fields.
- `$response->events()` for server-sent events, `$app->static()`, and `download:` for files.
- Named routes with `$app->url()`, `description:`, `deprecated:` and `new App(openapi: [...])`.
- `$app->settings()` fills a class from the environment.
- `TrustedProxyMiddleware`, `TrustedHostMiddleware`, `HttpsRedirectMiddleware`, `$request->scheme()`.
- `TestClient::websocket()`.
- `fastor --version`.
- `TestClient` reads the `Cookie` header.

### Changed

- `CorsMiddleware` only answers preflight requests. Other `OPTIONS` requests reach the app.
- An exception handler for `ValidationException` answers with status 422 instead of 500, unless it
  sets another.
- `abort(401)` without a message answers with "Unauthorized" instead of an empty error.
- An invalid port or number of workers stops the start. Before, `--port abc` meant any free port.
- The command line writes errors to stderr.
- `fastor init` writes a `main.php` that does not load `vendor/autoload.php`, for `fastor dev` and `fastor run`.

### Fixed

- Dates in input classes follow the same rules as query parameters: `2026-01-31` works, and February
  30 is refused. Before, it silently became March 2.
- A server took up to 15 seconds to stop, longer than `docker stop` waits. Now it is about one.
- With Swoole, a worker that reached `maxMemory` crashed instead of being replaced: its running
  requests failed, and shutdown callbacks did not run.
- A form with files and no other fields was refused with status 415.
- `allow_origin: ['*']` allowed nobody.
- The OpenAPI document had an invalid schema for untyped parameters, and could use one
  `operationId` for two routes.
- An invalid `.env` file crashed the command line instead of being reported.
- `assertJson()` failed for values that are null.
