<?php

namespace Tests\Integration;

use Fastor\App;
use Fastor\Attributes\Response as ResponseModel;
use Fastor\BackgroundTasks;
use Fastor\Http\Request;
use Fastor\Http\Response;
use Fastor\Middleware\CorsMiddleware;
use Fastor\Middleware\SecurityHeadersMiddleware;
use Fastor\Router;
use Fastor\Testing\TestCase;
use Fastor\Testing\TestClient;
use Fastor\Validation\Attributes\Email;
use Fastor\Validation\Attributes\Min;

class UserIn
{
    public function __construct(
        #[Email] public string $email,
        #[Min(8)] public string $password,
        public ?UserIn $friend = null,
    ) {}
}

class UserOut
{
    public string $email;
}

class HttpFeaturesTest extends TestCase
{
    public function testResponses()
    {
        $app = new App(docs: true);
        $user = ['email' => 'a@b.co', 'password' => 'secret-hash'];
        $app->get('/model', fn() => $user, response: UserOut::class);
        $app->get('/models', fn() => [$user, new UserIn(...$user)], response: 'list<Tests\Integration\UserOut>');
        $app->get('/attribute', #[ResponseModel(UserOut::class)] fn() => $user);
        $app->get('/broken', fn() => ['nope' => 1], response: UserOut::class);
        $app->delete('/gone', function () {}, status: 204);
        $app->get('/html', fn(Response $r) => $r->html('<b>'));
        $app->get('/stream', function () { yield 'a'; yield 'b'; });
        $app->get('/move', function (Response $r) { $r->redirect('/x'); });
        $app->get('/bug', fn() => throw new \Exception('password=123'));
        $app->get('/helper', function () { response()->header('X-Path', request()->uri()); return 1; });
        $app->get('/inject', fn(Response $r) => $r->header('X-A', "a\r\nSet-Cookie: x=1"));

        // Properties outside the model must not reach the client.
        $this->same('{"email":"a@b.co"}', $this->get('/model')->getContent());
        $this->same('[{"email":"a@b.co"},{"email":"a@b.co"}]', $this->get('/models')->getContent());
        $this->same('{"email":"a@b.co"}', $this->get('/attribute')->getContent());
        $this->get('/broken')->assertStatus(500);
        $this->call('DELETE', '/gone')->assertStatus(204)->assertContent('');
        $this->get('/html')->assertContent('<b>');
        $this->get('/stream')->assertContent('ab');
        $this->get('/move')->assertStatus(302);
        $this->same(false, str_contains($this->get('/bug')->assertStatus(500)->getContent(), '123'));
        $this->same('/helper', $this->get('/helper')->response()->getHeader('x-path'));
        $this->get('/inject')->assertStatus(500);
        $this->same('GET', $this->call('POST', '/model')->assertStatus(405)->response()->getHeader('Allow'));
        $this->get('/docs')->assertStatus(200);
    }

    public function testValidation()
    {
        $app = new App();
        $app->post('/users', fn(UserIn $user) => ['ok' => true]);

        $ok = ['email' => 'a@b.co', 'password' => '12345678'];
        $this->json('POST', '/users', $ok)->assertStatus(200);
        // Nested objects are checked too.
        $bad = $ok + ['friend' => ['email' => 'x', 'password' => '1']];
        $this->same(['friend.email', 'friend.password'], array_column($this->json('POST', '/users', $bad)->assertStatus(422)->json()['details'], 'path'));
        $this->same(400, new TestClient($app)->request('POST', '/users', body: '{bad', headers: ['content-type' => 'application/json'])->response()->getStatusCode());
        $this->same(400, new TestClient($app)->request('POST', '/users', body: '"text"', headers: ['content-type' => 'application/json'])->response()->getStatusCode());
    }

    public function testMiddlewareAndErrors()
    {
        $app = new App();
        $app->addMiddleware(new CorsMiddleware(['allow_origin' => ['https://a.test'], 'allow_credentials' => true]));
        $app->addMiddleware(SecurityHeadersMiddleware::class);
        $app->exceptionHandler(\DomainException::class, fn($e) => response()->status(418)->json(['teapot' => $e->getMessage()]));
        $seen = null;
        $app->addMiddleware(function (Request $r, callable $next) use (&$seen) {
            $seen = $r->getAttribute('route_options');
            return $next($r);
        });
        $app->get('/boom', fn() => throw new \DomainException('short'), ['public' => true]);
        $app->get('/stop', fn() => 1, middleware: [fn($r, $next) => abort(403, 'no')]);

        $response = $this->get('/boom', ['Origin' => 'https://a.test'])->assertStatus(418)->assertJson(['teapot' => 'short'])->response();
        $this->same(['public' => true], $seen);
        // Errors keep their CORS headers, so browsers can read them.
        $this->same('https://a.test', $response->getHeader('access-control-allow-origin'));
        $this->same('nosniff', $response->getHeader('x-content-type-options'));
        $this->same(null, $this->get('/boom', ['Origin' => 'https://evil.test'])->response()->getHeader('access-control-allow-origin'));
        $this->call('OPTIONS', '/boom', ['Origin' => 'https://a.test', 'Access-Control-Request-Method' => 'GET'])->assertStatus(204);
        $this->get('/stop')->assertStatus(403);
    }

    public function testRoutersAndTasks()
    {
        $app = new App();
        $log = [];
        $users = new Router(prefix: '/users', tags: ['users'], middleware: [function ($r, $next) use (&$log) { $log[] = 'mw'; return $next($r); }]);
        $users->get('/', function (BackgroundTasks $tasks) use (&$log) {
            $tasks->add(function (string $x) use (&$log) { $log[] = $x; }, 'task');
            $tasks->add(fn() => throw new \Exception('ignored'));
            $log[] = 'handler';
            return 'list';
        });
        $users->get('/{name}', fn(string $name) => $name);
        $app->include($users, '/v1');

        $this->get('/v1/users')->assertStatus(200)->assertContent('"list"');
        $this->same(['mw', 'handler', 'task'], $log);
        // One path per route: rules about "/v1/users" cannot be bypassed.
        $this->same('/v1/users?a=1', $this->get('/v1/users/?a=1')->assertStatus(308)->response()->getHeader('Location'));
        $this->get('/v1/users/J%C3%B6%20x')->assertContent('"Jö x"');
        $this->get('/v1/users/a%2Fx')->assertStatus(404);
        $this->get('/users')->assertStatus(404);
    }

    public function testOpenApi()
    {
        $app = new App(title: 'Shop', version: '2.0', docs: true);
        $app->provide('auth', new \Fastor\Auth\Bearer());
        $app->post('/users/{id:\d+}', fn(int $id, UserIn $user, #[\Fastor\Attributes\Auth] string $token, #[Min(1)] int $n = 5) => 1,
            response: UserOut::class, status: 201, tags: ['users'], summary: 'Create');

        $doc = $this->get('/openapi.json')->assertStatus(200)->json();
        $op = $doc['paths']['/users/{id}']['post'];
        $this->same('Shop', $doc['info']['title']);
        $this->same(['users'], $op['tags']);
        $this->same(['minLength' => 8, 'type' => 'string'], $doc['components']['schemas']['UserIn']['properties']['password']);
        $this->same(['email', 'password'], $doc['components']['schemas']['UserIn']['required']);
        $this->same('#/components/schemas/UserOut', $op['responses']['201']['content']['application/json']['schema']['$ref']);
        $this->same([['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'n', 'in' => 'query', 'required' => false, 'schema' => ['minimum' => 1, 'type' => 'integer', 'default' => 5]]], $op['parameters']);
        $this->same([['BearerAuth' => []]], $op['security']);
        $this->same(['/users/{id}'], array_keys($doc['paths']));
    }

    public function testNothingIsRetained()
    {
        $app = new App(accessLog: false);
        $app->provide('user', function (Request $r) { yield (object) ['request' => $r]; });
        $refs = [];
        $app->post('/x', function (Request $r, UserIn $u, #[\Fastor\Depends\Depends('user')] $user, BackgroundTasks $t) use (&$refs) {
            $r->setAttribute('self', $r);
            $t->add(fn() => $r);
            $refs = [\WeakReference::create($r), \WeakReference::create($user), \WeakReference::create($u)];
            return 1;
        });
        $body = ['email' => 'a@b.co', 'password' => '12345678'];
        $this->json('POST', '/x', $body)->assertStatus(200);

        gc_disable(); // Everything must be freed by reference counting alone.
        try {
            $this->json('POST', '/x', $body);
            foreach ($refs as $ref) {
                $this->same(null, $ref->get() === null ? null : $ref->get()::class);
            }
            $before = memory_get_usage();
            for ($i = 0; $i < 2000; $i++) {
                $this->json('POST', '/x', $body);
                $this->json('POST', '/x', ['email' => 'bad']);
                $this->get("/missing/$i");
            }
            $grown = memory_get_usage() - $before;
            if ($grown > 20_000) {
                throw new \Exception("Memory grew by $grown bytes in 6000 requests");
            }
        } finally {
            gc_enable();
        }
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->testResponses();
        $this->testValidation();
        $this->testMiddlewareAndErrors();
        $this->testRoutersAndTasks();
        $this->testOpenApi();
        $this->testNothingIsRetained();
        echo "PASSED\n";
    }
}
