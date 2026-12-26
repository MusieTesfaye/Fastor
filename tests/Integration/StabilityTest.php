<?php

namespace Tests\Integration;

use Fastor\App;
use Fastor\Attributes\Cookie;
use Fastor\Exceptions\ValidationException;
use Fastor\Middleware\CorsMiddleware;
use Fastor\Testing\TestCase;

/** Problems found while preparing the stable release. */
class StabilityTest extends TestCase
{
    public function testErrors()
    {
        $app = new App();
        $app->get('/abort', fn() => abort(401));
        $app->get('/number', fn(int $n) => ['v' => null]);
        $this->get('/abort')->assertStatus(401)->assertJson(['error' => 'Unauthorized']);

        $app->exceptionHandler(ValidationException::class, fn(ValidationException $e) => ['mine' => true]);
        $this->get('/number?n=x')->assertStatus(422)->assertJson(['mine' => true]);

        $this->get('/number?n=1')->assertJson(['v' => null]);
        $this->fails(fn() => $this->get('/number?n=1')->assertJson(['missing' => null]), 'no key');
    }

    public function testCors()
    {
        $app = new App();
        $app->addMiddleware(new CorsMiddleware(['allow_origin' => ['*']]));
        $app->addRoute('OPTIONS', '/x', fn() => 'mine');
        $this->call('OPTIONS', '/x')->assertStatus(200)->assertContent('"mine"');
        $response = $this->call('OPTIONS', '/x', ['Origin' => 'https://a.test', 'Access-Control-Request-Method' => 'PUT'])->assertStatus(204);
        $this->same('*', $response->response()->getHeader('Access-Control-Allow-Origin'));
        $this->fails(fn() => new CorsMiddleware(['allow_origin' => ['*'], 'allow_credentials' => true]), 'allow_credentials');
    }

    public function testCookies()
    {
        $app = new App();
        $app->get('/', fn(#[Cookie] string $sid, #[Cookie] string $b = '') => [$sid, $b]);
        $this->get('/', ['Cookie' => 'sid=a%20b; b=c=d'])->assertContent('["a b","c=d"]');
        $this->get('/')->assertStatus(422);
    }

    public function testOpenApi()
    {
        $app = new App(docs: true);
        $app->get('/a/b', fn($q = null) => 1);
        $app->get('/a_b', fn() => 1);
        $content = $this->get('/openapi.json')->getContent();
        $this->same(false, str_contains($content, '"schema":[]'));
        $paths = json_decode($content, true)['paths'];
        $this->same(['get_a_b', 'get_a_b_2'], [$paths['/a/b']['get']['operationId'], $paths['/a_b']['get']['operationId']]);
    }

    public function testNumbers()
    {
        foreach ([0, 70000] as $port) {
            $this->fails(fn() => new App()->run(port: $port), 'Invalid port');
        }
        // As from "fastor run --port abc".
        $previous = $_ENV['PORT'] ?? null;
        $_ENV['PORT'] = 'abc';
        try {
            $this->fails(fn() => new App()->run(), 'Invalid port');
        } finally {
            unset($_ENV['PORT']);
            $previous === null || $_ENV['PORT'] = $previous;
        }
        $this->fails(fn() => new App(workers: 0)->run(port: 8000), 'Invalid workers');
    }

    private function fails(callable $callback, string $message): void
    {
        try {
            $callback();
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), $message)) {
                return;
            }
            throw $e;
        }
        throw new \Exception("Expected an exception with '$message'");
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->testErrors();
        $this->testCors();
        $this->testCookies();
        $this->testOpenApi();
        $this->testNumbers();
        echo "PASSED\n";
    }
}
