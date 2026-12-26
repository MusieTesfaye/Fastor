# Performance

Fastor is fast without tuning, because the app stays in memory between requests. These are the things that
matter after that.

## Turn on OPcache and JIT

PHP does not use them on the command line by default:

```ini
opcache.enable_cli=1
opcache.jit=tracing
opcache.jit_buffer_size=64M
```

## Workers

There is one per CPU core, which is right when handlers calculate. When they mostly wait, one worker
handles hundreds of requests at a time, and more workers don't help.

In a container, set the number yourself with `FASTOR_WORKERS`. PHP often sees all cores of the machine,
and not only those that the container may use.

## Find what is slow

The access log has the time of every request:

```json
{"timestamp":"2026-01-31T10:00:00+00:00","level":"INFO","request_id":"0438f5a91ca37c80","message":"GET /items 200 1.2ms"}
```

It is almost always the database. Look at the queries before anything else.

## Wait for several things at once

Two calls of 100 ms take 200 ms one after another, and 100 ms together.
[How requests run](concurrency.md#several-things-at-once) shows how.

## Don't block the worker

While a handler calculates, its worker does nothing else. Waiting for the network is fine, but these block:

- long loops, image processing, large PDF files
- extensions that bring their own network code, such as `mongodb`
- `password_hash()`, by design about 50 to 250 ms. Limit login attempts for this reason too

Move long work to a queue with workers of its own.

## Send less

- `yield` large exports instead of collecting them. See [Streams](responses.md#streams).
- Let nginx compress, and serve static files.
- Limit lists: `#[Range(1, 100)] int $limit = 20`.
- [ETags](recipe-etag.md) save sending what the client already has.

## Measure

```bash
wrk -t4 -c100 -d10s http://localhost:8000/items
```

Measure with `fastor run`, not with `fastor dev`, and from another machine if you can. Compare with your
own numbers from before a change. Those of other people tell you little about your app.
