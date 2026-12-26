<?php

namespace Tests\Unit;

use Fastor\App;
use Fastor\Attributes\{Body, Cookie, Header, Query};
use Fastor\Testing\TestCase;
use Fastor\Validation\Attributes\{Email, Max, Pattern, Range};

enum Sort: string
{
    case Asc = 'asc';
    case Desc = 'desc';
}

class Page
{
    public function __construct(public int $page = 1, #[Range(1, 100)] public int $size = 20) {}
}

class Item
{
    public function __construct(public string $name, #[Range(min: 0)] public float $price) {}
}

class ParameterResolverTest extends TestCase
{
    public function testScalars()
    {
        $app = new App();
        $app->get('/i/{id}', fn(int $id, float $f = 1.5, bool $b = false, ?string $s = null, array $tags = [], Sort $sort = Sort::Asc, ?\DateTimeImmutable $at = null)
            => compact('id', 'f', 'b', 's', 'tags', 'sort', 'at'));

        $this->get('/i/7')->assertStatus(200)->assertJson(['id' => 7, 'f' => 1.5, 'b' => false, 'tags' => [], 'sort' => 'asc']);
        $this->get('/i/7?f=2&b=true&s=x%20y&tags[]=a&tags[]=b&sort=desc&at=2026-02-03')
            ->assertJson(['f' => 2.0, 'b' => true, 's' => 'x y', 'tags' => ['a', 'b'], 'sort' => 'desc', 'at' => '2026-02-03T00:00:00.000+00:00']);

        // All problems are reported at once.
        $errors = $this->get('/i/abc?f=x&b=maybe&s[]=1&tags=a&sort=up&at=2026-02-30')->assertStatus(422)->json()['details'];
        $this->same(['path:id', 'query:f', 'query:b', 'query:s', 'query:tags', 'query:sort', 'query:at'],
            array_map(fn($e) => "$e[in]:$e[path]", $errors));
        $this->get('/i/1.5')->assertStatus(422);
        $this->get('/i/99999999999999999999')->assertStatus(422);
    }

    public function testAttributes()
    {
        $app = new App();
        $app->get('/a', fn(#[Header] string $userAgent, #[Header('x-api-key')] string $key, #[Cookie] ?string $sid = null, #[Query('q')] #[Max(3)] string $search = 'none')
            => compact('userAgent', 'key', 'sid', 'search'));

        $this->get('/a?q=abc', ['User-Agent' => 'curl', 'X-Api-Key' => 'k'])
            ->assertJson(['userAgent' => 'curl', 'key' => 'k', 'search' => 'abc']);
        $this->get('/a?q=abcd', ['User-Agent' => 'curl', 'X-Api-Key' => 'k'])->assertStatus(422);
        $this->get('/a')->assertStatus(422);
    }

    public function testObjects()
    {
        $app = new App();
        $app->get('/list', fn(#[Query] Page $page) => $page);
        $app->post('/items', fn(Item $item) => $item, status: 201);
        $app->post('/bulk', fn(#[Body(listOf: Item::class)] array $items) => ['count' => count($items), 'first' => $items[0]->name]);
        $app->post('/raw', fn(#[Body] array $data) => $data);
        $app->put('/maybe', fn(?Item $item = null) => ['none' => $item === null]);

        $this->get('/list')->assertJson(['page' => 1, 'size' => 20]);
        $this->get('/list?page=3&size=50')->assertJson(['page' => 3, 'size' => 50]);
        $this->get('/list?page=x')->assertStatus(422);
        $this->get('/list?size=500')->assertStatus(422);

        $this->json('POST', '/items', ['name' => 'pen', 'price' => 2, 'extra' => 1])->assertStatus(201)->assertJson(['name' => 'pen', 'price' => 2.0]);
        $this->same([['in' => 'body', 'path' => 'price', 'message' => 'This field is required']],
            $this->json('POST', '/items', ['name' => 'pen'])->assertStatus(422)->json()['details']);
        // JSON has types, forms do not.
        $this->json('POST', '/items', ['name' => 'pen', 'price' => '2'])->assertStatus(422);
        $this->post('/items', ['name' => 'pen', 'price' => '2.5'])->assertStatus(201)->assertJson(['price' => 2.5]);

        $this->json('POST', '/bulk', [['name' => 'a', 'price' => 1], ['name' => 'b', 'price' => 1]])->assertJson(['count' => 2, 'first' => 'a']);
        $this->same('1.price', $this->json('POST', '/bulk', [['name' => 'a', 'price' => 1], ['name' => 'b', 'price' => -1]])
            ->assertStatus(422)->json()['details'][0]['path']);
        $this->json('POST', '/raw', ['x' => [1]])->assertJson(['x' => [1]]);
        $this->call('PUT', '/maybe')->assertJson(['none' => true]);
        $this->json('PUT', '/maybe', ['name' => 'a'])->assertStatus(422);
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->testScalars();
        $this->testAttributes();
        $this->testObjects();
        echo "PASSED\n";
    }
}
