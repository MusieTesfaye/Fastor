<?php

require __DIR__ . '/../vendor/autoload.php';

use Fastor\App;
use Fastor\Validation\Attributes\Range;

class User
{
    public function __construct(
        public string $name,
        #[Range(0, 150)] public int $age,
    ) {}
}

$app = new App(title: 'Fastor example');

$app->get('/', fn() => ['message' => 'Hello from Fastor']);

$app->get('/user/{name}', fn(string $name, int $age = 25) => new User($name, $age));

$app->post('/echo', fn(User $user) => $user);

$app->run();
