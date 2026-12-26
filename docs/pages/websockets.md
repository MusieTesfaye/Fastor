# WebSockets

A WebSocket stays open, and both sides can send at any time. The handler is called for every message,
with parameters like those of a route.

```php
use Fastor\Http\Request;
use Fastor\WebSocket\{Broadcast, Connection, Frame};

$app->websocket(
    '/rooms/{room}',
    function (Frame $frame, string $room, Connection $client, Broadcast $broadcast) {
        $broadcast->room($room)->emit('message', [
            'from' => $client->state['user'],
            'text' => $frame->data(),
        ]);
    },
    onOpen: function (Request $request, Connection $client, string $room) {
        $client->state['user'] = $request->query('user') ?? abort(401);
        $client->join($room);
    },
    onClose: function (Connection $client, string $room, Broadcast $broadcast) {
        $broadcast->room($room)->emit('left', $client->state['user']);
    },
);
```

- What the handler returns is sent to this client. Return nothing to stay silent.
- `$client->state` keeps what you know about the client until it leaves.
- `$broadcast->room($room)` reaches everyone who joined the room, and `$broadcast->all()` everyone.
- Messages of one client are handled in order.

In the browser:

```js
const socket = new WebSocket('ws://localhost:8000/rooms/red?user=ann')
socket.onmessage = (event) => console.log(JSON.parse(event.data))
socket.onopen = () => socket.send('Hello')
```

## Messages with a type

`$frame->json()` decodes a message. Most apps send objects with a `type`, and handle each kind:

```php
$app->websocket('/board', function (Frame $frame, Connection $client, Broadcast $broadcast) {
    $message = $frame->json();

    return match ($message['type'] ?? null) {
        'join' => $client->join($message['room']),
        'draw' => $broadcast->room($message['room'])->emit('draw', $message['line']),
        'ping' => ['type' => 'pong'],
        default => ['error' => 'Unknown type'],
    };
});
```

Clients can send anything. Check what you use, as with every input.

## Who gets it

| Call | Reaches |
|---|---|
| `return $data` | the sender |
| `$client->send($data)` | this client, at any time |
| `$broadcast->room('red')->all($data)` | everyone in the room |
| `$broadcast->room('red')->except([$client->fd], $data)` | everyone in the room but the sender |
| `$broadcast->all($data)` | everyone |
| `->emit('name', $data)` | the same as `all()`, as `{"event": "name", "data": ...}` |

Texts are sent as they are, and everything else as JSON. Routes can broadcast as well: take a `Broadcast`
as a parameter of any handler.

## Who may connect

Middleware, router dependencies and `onOpen` run while the client is still connecting. If one refuses,
the client gets an HTTP error and is never connected.

Browsers can only connect from a page on the same host. Allow others by name:
`new App(webSocketOrigins: ['https://app.example.com'])`.

## Several servers

Broadcasts reach all workers of one server. With more than one server, pass the messages through
something like Redis.

Connections end when you deploy, so clients should reconnect. They see close code 1012.

## When a client disappears

A phone that loses its network does not say goodbye. The server sends pings, and closes connections that no
longer answer. `onClose` runs then too.

In the browser, reconnect after a pause that grows, so that a restart does not bring everyone back at the
same moment:

```js
let wait = 1000
function connect() {
  const socket = new WebSocket('wss://example.com/rooms/red')
  socket.onopen = () => { wait = 1000 }
  socket.onclose = () => { setTimeout(connect, wait + Math.random() * 1000); wait = Math.min(wait * 2, 30000) }
}
connect()
```

## Limits

A message can be as large as a request, `maxBodySize`. A client that sends faster than the handler can
work is disconnected with code 1008 when 100 messages wait.

## Testing

```php after
$ann = $client->websocket('/rooms/red?user=ann');
$bob = $client->websocket('/rooms/red?user=bob');

$ann->send('Hello');

assert($bob->receiveJson() === ['event' => 'message', 'data' => ['from' => 'ann', 'text' => 'Hello']]);

$client->websocket('/rooms/red')->response->assertStatus(401);
```
