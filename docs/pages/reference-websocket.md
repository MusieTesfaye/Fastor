# WebSocket classes

For the parameters of [WebSocket](websockets.md) handlers.

## Frame { #frame }

`Fastor\WebSocket\Frame` is one message.

| Method | Returns |
|---|---|
| `data(): mixed` | the text |
| `json(): mixed` | the text, decoded as JSON |
| `opcode(): int` | 1 for text, 2 for binary data |
| `finish(): bool` | whether the message is complete |
| `fd(): int` | the number of the connection |
| `swoole(): object` | the frame of the server extension |

## Connection { #connection }

`Fastor\WebSocket\Connection` is one client. It is the same object from `onOpen` to `onClose`.

| Property or method | Meaning |
|---|---|
| `array $state` | keep what you know about the client here |
| `int $fd` | the number of the connection |
| `send(mixed $data): bool` | false if the client is gone |
| `join(string $room)`, `leave(string $room)` | enter and leave rooms. Leaving on disconnect is automatic |
| `rooms(): array` | where it is |
| `close(int $code, string $reason)` | disconnect it |

## Broadcast { #broadcast }

`Fastor\WebSocket\Broadcast` reaches many clients, on all workers of the server. It can be a parameter of
normal routes too.

| Method | Reaches |
|---|---|
| `room(string $room): Broadcast` | limits the calls below to one room |
| `all(mixed $data)` | everyone |
| `emit(string $event, mixed $data)` | everyone, with `{"event": ..., "data": ...}` |
| `to(array $fds, mixed $data)` | these connections |
| `except(array $excludeFds, mixed $data)` | everyone else |

## Close codes { #codes }

| Code | Meaning |
|---|---|
| 1000 | normal |
| 1008 | the client sent faster than its messages could be handled |
| 1012 | the server restarts. Connect again |
