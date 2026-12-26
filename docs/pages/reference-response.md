# Response

`Fastor\Http\Response`. Take it as a parameter, change it and return it. The methods return the response, so
calls can be chained. See [Responses](responses.md).

## Content { #content }

| Method | Sends |
|---|---|
| `json(mixed $data)` | JSON |
| `html(string $html)` | a page |
| `text(string $text)` | plain text |
| `end(string $content)` | anything. Set the `Content-Type` yourself |
| `redirect(string $url, int $code)` | the client somewhere else. 302 unless you say otherwise |
| `file(string $path, ?string $contentType, ?string $root, ?string $download)` | a file. With `root`, only from that directory. With `download`, browsers save it under this name |
| `stream(iterable $chunks, ?string $contentType)` | texts, as they come |
| `events(iterable $events)` | [server-sent events](responses.md#server-sent-events) |

## Status, headers, cookies { #headers }

| Method | Meaning |
|---|---|
| `status(int $code)` | set the status |
| `header(string $key, string $value)` | set a header, instead of an earlier value |
| `append(string $key, string $value)` | add to a header with several values, such as `Vary` |
| `cookie(string $name, string $value, int $expire, string $path, string $domain, bool $secure, bool $httponly, string $samesite)` | set a cookie. By default it ends with the browser, for all paths, `HttpOnly` and `SameSite=Lax` |

## Reading it { #reading }

For middleware, which sees the response after the handler.

| Method | Returns |
|---|---|
| `getStatusCode(): int` | the status |
| `getHeader(string $key): ?string` | one header |
| `getContent(): string` | the body. Empty for files and streams |
| `isStream(): bool` | whether the body is sent as it comes |
| `swoole(): object` | the response of the server extension |

## Event { #event }

`new Fastor\Http\Event(...)`, for `events()`.

| Option | Meaning |
|---|---|
| `mixed $data` | the content. Texts as they are, everything else as JSON |
| `?string $event` | the name, for `addEventListener()` in the browser |
| `?string $id` | sent back as `Last-Event-ID` when the browser reconnects |
| `?int $retry` | milliseconds to wait before that |
