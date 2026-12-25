<?php

namespace Tests\Integration;

use Fastor\Testing\TestClient;

/** The example app, loaded like a user would test their main.php. */
class SocialHubTest
{
    public function run(): void
    {
        $file = $_ENV['SOCIAL_HUB_DB'] = tempnam(sys_get_temp_dir(), 'fastor');
        ob_start();
        $client = TestClient::load(__DIR__ . '/../../examples/social_hub.php');
        ob_end_clean();
        $name = 'author' . bin2hex(random_bytes(4));

        $user = $client->post('/authors/register', ['email' => 'a@b.co', 'username' => $name, 'age' => '25', 'password' => 'securepassword123'])
            ->assertStatus(200)->assertJson(['username' => $name, 'email' => 'a@b.co'])->json();

        $errors = $client->post('/authors/register', ['email' => 'invalid', 'username' => 'x', 'age' => '10', 'password' => 'short'])
            ->assertStatus(422)->json()['details'];
        if (count($errors) !== 3) {
            throw new \Exception('Expected 3 validation errors, got ' . json_encode($errors));
        }

        $post = $client->json('POST', '/posts', ['title' => 'My First Post', 'content' => 'This is long enough.', 'user_id' => $user['id']])
            ->assertStatus(200)->json();
        if ($post['title'] !== 'My First Post' || $post['author']['username'] !== $name) {
            throw new \Exception('Wrong post: ' . json_encode($post));
        }
        $client->get('/authors/999999999')->assertStatus(404);
        unlink($file);
        unset($_ENV['SOCIAL_HUB_DB']);
        echo "PASSED\n";
    }
}
