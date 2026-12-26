<?php

namespace Tests\Integration;

use Fastor\App;
use Fastor\Http\Request;
use Fastor\Testing\{TestCase, TestClient};
use Fastor\WebSocket\{Broadcast, Connection, Frame};

class WebSocketTest extends TestCase
{
    public function testClient()
    {
        $app = new App();
        $closed = [];
        $app->websocket('/rooms/{room}',
            function (Frame $frame, string $room, Connection $client, Broadcast $broadcast) {
                match ($frame->data()) {
                    'crash' => throw new \Exception('secret'),
                    'bye' => $client->close(4001),
                    default => $broadcast->room($room)->emit('said', [$client->state['user'], $frame->data()]),
                };
                return $frame->data() === 'bye' ? 'last words' : null;
            },
            onOpen: function (Request $request, Connection $client, string $room) {
                $client->state['user'] = $request->query('user') ?? abort(401);
                $client->join($room);
                return 'welcome';
            },
            onClose: function (Connection $client, Broadcast $broadcast, string $room) use (&$closed) {
                $closed[] = $client->state['user'];
                $broadcast->room($room)->emit('left', $client->state['user']);
            },
        );
        $client = new TestClient($app);

        $this->same(401, $client->websocket('/rooms/a')->response->response()->getStatusCode());
        $client->websocket('/nowhere')->response->assertStatus(404);
        $client->websocket('/rooms/a?user=x', ['Origin' => 'https://evil.test'])->response->assertStatus(403);

        $ann = $client->websocket('/rooms/a?user=ann');
        $bob = $client->websocket('/rooms/a?user=bob');
        $eve = $client->websocket('/rooms/b?user=eve');
        $this->same(['welcome', 'welcome', 'welcome', null], [$ann->receive(), $bob->receive(), $eve->receive(), $eve->receive()]);
        $ann->send('hi');
        $this->same(['event' => 'said', 'data' => ['ann', 'hi']], $bob->receiveJson());
        $this->same(null, $eve->receive());

        $this->same(false, str_contains((string) $eve->send('crash')->receive(), 'secret'));
        $bob->send('bye');
        $this->same([false, 4001], [$bob->isConnected(), $bob->closeCode()]);
        $ann->receive();
        $this->same(['event' => 'left', 'data' => 'bob'], $ann->receiveJson());
        $ann->close();
        $this->same(['bob', 'ann'], $closed);
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->testClient();
        echo "PASSED\n";
    }
}
