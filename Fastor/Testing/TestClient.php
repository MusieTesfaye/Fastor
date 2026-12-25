<?php

declare(strict_types=1);

namespace Fastor\Testing;

use Fastor\App;
use Fastor\Http\Request;
use Fastor\Http\Response;

/**
 * Sends requests to an app without a server or extension, from any test framework:
 *
 *     $client = TestClient::load(__DIR__ . '/../main.php');
 *     $client->app->override(current_user(...), fn() => new User('ann'));
 *     $client->json('POST', '/items', ['name' => 'pen'])->assertStatus(201);
 */
final class TestClient
{
    /** Runs the startup callbacks. Call close() to run the shutdown callbacks. */
    public function __construct(public readonly App $app)
    {
        $app->startup();
    }

    /** Load the file that creates the app. Its run() does nothing here. */
    public static function load(string $file): self
    {
        return new self(App::load($file));
    }

    public function close(): void
    {
        $this->app->shutdown();
    }

    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->request('GET', $uri, headers: $headers);
    }

    /** Send a form. */
    public function post(string $uri, array $form = [], array $headers = []): TestResponse
    {
        return $this->request('POST', $uri, $form, headers: $headers);
    }

    public function json(string $method, string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->request(
            $method,
            $uri,
            body: json_encode($data, JSON_THROW_ON_ERROR),
            headers: $headers + ['Content-Type' => 'application/json']
        );
    }

    public function request(string $method, string $uri, ?array $form = null, string $body = '', array $headers = []): TestResponse
    {
        $this->app->boot(); // Mistakes in the app are exceptions here, not a response with status 500.
        $response = new Response(new RawResponse());
        $this->app->handle(
            new Request(new RawRequest($method, $uri, array_change_key_case($headers, CASE_LOWER), $form, $body)),
            $response
        );

        return new TestResponse($response);
    }
}
