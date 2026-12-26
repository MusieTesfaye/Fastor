# Upgrading from 0.1

The core was rebuilt. PHP 8.5 or 8.6 is required.

| Before | Now |
|---|---|
| `registerDependency()` | `provide()` for something per request, `singleton()` for something shared |
| `getDependency()` | `resolve()` |
| `enableDebug()`, `disableLogging()` | `new App(debug: true)`, `new App(accessLog: false)` |
| `configure([...])` | `new App(settings: [...])` |
| `useFileCache()`, `useRedisCache()`, `cache()` | register the PSR-16 cache you like |
| `fastor start --reload` | `fastor dev` |

## Look at these places

- **Dependencies are created per request.** Before, the first result was reused for everyone,
  including auth tokens. Mark classes that are safe to share with `#[Singleton]`.
- **Classes in `GET` and WebSocket handlers** need `#[Query]`, `#[Body]` or a registration.
- **`/docs`** is only there in development, or with `docs: true`.
- **JSON bodies** need `Content-Type: application/json`.
- **Cookies** are `HttpOnly` and `SameSite=Lax` by default.
- **`/users/`** redirects to `/users`.
- **`%2F` in a path parameter** does not match `{name}`. Use `{name:.+}`.
- **WebSocket middleware runs**, other origins are refused, and refused clients get an HTTP error. The
  handler is only called for messages. Use `onOpen` for new connections.
- **Response models convert.** `#[Response]` and `response:` change what a handler returns. A return
  type only documents it.
- **Background tasks** run in the same worker. There are no task workers.

The [changelog](https://github.com/MusieTesfaye/Fastor/blob/main/CHANGELOG.md) has everything.
