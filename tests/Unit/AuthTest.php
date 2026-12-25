<?php

namespace Tests\Unit;

use Fastor\App;
use Fastor\Attributes\Auth;
use Fastor\Auth\ApiKey;
use Fastor\Auth\Bearer;
use Fastor\Testing\TestCase;

class AuthTest extends TestCase
{
    public function testBearer()
    {
        $app = new App();
        $app->registerDependency('auth', new Bearer());
        $app->get('/me', fn(#[Auth] string $token) => ['token' => $token]);

        // The token of one user must never be remembered for the next one.
        $this->get('/me', ['Authorization' => 'Bearer alice'])->assertStatus(200)->assertJson(['token' => 'alice']);
        $this->get('/me', ['Authorization' => 'Bearer bob'])->assertStatus(200)->assertJson(['token' => 'bob']);
        $this->get('/me')->assertStatus(401);
        $this->get('/me', ['Authorization' => 'Bearer '])->assertStatus(401);
    }

    public function testApiKey()
    {
        $app = new App();
        $app->provide('auth', new ApiKey('X-API-Key'));
        $app->get('/key', fn(#[Auth] string $key) => ['key' => $key]);

        $this->get('/key', ['X-API-Key' => 's1'])->assertJson(['key' => 's1']);
        $this->get('/key', ['X-API-Key' => 's2'])->assertJson(['key' => 's2']);
        $this->get('/key')->assertStatus(401);
    }

    public function run()
    {
        $this->testBearer();
        $this->testApiKey();
        echo "PASSED\n";
    }
}
