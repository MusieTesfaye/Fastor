# Changelog

## Unreleased

The core was rebuilt for PHP 8.5 and 8.6. "Upgrading from 0.1" in the [README](README.md) lists
what changes for existing apps.

### Added

- `UploadedFile` parameters for files in multipart forms, `$request->uploads()` for several, and
  `TestClient::upload()`. They are in the OpenAPI document too.
- `fastor --version`.
- `TestClient` reads the `Cookie` header.

### Changed

- `CorsMiddleware` only answers preflight requests. Other `OPTIONS` requests reach the app.
- An exception handler for `ValidationException` answers with status 422 instead of 500, unless it
  sets another.
- `abort(401)` without a message answers with "Unauthorized" instead of an empty error.
- An invalid port or number of workers stops the start. Before, `--port abc` meant any free port.
- The command line writes errors to stderr.

### Fixed

- With Swoole, a worker that reached `maxMemory` crashed instead of being replaced: its running
  requests failed, and shutdown callbacks did not run.
- A form with files and no other fields was refused with status 415.
- `allow_origin: ['*']` allowed nobody.
- The OpenAPI document had an invalid schema for untyped parameters, and could use one
  `operationId` for two routes.
- An invalid `.env` file crashed the command line instead of being reported.
- `assertJson()` failed for values that are null.
