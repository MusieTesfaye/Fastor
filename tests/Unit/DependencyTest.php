<?php

namespace Tests\Unit;

use Fastor\App;
use Fastor\Attributes\Header;
use Fastor\Depends\Depends;
use Fastor\Exceptions\HttpException;
use Fastor\Http\Request;
use Fastor\Runtime\Pool;
use Fastor\Testing\TestCase;

class Repo {}

class CurrentUser
{
    public function __construct(public readonly string $name) {}
}

class Service
{
    public function __construct(private Repo $repo, private int $limit = 5) {}
    public function id(): int { return spl_object_id($this); }
}

/** Autowired, but needs the current user. */
class Account
{
    public function __construct(private CurrentUser $user) {}
    public function owner(): string { return $this->user->name; }
}

class Greeter
{
    public function __construct(private Account $account) {}
    public function greet(int $times): array { return ['hi' => $this->account->owner(), 'times' => $times]; }
}

class Token
{
    public function __invoke(#[Header('x-token')] string $token): string { return strtoupper($token); }
}

class LoopA { public function __construct(LoopB $b) {} }
class LoopB { public function __construct(LoopA $a) {} }

function current_user(#[Header('x-user')] string $user): string
{
    DependencyTest::$calls++;
    return $user;
}

class DependencyTest extends TestCase
{
    public static int $calls = 0;

    public function testLifetimes()
    {
        $app = new App();
        $app->provide(CurrentUser::class, fn(Request $r) => new CurrentUser($r->header('x-user')));
        $app->get('/service', fn(Service $s) => ['id' => $s->id()]);
        $app->get('/account', fn(Account $a) => ['owner' => $a->owner()]);
        $app->get('/greet/{times}', [Greeter::class, 'greet']);
        $app->get('/greet2/{times}', Greeter::class . '@greet');

        $app->get('/twice', fn(Service $a, Service $b) => $a === $b);
        $this->get('/twice')->assertContent('true');
        // Autowired classes must not keep the user of an earlier request.
        foreach (['/account' => 'owner', '/greet/2' => 'hi', '/greet2/2' => 'hi'] as $path => $key) {
            $this->get($path, ['x-user' => 'alice'])->assertJson([$key => 'alice']);
            $this->get($path, ['x-user' => 'bob'])->assertJson([$key => 'bob']);
        }
    }

    public function testDependsOnCallables()
    {
        $app = new App();
        $app->get('/fn', fn(#[Depends(current_user(...))] string $a, #[Depends(current_user(...))] string $b) => [$a, $b]);
        $app->get('/closure', fn(#[Depends(static function (int $x) { return $x * 2; })] int $double) => ['double' => $double]);
        $app->get('/class', fn(#[Depends(Token::class)] string $token) => ['token' => $token]);

        self::$calls = 0;
        $this->same(['ann', 'ann'], $this->get('/fn', ['x-user' => 'ann'])->json());
        $this->same(1, self::$calls);
        $this->same(['bea', 'bea'], $this->get('/fn', ['x-user' => 'bea'])->json());
        $this->get('/fn')->assertStatus(422);
        $this->get('/closure?x=4')->assertJson(['double' => 8]);
        $this->get('/class', ['x-token' => 'abc'])->assertJson(['token' => 'ABC']);
    }

    public function testYield()
    {
        $app = new App();
        $log = [];
        $app->provide('tx', function () use (&$log) {
            $log[] = 'begin';
            try {
                yield 'tx';
                $log[] = 'commit';
            } catch (\Throwable $e) {
                $log[] = 'rollback ' . $e->getMessage();
                throw $e;
            }
        });
        $app->provide('late', function () {
            yield 1;
            throw new \Exception('commit failed');
        });
        $app->get('/ok', fn(#[Depends('tx')] $tx) => $tx);
        $app->get('/fail', fn(#[Depends('tx')] $tx) => throw new HttpException(409, 'conflict'));
        $app->get('/late', fn(#[Depends('late')] $x) => $x);

        $this->get('/ok')->assertStatus(200);
        $this->get('/fail')->assertStatus(409);
        $this->same(['begin', 'commit', 'begin', 'rollback conflict'], $log);
        $this->get('/late')->assertStatus(500);
    }

    public function testMistakesFailAtBoot()
    {
        $cases = [
            'unregistered' => fn(App $a) => $a->get('/', fn(#[Depends('nope')] $x) => 1),
            'interface' => fn(App $a) => $a->get('/', fn(\Countable $x) => 1),
            'circular' => fn(App $a) => $a->get('/', fn(LoopA $x) => 1),
            'pdo' => fn(App $a) => $a->get('/', fn(\PDO $x) => 1),
            'singleton that needs the request' => function (App $a) {
                $a->provide('user', fn(Request $r) => 'x');
                $a->singleton('shared', fn(#[Depends('user')] $user) => $user);
            },
            'factory nobody uses yet' => fn(App $a) => $a->provide('x', fn(#[Depends('nope')] $y) => 1),
            'websocket' => fn(App $a) => $a->websocket('/', fn(#[Depends('nope')] $y) => 1),
            'handler' => fn(App $a) => $a->get('/', 'no_such_function'),
        ];
        foreach ($cases as $name => $setup) {
            $app = new App();
            $setup($app);
            try {
                $app->boot();
            } catch (\LogicException) {
                continue;
            }
            throw new \Exception("$name should fail at boot");
        }

    }

    public function testPool()
    {
        $opened = 0;
        $pool = new Pool(function () use (&$opened) {
            $opened++;
            return new \PDO('sqlite::memory:');
        }, size: 2);
        $app = new App();
        $app->provide(\PDO::class, $pool->lease(...));
        $app->get('/tx', function (\PDO $db) {
            $before = $db->inTransaction();
            $db->beginTransaction(); // Left open: must not leak into the next request.
            return ['before' => $before];
        });
        for ($i = 0; $i < 5; $i++) {
            $this->get('/tx')->assertJson(['before' => false]);
        }
        $this->same(1, $opened);
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->testLifetimes();
        $this->testDependsOnCallables();
        $this->testYield();
        $this->testMistakesFailAtBoot();
        $this->testPool();
        echo "PASSED\n";
    }
}
