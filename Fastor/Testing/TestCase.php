<?php

declare(strict_types=1);

namespace Fastor\Testing;

use Fastor\App;
use Fastor\Http\Request;

/** Sends requests to the app without a server. */
class TestCase
{
    protected function get(string $uri, array $headers = []): TestResponse
    {
        return $this->call('GET', $uri, [], $headers);
    }

    /** Sent as a form, unless the Content-Type header says JSON. */
    protected function post(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call('POST', $uri, $data, $headers);
    }

    /** Send a JSON body. */
    protected function json(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call($method, $uri, $data, $headers + ['Content-Type' => 'application/json']);
    }

    /** Without a body, $data is added to the query string. */
    protected function call(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $post = null;
        $body = '';

        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            if ($data !== []) {
                $uri .= (str_contains($uri, '?') ? '&' : '?') . http_build_query($data);
            }
        } elseif (str_contains($headers['content-type'] ?? '', 'json')) {
            $body = json_encode($data, JSON_THROW_ON_ERROR);
        } else {
            $post = $data;
        }

        return new TestResponse(App::getInstance()->handleVirtualRequest(
            new Request(new RawRequest($method, $uri, $headers, $post, $body))
        ));
    }
}
