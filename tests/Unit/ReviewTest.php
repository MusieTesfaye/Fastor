<?php

namespace Tests\Unit;

use Fastor\App;
use Fastor\Attributes\{Body, Query, Singleton};
use Fastor\Auth\ApiKey;
use Fastor\BackgroundTasks;
use Fastor\Exceptions\HttpException;
use Fastor\Http\{Request, Response};
use Fastor\Logging\Logger;
use Fastor\Middleware\{CorsMiddleware, SecurityHeadersMiddleware};
use Fastor\Runtime\Pool;
use Fastor\Testing\{RawResponse, TestCase, TestClient};
use Fastor\Validation\Attributes\{Max, Min, Range};
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

class Gate { public bool $isAdmin = false; }
class Stateful { public array $seen = []; }
#[Singleton] class Counter { public int $n = 0; }
class Hidden { public string $name; private bool $admin = false; }
class HalfHidden { public string $name; public private(set) string $role = 'user'; }
class WithConstructor { private bool $admin = false; public function __construct(public string $name) {} public function admin(): bool { return $this->admin; } }
class Small { public function __construct(#[Range(1, 9)] public int $n) {} }
class NotPromoted { public int $n; public function __construct(#[Range(1, 9)] int $n) { $this->n = $n; } }
class Unchecked { public int $m; public function __construct(#[Range(1, 9)] int $n) { $this->m = $n; } }
class PrivateParent { public function __construct(private int $secret = 0, public string $name = '') {} public function secret(): int { return $this->secret; } }
class PrivateChild extends PrivateParent {}
class Address { public string $city = 'x'; }
class FullAddress extends Address { public string $doorCode = '1234'; }
class Person { public string $name = 'ann'; public Address $address; }
class ValidationError { public string $mine; }
class Tags { /** @var list<string> */ public array $tags = []; }

final class MemoryLogger extends AbstractLogger
{
    public array $entries = [];
    public function log($level, string|\Stringable $message, array $context = []): void { $this->entries[] = [$level, (string) $message, $context]; }
}

/** One test for every problem that the reviews of the architecture and security found. */
class ReviewTest extends TestCase
{
    /** ?isAdmin=1 used to fill in a service that nobody had registered. */
    public function testServicesAreNotInput()
    {
        $this->failsAtBoot(fn(App $a) => $a->get('/', fn(Gate $gate) => $gate), '#[Query]');
        $this->failsAtBoot(fn(App $a) => $a->post('/', fn(Small $a, Gate $gate) => 1), 'request body');
        $this->failsAtBoot(fn(App $a) => $a->websocket('/', fn(Gate $gate) => 1), '#[Query]');

        $app = new App();
        $app->get('/marked', fn(#[Query] Gate $gate) => $gate);
        $app->provide(Stateful::class);
        $app->provide('gate', fn(Gate $gate) => $gate);
        $app->post('/dependency', fn(#[\Fastor\Depends\Depends('gate')] Gate $gate) => $gate);
        $this->get('/marked?isAdmin=1')->assertJson(['isAdmin' => true]);
        $this->json('POST', '/dependency', ['isAdmin' => true])->assertJson(['isAdmin' => false]);
    }

    public function testNothingIsSharedUnlessDeclared()
    {
        $app = new App();
        $app->get('/s', function (#[\Fastor\Depends\Depends(Stateful::class)] Stateful $s) { $s->seen[] = 1; return count($s->seen); });
        $app->get('/c', fn(Counter $c) => ++$c->n);
        $app->singleton('user', fn() => request()->header('x-user'));
        $app->get('/u', fn(#[\Fastor\Depends\Depends('user')] $user) => $user);
        $app->singleton('via-app', fn() => app()->resolve('current'));
        $app->provide('current', fn(Request $r) => $r->header('x-user'));
        $app->get('/v', fn(#[\Fastor\Depends\Depends('via-app')] $user) => $user);

        $this->get('/s')->assertContent('1');
        $this->get('/s')->assertContent('1');
        $this->get('/c')->assertContent('1');
        $this->get('/c')->assertContent('2');
        // Would hand the first user to everyone after them.
        $this->get('/u', ['x-user' => 'ann'])->assertStatus(500);
        $this->get('/v', ['x-user' => 'ann'])->assertStatus(500);
    }

    public function testInputCannotReachPrivateProperties()
    {
        $this->failsAtBoot(fn(App $a) => $a->post('/', fn(Hidden $x) => 1), '$admin');
        $this->failsAtBoot(fn(App $a) => $a->post('/', fn(HalfHidden $x) => 1), '$role');
        $this->failsAtBoot(fn(App $a) => $a->post('/', fn(#[Body(listOf: Hidden::class)] array $x) => 1), '$admin');
        $app = new App();
        $app->post('/', fn(WithConstructor $x) => $x->admin());
        $this->json('POST', '/', ['name' => 'x', 'admin' => true])->assertContent('false');
    }

    public function testConstraintsAreNeverIgnored()
    {
        $app = new App();
        $app->post('/list', fn(#[Body(listOf: Small::class)] #[Max(1)] array $x) => 1);
        $app->post('/plain', fn(NotPromoted $x) => $x->n);
        $app->post('/child', fn(PrivateChild $x) => [$x->name, $x->secret()]);
        $this->json('POST', '/list', [['n' => 1]])->assertStatus(200);
        $this->json('POST', '/list', [['n' => 1], ['n' => 2]])->assertStatus(422);
        $this->json('POST', '/plain', ['n' => 5])->assertContent('5');
        $this->json('POST', '/plain', ['n' => 50])->assertStatus(422);
        $this->json('POST', '/child', ['name' => 'a', 'secret' => 3])->assertContent('["a",3]');
        $this->failsAtBoot(fn(App $a) => $a->post('/', fn(Unchecked $x) => 1), '$n');
        $this->failsAtBoot(fn(App $a) => $a->get('/', fn(#[Min(3)] $x) => 1), 'needs a type');
    }

    public function testHostileInput()
    {
        $app = new App();
        $app->post('/raw', fn(#[Body] array $data) => count($data));
        $app->get('/q', fn(string $q) => $q);
        $app->get('/echo', fn(Request $r) => $r->header('x-any'));
        $app->get('/files/{path:.+}', fn(string $path) => $path);
        $client = new TestClient($app);
        $json = ['content-type' => 'application/json'];

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $client->request('POST', '/raw', body: '[' . str_repeat('[],', 600_000) . '[]]', headers: $json)->assertStatus(413);
        $this->same(true, memory_get_peak_usage() - $before < 20_000_000);
        $client->request('POST', '/raw', body: str_repeat('[', 100) . str_repeat(']', 100), headers: $json)->assertStatus(400);
        $client->request('POST', '/raw', body: '{"a":1e999}', headers: $json)->assertStatus(400);
        $client->request('POST', '/raw', body: '{"a":[1,2]}', headers: ['content-type' => 'application/problem+json; charset=utf-8'])->assertStatus(200);
        // A form on another website can send this without a CORS preflight.
        $client->request('POST', '/raw', body: '{"a":1}', headers: ['content-type' => 'text/plain'])->assertStatus(415);
        $this->get('/q?q=%ff')->assertStatus(422);
        $this->get('/echo', ['x-any' => "\xff"])->assertStatus(200);
        $this->get('/files/a%00b')->assertStatus(404);
        $this->get('/files/a%2Fb')->assertContent('"a/b"');
        $app->get('/{any}', fn(string $any) => $any);
        $this->get('/%2e%2e%2f')->assertStatus(404);
        $this->get('//evil.test/')->assertStatus(404);
        $this->get('/\\evil.test/')->assertStatus(404);
    }

    public function testErrors()
    {
        $app = new App();
        $tasks = 0;
        $app->exceptionHandler(\Exception::class, fn($e) => ['general' => 1]);
        $app->exceptionHandler(\DomainException::class, fn($e) => ['specific' => 1]);
        $app->exceptionHandler(HttpException::class, fn($e) => ['own' => $e->getMessage()]);
        $app->get('/domain', function (Response $r, BackgroundTasks $t) use (&$tasks) {
            $t->add(function () use (&$tasks) { $tasks++; });
            $r->cookie('session', 'x')->header('Cache-Control', 'public');
            throw new \DomainException();
        });
        $app->get('/other', fn() => throw new \RuntimeException());
        $app->get('/http', fn() => abort(409, 'taken'));
        $app->get('/status', fn() => abort(200));

        $response = $this->get('/domain')->assertStatus(500)->assertJson(['specific' => 1])->response();
        $this->same(null, $response->getHeader('Cache-Control'));
        $this->same([], $response->swoole()->cookies);
        $this->same(0, $tasks);
        $this->get('/other')->assertStatus(500)->assertJson(['general' => 1]);
        $this->get('/http')->assertStatus(409)->assertJson(['own' => 'taken']);
        $this->get('/status')->assertStatus(500);
        $this->get('/nowhere')->assertStatus(404)->assertJson(['own' => 'Not Found']);
    }

    public function testLogging()
    {
        $logger = new MemoryLogger();
        $app = new App(logger: $logger, accessLog: false);
        $app->get('/fail', function () { (fn(string $password) => throw new \Exception('oops'))('hunter2'); });
        $app->get('/injected', function (LoggerInterface $log) { $log->info('mine'); });
        $body = $this->get('/fail')->assertStatus(500)->json();
        $this->same(false, isset($body['message']));
        $this->same(false, ($body['request_id'] ?? null) === null);
        $this->get('/injected');
        $this->same(['error', 'info'], array_column($logger->entries, 0));

        $stream = fopen('php://memory', 'w+');
        new Logger($stream)->error($logger->entries[0][1], $logger->entries[0][2]);
        rewind($stream);
        $line = stream_get_contents($stream);
        $this->same([true, false], [str_contains($line, 'ReviewTest.php'), str_contains($line, 'hunter2')]);
    }

    public function testResponses()
    {
        $person = new Person();
        $person->address = new FullAddress();
        $app = new App();
        $app->get('/person', fn() => $person, response: Person::class);
        $app->get('/cut', function () { yield 'a'; throw new \Exception('x'); });
        $app->get('/file', fn(Response $r, string $name) => $r->json(1)->file($name, root: __DIR__));
        $app->get('/headers', fn(Response $r) => $r->header('X-Frame-Options', 'SAMEORIGIN')->header('Vary', 'Accept')->cookie('a', 'b')->json(1));
        $app->addMiddleware(new SecurityHeadersMiddleware());
        $app->addMiddleware(new CorsMiddleware(['allow_origin' => ['https://a.test', 'https://b.test']]));

        $this->same('{"name":"ann","address":{"city":"x"}}', $this->get('/person')->getContent());
        $raw = $this->get('/cut')->response()->swoole();
        $this->same(true, $raw->aborted);
        $file = $this->get('/file?name=ReviewTest.php')->assertStatus(200)->response();
        $this->same(null, $file->getHeader('Content-Type'));
        $this->get('/file?name=../run.php')->assertStatus(404);
        $this->get('/file?name=missing')->assertStatus(404);
        $response = $this->get('/headers', ['Origin' => 'https://a.test'])->response();
        $this->same('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
        $this->same('Accept, Origin', $response->getHeader('Vary'));
        $this->same(true, in_array('Lax', $response->swoole()->cookies['a'], true));
    }

    public function testPoolDropsBrokenConnections()
    {
        $opened = 0;
        $pool = new Pool(function () use (&$opened) { return (object) ['id' => ++$opened, 'ok' => true]; }, size: 1, check: fn($c) => $c->ok);
        $fail = function (bool $ok) use ($pool) {
            try {
                $pool->use(function ($c) use ($ok) { $c->ok = $ok; throw new \Exception(); });
            } catch (\Exception) {
            }
        };
        $id = fn() => $pool->use(fn($c) => $c->id);
        $this->same(1, $id());
        $fail(true); // The query was wrong, the connection is fine.
        $this->same(1, $id());
        $fail(false);
        $this->same(2, $id());
        $this->same(2, $id());

        $expiring = new Pool(function () use (&$opened) { return (object) ['id' => ++$opened]; }, maxLifetime: 0.0);
        $this->same(false, $expiring->use(fn($c) => $c->id) === $expiring->use(fn($c) => $c->id));
    }

    public function testDocs()
    {
        $app = new App();
        $this->get('/docs')->assertStatus(404);

        $app = new App(docs: true);
        $app->provide('a', new ApiKey('X-A'));
        $app->provide('b', new ApiKey('X-B'));
        $app->post('/x/{id}', fn(int $id, ValidationError $v, #[Query] Tags $t, #[\Fastor\Depends\Depends('a')] $a, #[\Fastor\Depends\Depends('b')] $b) => 1, responses: [404 => 'No such x']);
        $doc = $this->get('/openapi.json')->json();
        $op = $doc['paths']['/x/{id}']['post'];
        $this->same(2, count($doc['components']['securitySchemes']));
        $this->same(['mine'], array_keys($doc['components']['schemas']['ValidationError']['properties']));
        $this->same('No such x', $op['responses']['404']['description']);
        $this->same('post_x_id', $op['operationId']);
        $this->same(true, in_array('tags[]', array_column($op['parameters'], 'name'), true));
        $page = $this->get('/docs')->getContent();
        $this->same(0, preg_match('~(src|href)="(https?:)?//~', $page)); // Nothing from other hosts.
        foreach (\Fastor\OpenApi\SwaggerUi::FILES as $file => $hash) {
            $this->same(true, str_contains($page, "\"/docs/$file?v="));
            $this->get("/docs/$file")->assertStatus(200);
            $this->same($hash, 'sha384-' . base64_encode(hash_file('sha384', \Fastor\OpenApi\SwaggerUi::DIRECTORY . "/$file", true)));
        }
    }

    public function testOverrides()
    {
        $app = new App();
        $app->singleton('mail', fn() => 'real');
        $app->singleton('outer', fn(#[\Fastor\Depends\Depends('mail')] $mail) => "outer $mail");
        $app->provide('user', fn(Request $r) => throw new HttpException(401));
        $app->get('/', fn(#[\Fastor\Depends\Depends('outer')] $o, #[\Fastor\Depends\Depends(current_user(...))] $u) => "$o $u");
        $this->get('/', ['x-user' => 'ann'])->assertContent('"outer real ann"');
        $app->override('mail', fn() => 'fake')->override(current_user(...), fn() => 'bob');
        $this->get('/')->assertContent('"outer fake bob"');
        $app->resetOverrides();
        $this->get('/', ['x-user' => 'ann'])->assertContent('"outer real ann"');
    }

    private function failsAtBoot(\Closure $setup, string $message): void
    {
        $app = new App();
        $setup($app);
        try {
            $app->boot();
        } catch (\LogicException $e) {
            if (str_contains($e->getMessage(), $message)) {
                return;
            }
            throw new \Exception("Expected '$message' in: {$e->getMessage()}");
        }
        throw new \Exception("Should fail at boot with '$message'");
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        foreach (get_class_methods($this) as $method) {
            if (str_starts_with($method, 'test')) {
                try {
                    $this->$method();
                } catch (\Throwable $e) {
                    $at = array_find($e->getTrace(), fn($f) => ($f['file'] ?? '') === __FILE__);
                    $failed[] = "$method:" . ($at['line'] ?? '?') . ' ' . $e::class . ' ' . $e->getMessage();
                }
            }
        }
        if (isset($failed)) {
            throw new \Exception(implode("\n    ", $failed));
        }
        echo "PASSED\n";
    }
}
