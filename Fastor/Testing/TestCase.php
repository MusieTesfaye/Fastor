<?php

declare(strict_types=1);

namespace Fastor\Testing;

use Fastor\App;

/** Shortcuts to a TestClient for the app that was created last. */
class TestCase
{
    protected function get(string $uri, array $headers = []): TestResponse
    {
        return $this->client()->get($uri, $headers);
    }

    /** Send a form. */
    protected function post(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->client()->post($uri, $data, $headers);
    }

    protected function json(string $method, string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->client()->json($method, $uri, $data, $headers);
    }

    protected function call(string $method, string $uri, array $headers = []): TestResponse
    {
        return $this->client()->request($method, $uri, headers: $headers);
    }

    private function client(): TestClient
    {
        static $clients = new \WeakMap();

        return $clients[App::getInstance()] ??= new TestClient(App::getInstance());
    }
}
