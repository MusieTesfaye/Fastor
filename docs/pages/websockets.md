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

## Who may connect

Middleware, router dependencies and `onOpen` run while the client is still connecting. If one refuses,
the client gets an HTTP error and is never connected.

Browsers can only connect from a page on the same host. Allow others by name:
`new App(webSocketOrigins: ['https://app.example.com'])`.

## Several servers

Broadcasts reach all workers of one server. With more than one server, pass the messages through
something like Redis.

Connections end when you deploy, so clients should reconnect. They see close code 1012.

## Testing

```php after
$ann = $client->websocket('/rooms/red?user=ann');
$bob = $client->websocket('/rooms/red?user=bob');

$ann->send('Hello');

assert($bob->receiveJson() === ['event' => 'message', 'data' => ['from' => 'ann', 'text' => 'Hello']]);

$client->websocket('/rooms/red')->response->assertStatus(401);
```
