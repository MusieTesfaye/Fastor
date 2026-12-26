# Request

`Fastor\Http\Request`. Take it as a parameter, or call `request()`.

[Parameters](path-parameters.md) are usually enough, and are validated. This is for the rest.

## Address { #address }

| Method | Returns |
|---|---|
| `method(): string` | `GET`, `POST` and so on |
| `uri(): string` | the path without the query |
| `query(?string $key, mixed $default)` | one value of the query, or all without a key |
| `path(?string $key, mixed $default)` | one path parameter, or all |
| `scheme(): string` | `http` or `https`. [Behind a proxy](middleware.md#behind-a-proxy) this needs middleware |
| `ip(): ?string` | the address of the client. The same applies |

## Headers and cookies { #headers }

| Method | Returns |
|---|---|
| `header(string $key, mixed $default)` | one header. Upper and lower case don't matter |
| `headers(): array` | all, with names in lower case |
| `cookie(string $key, mixed $default)` | one cookie |
| `cookies(): array` | all |

## Body { #body }

| Method | Returns |
|---|---|
| `json(): array` | the decoded JSON. Answers 400 or 415 if it is none |
| `post(?string $key, mixed $default)` | one field of a form, or all |
| `body(): array` | JSON or form, whatever was sent |
| `isForm(): bool` | whether it is a form |
| `rawContent(): string` | the bytes as they came |
| `uploads(string $key): array` | the files of one field, as [`UploadedFile`](#uploadedfile) |
| `files(): array` | all files, as the server extension reports them |

## Along the way { #attributes }

| Method | Meaning |
|---|---|
| `id(): string` | unique for each request, and also in the logs |
| `setAttribute(string $name, mixed $value)` | keep something for later, in middleware |
| `getAttribute(string $name, mixed $default)` | read it again |
| `swoole(): object` | the request of the server extension |

## UploadedFile { #uploadedfile }

`Fastor\Http\UploadedFile`. See [Forms and uploads](files.md).

| Property or method | Meaning |
|---|---|
| `string $name` | the name the client gave. Never use it as a path |
| `string $type` | the type the client claims |
| `int $size` | in bytes |
| `string $path` | where it is until the request ends |
| `int $error` | 0, or one of PHP's `UPLOAD_ERR_` constants |
| `contents(): string` | everything in it |
| `moveTo(string $target): void` | keep it |
