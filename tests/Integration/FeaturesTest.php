<?php

namespace Tests\Integration;

use Fastor\App;
use Fastor\Attributes\{Auth, Body};
use Fastor\Auth\{ApiKey, Basic, BasicCredentials, Bearer, OAuth2, PasswordForm};
use Fastor\Http\{Event, Request, Response, UploadedFile};
use Fastor\Middleware\{HttpsRedirectMiddleware, TrustedHostMiddleware, TrustedProxyMiddleware};
use Fastor\Router;
use Fastor\Testing\{TestCase, TestClient};
use Fastor\Validation\Attributes\{Doc, Each, Email, GreaterThan, LessThan, Min, MultipleOf, Url, Uuid};
use Fastor\Validation\ValidatesItself;

class Booking implements ValidatesItself
{
    public function __construct(#[GreaterThan(0)] public int $from, public int $to) {}

    public function errors(): array
    {
        return $this->to > $this->from ? [] : ['to' => 'Must be after from'];
    }
}

class Trip
{
    public function __construct(public Booking $booking) {}
}

class Everything
{
    public function __construct(
        #[Url] public string $url = 'https://a.b',
        #[Uuid] public string $id = '00000000-0000-0000-0000-000000000000',
        #[MultipleOf(0.1)] public float $price = 0.3,
        #[LessThan(10)] public int $n = 9,
        #[Each(new Email(), new Min(8))] public array $to = [],
        #[Doc('Shown on the invoice', example: 'ACME')] public string $company = '',
    ) {}
}

class Dated
{
    public function __construct(public \DateTimeImmutable $at, public ?\DateTime $until = null, public ?\DateTimeInterface $seen = null) {}
}

enum Size: string { case Small = 's'; case Large = 'l'; }

class AppSettings
{
    public function __construct(public string $databaseUrl, public int $poolSize = 5, public bool $beta = false, public array $origins = []) {}
}

function only_admins(Request $request): void
{
    $request->header('x-admin') === 'yes' || abort(403);
}

class FeaturesTest extends TestCase
{
    public function testSecurity()
    {
        $app = new App(docs: true);
        $app->provide('auth', new Basic('My "API"'));
        $app->get('/basic', fn(#[Auth] BasicCredentials $user) => [$user->username, $user->matches('ann', 'a:b')]);
        $this->get('/basic', ['Authorization' => 'Basic ' . base64_encode('ann:a:b')])->assertContent('["ann",true]');
        $this->get('/basic', ['Authorization' => 'Basic ' . base64_encode('ann:x')])->assertContent('["ann",false]');
        $this->same('Basic realm="My \"API\"", charset="UTF-8"', $this->get('/basic')->assertStatus(401)->response()->getHeader('WWW-Authenticate'));
        $this->get('/basic', ['Authorization' => 'Basic !!!'])->assertStatus(401);

        foreach ([new Bearer(optional: true), new Basic(optional: true), new ApiKey('k', 'cookie', optional: true)] as $scheme) {
            $app = new App();
            $app->provide('auth', $scheme);
            $app->get('/', fn(#[Auth] mixed $user) => $user);
            $this->get('/')->assertStatus(200)->assertContent('null');
        }
        $this->get('/', ['Cookie' => 'k=secret'])->assertContent('"secret"');

        $app = new App(docs: true);
        $app->provide('auth', OAuth2::password('/token', ['read' => 'Read things']));
        $app->post('/token', fn(PasswordForm $form) => [$form->username, $form->scopes()]);
        $app->get('/me', fn(#[Auth] string $token) => $token);
        $this->post('/token', ['username' => 'ann', 'password' => 'x', 'scope' => 'read  write'])->assertContent('["ann",["read","write"]]');
        $this->get('/me', ['Authorization' => 'Bearer t'])->assertContent('"t"');
        $scheme = $this->get('/openapi.json')->json()['components']['securitySchemes']['OAuth2'];
        $this->same(['password' => ['tokenUrl' => '/token', 'scopes' => ['read' => 'Read things']]], $scheme['flows']);
    }

    public function testRouteDependencies()
    {
        $app = new App(docs: true);
        $app->provide('auth', new Bearer());
        $log = [];
        $router = new Router(prefix: '/admin', dependencies: [only_admins(...)], responses: [403 => 'Not an admin']);
        $router->get('/{n}', fn(int $n) => $n, dependencies: ['auth', function (Request $r) use (&$log) {
            $log[] = 'open';
            yield 1;
            $log[] = 'close';
        }]);
        $router->websocket('/ws', fn($frame) => 'hi');
        $app->include($router);

        // They come first: who is not allowed in does not get to validate input.
        $this->get('/admin/x')->assertStatus(403);
        $this->get('/admin/x', ['X-Admin' => 'yes'])->assertStatus(401);
        $this->get('/admin/x', ['X-Admin' => 'yes', 'Authorization' => 'Bearer t'])->assertStatus(422);
        $this->get('/admin/5', ['X-Admin' => 'yes', 'Authorization' => 'Bearer t'])->assertContent('5');
        // The first one failed, which a dependency sees as an exception at its yield.
        $this->same(['open', 'open', 'close'], $log);

        $client = new TestClient($app);
        $this->same(false, $client->websocket('/admin/ws')->isConnected());
        $this->same('hi', $client->websocket('/admin/ws', ['X-Admin' => 'yes'])->send('x')->receive());

        $operation = $this->get('/openapi.json')->json()['paths']['/admin/{n}']['get'];
        $this->same([['BearerAuth' => []]], $operation['security']);
        $this->same('Not an admin', $operation['responses']['403']['description']);

        $app->override(only_admins(...), fn() => null);
        $this->get('/admin/5', ['Authorization' => 'Bearer t'])->assertStatus(200);
    }

    public function testBodyFields()
    {
        $app = new App(docs: true);
        $app->post('/', fn(#[Body] #[Min(2)] string $title, #[Body] ?int $n = null, #[Body(name: 's')] Size $size = Size::Small) => [$title, $n, $size]);
        $this->json('POST', '/', ['title' => 'abc', 'n' => 5, 's' => 'l'])->assertContent('["abc",5,"l"]');
        $this->post('/', ['title' => 'abc', 'n' => '5'])->assertContent('["abc",5,"s"]');
        // JSON has types.
        $errors = $this->json('POST', '/', ['title' => 7, 'n' => '5', 's' => 'x'])->assertStatus(422)->json()['details'];
        $this->same(['title', 'n', 's'], array_column($errors, 'path'));
        $this->json('POST', '/', ['title' => 'a', 's' => ['l']])->assertStatus(422);
        $this->same('body', $this->json('POST', '/', [])->assertStatus(422)->json()['details'][0]['in']);

        $schema = $this->get('/openapi.json')->json()['paths']['/']['post']['requestBody']['content']['application/json']['schema'];
        $this->same(['title', 'n', 's'], array_keys($schema['properties']));
        $this->same(['title'], $schema['required']);
        $this->same('s', $schema['properties']['s']['default']);
    }

    public function testSeveralFiles()
    {
        $app = new App(docs: true);
        $app->post('/', fn(#[Body(listOf: UploadedFile::class)] array $photos) => array_map(fn($photo) => $photo->name, $photos));
        $client = new TestClient($app);
        $client->upload('/', ['photos' => [__FILE__, __FILE__]])->assertContent('["FeaturesTest.php","FeaturesTest.php"]');
        $client->upload('/', ['photos' => __FILE__])->assertContent('["FeaturesTest.php"]');
        $client->upload('/', [])->assertStatus(422);
        $schema = $this->get('/openapi.json')->json()['paths']['/']['post']['requestBody']['content']['multipart/form-data']['schema'];
        $this->same('binary', $schema['properties']['photos[]']['items']['format']);
    }

    public function testValidation()
    {
        $app = new App(docs: true);
        $app->post('/trip', fn(Trip $trip) => 1);
        $app->post('/all', fn(Everything $all) => 1);
        $this->json('POST', '/trip', ['booking' => ['from' => 1, 'to' => 2]])->assertStatus(200);
        $this->same([['in' => 'body', 'path' => 'booking.to', 'message' => 'Must be after from']],
            $this->json('POST', '/trip', ['booking' => ['from' => 3, 'to' => 2]])->assertStatus(422)->json()['details']);
        $this->same(['booking.from'], array_column($this->json('POST', '/trip', ['booking' => ['from' => 0, 'to' => 0]])->json()['details'], 'path'));

        $this->json('POST', '/all', ['to' => ['long@mail.org']])->assertStatus(200);
        $bad = ['url' => 'javascript://a.b/%0a', 'id' => 'x', 'price' => 0.35, 'n' => 10, 'to' => ['long@mail.org', 'a@b.co']];
        $errors = $this->json('POST', '/all', $bad)->assertStatus(422)->json()['details'];
        $this->same(array_keys($bad), array_column($errors, 'path'));
        $this->same('Item 1: Must be at least 8 characters', $errors[4]['message']);
        $schema = $this->get('/openapi.json')->json()['components']['schemas']['Everything']['properties'];
        $this->same('email', $schema['to']['items']['format']);
        $this->same(['Shown on the invoice', ['ACME']], [$schema['company']['description'], $schema['company']['examples']]);
    }

    /** One "fastor" for all projects, but the version that a project asks for. */
    public function testCommand()
    {
        $project = sys_get_temp_dir() . '/fastor-command-' . bin2hex(random_bytes(4));
        $own = "$project/vendor/fastor/fastor/Fastor/bin";
        mkdir("$project/src", recursive: true);
        $run = function (string $arguments) use ($project): string {
            return trim((string) shell_exec('cd ' . escapeshellarg("$project/src") . ' && ' . escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Fastor/bin/fastor') . " $arguments 2>&1"));
        };
        $this->same(true, str_starts_with($run('--version'), 'Fastor '));
        $this->same(true, str_contains($run('init'), 'fastor dev'));
        $this->same(false, str_contains(file_get_contents("$project/src/main.php"), 'vendor'));

        mkdir($own, recursive: true);
        touch("$project/vendor/autoload.php");
        file_put_contents("$own/fastor", '<?php echo "own ", basename(dirname($GLOBALS["_composer_autoload_path"], 2)), " $argv[1]";');
        $this->same('own ' . basename($project) . ' dev', $run('dev'));

        unlink("$own/fastor");
        unlink("$project/vendor/autoload.php");
        unlink("$project/src/main.php");
        foreach ([$own, dirname($own), dirname($own, 2), dirname($own, 3), "$project/vendor", "$project/src", $project] as $directory) {
            rmdir($directory);
        }
    }

    /** examples/shop.php is what people try first. */
    public function testShopExample()
    {
        $shop = \Fastor\Testing\TestClient::load(__DIR__ . '/../../examples/shop.php');
        $token = $shop->post('/token', ['username' => 'demo', 'password' => 'demo'])->assertStatus(200)->json()['access_token'];
        $shop->json('POST', '/items', ['name' => 'Ink', 'price' => 3])->assertStatus(401);
        $shop->json('POST', '/items', ['name' => 'Ink', 'price' => 3, 'availableFrom' => '2026-01-31'], ['Authorization' => "Bearer $token"])->assertStatus(201);
        $this->same(3, count($shop->get('/items')->assertStatus(200)->json()));
        $this->same(1, count($shop->get('/items?category=paper')->json()));
        $shop->request('DELETE', '/items/3', null, '', ['Authorization' => "Bearer $token"])->assertStatus(204);
        $shop->get('/items/3')->assertStatus(404);
    }

    /** The same dates everywhere, and none that PHP would silently move to another day. */
    public function testDates()
    {
        $app = new App();
        $app->get('/', fn(\DateTimeImmutable $at) => $at->format('Y-m-d H:i:s.v P'));
        $app->post('/', fn(Dated $in) => $in->at->format('Y-m-d H:i:s.v P'));
        $app->post('/all', fn(Dated $in) => $in);
        $app->get('/model', fn() => new Dated(new \DateTimeImmutable('2026-01-31T10:00:00Z')), response: Dated::class);

        foreach (['2026-01-31', '2026-01-31T10:00', '2026-01-31 10:00:00.5', '2026-01-31T10:00:00Z', '2026-01-31T10:00:00+02:00'] as $date) {
            $expected = $this->get('/?at=' . urlencode($date))->assertStatus(200)->getContent();
            $this->json('POST', '/', ['at' => $date])->assertStatus(200)->assertContent($expected);
            $this->post('/', ['at' => $date])->assertContent($expected);
        }
        $this->get('/?at=2026-01-31')->assertContent('"' . new \DateTimeImmutable('2026-01-31')->format('Y-m-d H:i:s.v P') . '"');
        foreach (['2026-02-30', '2026-02-30T10:00:00Z', '2026-01-31T25:00:00Z', "2026-01-31\n", 'tomorrow', ''] as $date) {
            $this->get('/?at=' . urlencode($date))->assertStatus(422);
            $this->same([['in' => 'body', 'path' => 'at', 'message' => 'Must be a valid date']],
                $this->json('POST', '/', ['at' => $date])->assertStatus(422)->json()['details']);
        }
        foreach ([1769853600, '1769853600', 1769853600.5] as $timestamp) {
            $this->json('POST', '/', ['at' => $timestamp])->assertStatus(200);
        }
        $this->json('POST', '/', ['at' => null])->assertStatus(422);
        $this->json('POST', '/', ['at' => ['x']])->assertStatus(422);
        $all = $this->json('POST', '/all', ['at' => '2026-01-31', 'until' => '2026-02-01', 'seen' => '2026-02-02'])->assertStatus(200)->json();
        $this->same(['2026-01-31', '2026-02-01', '2026-02-02'], array_map(fn($date) => substr($date, 0, 10), array_values($all)));
        $this->get('/model')->assertStatus(200);
    }

    public function testUrlsAndMetadata()
    {
        $app = new App(docs: true, openapi: ['servers' => [['url' => 'https://a.b']], 'info' => ['contact' => ['name' => 'Ann']]]);
        $users = new Router(prefix: '/users');
        $users->get('/{id:\d+}[/{tab}]', fn(int $id) => 1, name: 'user', description: 'Long text', deprecated: true);
        $app->include($users, '/v1');
        $app->get('/files/{path:.+}', fn(string $path) => $path, name: 'file');

        $this->same('/v1/users/5', $app->url('user', ['id' => 5]));
        $this->same('/v1/users/5/a%20b?q=1%262', $app->url('user', ['id' => 5, 'tab' => 'a b', 'q' => '1&2']));
        $this->same('/files/a/b%3F', $app->url('file', ['path' => 'a/b?']));
        $this->get($app->url('file', ['path' => 'a/b?']))->assertContent('"a/b?"');
        $this->fails(fn() => $app->url('user', ['id' => 'x']), 'does not fit');
        $this->fails(fn() => $app->url('user'), 'needs a value');
        $this->fails(fn() => $app->url('nope'), 'No route');

        $doc = $this->get('/openapi.json')->json();
        $this->same(['https://a.b', 'Ann', 'Fastor API'], [$doc['servers'][0]['url'], $doc['info']['contact']['name'], $doc['info']['title']]);
        $operation = $doc['paths']['/v1/users/{id}']['get'];
        $this->same(['user', 'Long text', true], [$operation['operationId'], $operation['description'], $operation['deprecated']]);

        $app->get('/again', fn() => 1, name: 'user');
        $this->fails(fn() => $app->boot(), 'Two routes');
    }

    public function testResponses()
    {
        $app = new App();
        $app->get('/events', fn(Response $r) => $r->events((function () {
            yield ['n' => 1];
            yield new Event("two\nlines", event: 'done', id: '7', retry: 100);
        })()));
        $app->get('/download', fn(Response $r) => $r->file(__FILE__, download: 'Zoë "1".txt'));
        $response = $this->get('/events');
        $response->assertContent("data: {\"n\":1}\n\nevent: done\nid: 7\nretry: 100\ndata: two\ndata: lines\n\n");
        $this->same('text/event-stream', $response->response()->getHeader('Content-Type'));
        $this->fails(fn() => new Event('', event: "a\ndata: x"), 'line breaks');
        $this->same("attachment; filename=\"Zo__ _1_.txt\"; filename*=UTF-8''Zo%C3%AB%20%221%22.txt",
            $this->get('/download')->response()->getHeader('Content-Disposition'));
    }

    public function testStaticFiles()
    {
        $root = sys_get_temp_dir() . '/fastor-static-' . bin2hex(random_bytes(4));
        mkdir("$root/public/css", recursive: true);
        file_put_contents("$root/public/css/a.css", 'body{}');
        file_put_contents("$root/public/.env", 'SECRET');
        file_put_contents("$root/public/index.php", 'SOURCE');
        file_put_contents("$root/secret.txt", 'SECRET');
        symlink("$root/secret.txt", "$root/public/link.txt");
        try {
            $app = new App();
            $app->static('/assets', "$root/public", maxAge: 60);
            $response = $this->get('/assets/css/a.css')->assertStatus(200)->assertContent('body{}')->response();
            $this->same('public, max-age=60', $response->getHeader('Cache-Control'));
            $this->get('/assets/css/a.css', ['If-None-Match' => '"x", ' . $response->getHeader('ETag')])->assertStatus(304)->assertContent('');
            foreach (['.env', 'index.php', 'index.PHP', '../secret.txt', '%2e%2e%2fsecret.txt', 'css/%2e%2e/%2e%2e/secret.txt', 'link.txt', 'css', 'nope'] as $path) {
                $this->get("/assets/$path")->assertStatus(404);
            }
            $this->fails(fn() => $app->static('/x', "$root/nope"), 'not a directory');
        } finally {
            foreach (['public/css/a.css', 'public/.env', 'public/index.php', 'public/link.txt', 'secret.txt'] as $file) {
                unlink("$root/$file");
            }
            array_map(rmdir(...), ["$root/public/css", "$root/public", $root]);
        }
    }

    public function testProxiesAndHosts()
    {
        $app = new App();
        $app->addMiddleware(new TrustedProxyMiddleware(['127.0.0.1', '10.0.0.0/9', 'fd00::/8']));
        $app->get('/', fn(Request $r) => [$r->ip(), $r->scheme()]);
        $this->get('/')->assertContent('["127.0.0.1","http"]');
        // Whatever the client claims comes first, and does not count.
        $this->get('/', ['X-Forwarded-For' => '1.1.1.1, 9.9.9.9, 10.1.2.3', 'X-Forwarded-Proto' => 'https'])->assertContent('["9.9.9.9","https"]');
        $this->get('/', ['X-Forwarded-For' => '9.9.9.9, 10.200.0.1'])->assertContent('["10.200.0.1","http"]');
        $this->get('/', ['X-Forwarded-For' => 'evil'])->assertContent('["127.0.0.1","http"]');
        $this->fails(fn() => new TrustedProxyMiddleware(['10.0.0.0/33']), 'Invalid proxy');

        $app = new App();
        $app->addMiddleware(new TrustedProxyMiddleware(['10.0.0.1']));
        $app->get('/', fn(Request $r) => $r->ip());
        $this->get('/', ['X-Forwarded-For' => '9.9.9.9'])->assertContent('"127.0.0.1"');

        $app = new App();
        $app->addMiddleware(new TrustedProxyMiddleware(['127.0.0.1']));
        $app->addMiddleware(new TrustedHostMiddleware(['a.test', '*.b.test']));
        $app->addMiddleware(new HttpsRedirectMiddleware());
        $app->get('/x', fn() => 1);
        $this->get('/x', ['Host' => 'evil.test'])->assertStatus(400);
        $this->get('/x', ['Host' => 'evilb.test'])->assertStatus(400);
        $this->same('https://w.b.test/x?q=1', $this->get('/x?q=1', ['Host' => 'w.b.test:80'])->assertStatus(308)->response()->getHeader('Location'));
        $this->get('/x', ['Host' => 'a.test', 'X-Forwarded-Proto' => 'https'])->assertStatus(200);
    }

    public function testSettings()
    {
        $_ENV['T_DATABASE_URL'] = 'secret://x';
        $_ENV['T_BETA'] = 'true';
        $_ENV['T_ORIGINS'] = 'a, b';
        try {
            $app = new App();
            $settings = $app->settings(AppSettings::class, prefix: 'T_');
            $this->same(['secret://x', 5, true, ['a', 'b']], array_values((array) $settings));
            $app->get('/', fn(AppSettings $s) => $s->poolSize);
            $this->get('/')->assertContent('5');
            $_ENV['T_POOL_SIZE'] = 'hunter2';
            unset($_ENV['T_DATABASE_URL']);
            $message = $this->fails(fn() => $app->settings(AppSettings::class, prefix: 'T_'), 'T_DATABASE_URL: is missing');
            $this->same([true, false], [str_contains($message, 'T_POOL_SIZE: is not valid'), str_contains($message, 'hunter2')]);
        } finally {
            unset($_ENV['T_DATABASE_URL'], $_ENV['T_BETA'], $_ENV['T_ORIGINS'], $_ENV['T_POOL_SIZE']);
        }
    }

    private function fails(callable $callback, string $message): string
    {
        try {
            $callback();
        } catch (\Exception $e) {
            return str_contains($e->getMessage(), $message) ? $e->getMessage() : throw $e;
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
        foreach (get_class_methods($this) as $method) {
            str_starts_with($method, 'test') && $this->$method();
        }
        echo "PASSED\n";
    }
}
