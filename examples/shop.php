<?php

/**
 * A small shop, to try every kind of request in Swagger UI:
 *
 *     php Fastor/bin/fastor dev examples/shop.php
 *
 * Then open http://localhost:8000/docs. If the documentation was built with
 * "python3 docs/build.py --api /docs", it is there too, at /guide/index.html.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Fastor\App;
use Fastor\Attributes\Auth;
use Fastor\Auth\OAuth2;
use Fastor\Auth\PasswordForm;
use Fastor\Depends\Depends;
use Fastor\Http\Response;
use Fastor\Http\UploadedFile;
use Fastor\Validation\Attributes\{Doc, GreaterThan, Max, Min, Range};

enum Category: string
{
    case Paper = 'paper';
    case Pens = 'pens';
}

class NewItem
{
    public function __construct(
        #[Min(2), Max(50), Doc('Shown to customers', example: 'Fountain pen')] public string $name,
        #[GreaterThan(0), Doc(example: 24.5)] public float $price,
        public Category $category = Category::Pens,
        #[Doc('When it can be bought', example: '2026-01-31')] public ?DateTimeImmutable $availableFrom = null,
    ) {}
}

class Item
{
    public int $id;
    public string $name;
    public float $price;
    public Category $category;
    public ?DateTimeImmutable $availableFrom;
}

/** Keeps the items in memory. A real shop has a database. */
class Shop
{
    /** @var array<int, array<string, mixed>> */
    private array $items = [];
    private int $last = 0;

    public function __construct()
    {
        $this->add(new NewItem('Pencil', 1.2));
        $this->add(new NewItem('Notebook', 4.5, Category::Paper));
    }

    public function add(NewItem $item): array
    {
        $id = ++$this->last;

        return $this->items[$id] = ['id' => $id, ...get_object_vars($item)];
    }

    public function get(int $id): array
    {
        return $this->items[$id] ?? abort(404, 'No such item');
    }

    public function all(): array
    {
        return array_values($this->items);
    }

    public function remove(int $id): void
    {
        $this->get($id);
        unset($this->items[$id]);
    }
}

function current_user(#[Auth] string $token): string
{
    return $token === 'demo-token' ? 'demo' : abort(401, 'Unknown token');
}

$site = __DIR__ . '/../docs/_site';
$hasGuide = is_file("$site/index.html");

$app = new App(
    title: 'Example shop',
    version: '1.0.0',
    description: 'Press "Try it out" to send a request. To add or delete items, press Authorize and log in as `demo` with the password `demo`.'
        . ($hasGuide ? ' [Read the Fastor documentation](/guide/index.html).' : ''),
    workers: 1, // The items are in the memory of one worker.
);

$app->provide('auth', OAuth2::password(tokenUrl: '/token'));
$app->singleton(Shop::class, fn() => new Shop());

$app->get('/items', function (Shop $shop, ?Category $category = null, #[Range(1, 100)] int $limit = 20) {
    $items = array_filter($shop->all(), fn(array $item) => $category === null || $item['category'] === $category);

    return array_slice(array_values($items), 0, $limit);
}, response: 'list<Item>', tags: ['items'], summary: 'List items');

$app->get('/items/{id}', fn(int $id, Shop $shop) => $shop->get($id),
    response: Item::class, tags: ['items'], summary: 'Get an item', responses: [404 => 'No such item']);

$app->post('/items', fn(NewItem $item, Shop $shop) => $shop->add($item),
    response: Item::class, status: 201, tags: ['items'], summary: 'Add an item', dependencies: [current_user(...)]);

$app->delete('/items/{id}', fn(int $id, Shop $shop) => $shop->remove($id),
    status: 204, tags: ['items'], summary: 'Delete an item', responses: [404 => 'No such item'], dependencies: [current_user(...)]);

$app->post('/photos', fn(#[Max(1_000_000)] UploadedFile $photo) => ['name' => $photo->name, 'bytes' => $photo->size],
    tags: ['photos'], summary: 'Upload a photo', description: 'Up to 1 MB. It is measured and not kept.');

$app->post('/token', function (PasswordForm $form) {
    // For the example only. Real passwords are stored with password_hash().
    $form->username === 'demo' && $form->password === 'demo' || abort(401, 'Wrong name or password');

    return ['access_token' => 'demo-token', 'token_type' => 'bearer'];
}, tags: ['login'], summary: 'Log in');

$app->get('/me', fn(#[Depends(current_user(...))] string $user) => ['name' => $user], tags: ['login'], summary: 'Who am I?');

if ($hasGuide) {
    $app->static('/guide', $site);
}
$app->get('/', fn(Response $response) => $response->redirect($hasGuide ? '/guide/index.html' : '/docs'), options: ['hidden' => true]);

$app->run();
