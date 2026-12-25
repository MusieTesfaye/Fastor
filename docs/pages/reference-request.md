# Request and Response

Parameters are usually enough. These objects are for the rest.

## Request { #request }

| Method | |
|---|---|
| `method()`, `uri()` | `GET`, and the path without the query |
| `query($name)`, `path($name)`, `post($name)` | one value, or all without a name |
| `header($name)`, `headers()`, `cookie($name)`, `cookies()` | |
| `json()`, `body()`, `rawContent()` | the body: decoded JSON, JSON or form, or as it came |
| `uploads($name)` | a list of `UploadedFile` |
| `ip()`, `scheme()` | of the client. [Behind a proxy](middleware.md#behind-a-proxy) this needs middleware |
| `id()` | unique, and also in the logs |
| `getAttribute($name)`, `setAttribute($name, $value)` | your own data, from middleware to handler |
| `swoole()` | the object of the server extension |

## Response { #response }

All return the response, so calls can be chained.

| Method | |
|---|---|
| `json($data)`, `html($html)`, `text($text)` | set the body |
| `status($code)`, `header($name, $value)` | |
| `append($name, $value)` | add to a header with several values, such as `Vary` |
| `cookie($name, $value, $expire, $path, $domain, $secure, $httponly, $samesite)` | |
| `redirect($url, $code)` | |
| `file($path, $contentType, $root, $download)` | |
| `stream($chunks, $contentType)`, `events($events)` | send as it comes |

## UploadedFile { #uploadedfile }

`$name`, `$type`, `$size` and `$path`. `contents()` reads it, and `moveTo($target)` keeps it.
