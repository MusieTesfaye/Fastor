# Testing classes

In `Fastor\Testing`. See [Testing](testing.md).

## TestClient { #testclient }

| Property or method | Meaning |
|---|---|
| `TestClient::load(string $file)` | loads your `main.php` without starting a server |
| `new TestClient(App $app)` | for an app that you have |
| `App $app` | the app, for `override()` |
| `get(string $uri, array $headers)` | a `GET` request |
| `post(string $uri, array $form, array $headers)` | sends a form |
| `json(string $method, string $uri, mixed $data, array $headers)` | sends JSON |
| `upload(string $uri, array $files, array $form, array $headers, string $method)` | sends files: `['photo' => 'cat.png']` |
| `request(string $method, string $uri, ?array $form, string $body, array $headers, array $files)` | anything else |
| `websocket(string $uri, array $headers)` | connects a [`TestWebSocket`](#testwebsocket) |
| `close()` | disconnects WebSockets and runs the shutdown callbacks |

## TestResponse { #testresponse }

| Method | Meaning |
|---|---|
| `assertStatus(int $code)` | throws if it is another. Returns the response, like the next two |
| `assertJson(array $data)` | these values are in the JSON |
| `assertContent(string $content)` | the body is exactly this |
| `json(): array` | the decoded body |
| `getContent(): string` | the body |
| `response(): Response` | the [response](reference-response.md#reading), with its headers |

## TestWebSocket { #testwebsocket }

| Property or method | Meaning |
|---|---|
| `TestResponse $response` | of the handshake. A refused client has a status such as 401 there |
| `isConnected(): bool` | whether it is connected |
| `send(mixed $data)` | sends a message, and waits until it was handled |
| `receive(): ?string` | the next message, or null if there is none |
| `receiveJson(): mixed` | the same, decoded |
| `close()` | disconnects |
| `closeCode(): ?int` | why the server disconnected it |
