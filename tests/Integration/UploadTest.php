<?php

namespace Tests\Integration;

use Fastor\App;
use Fastor\Http\{Request, UploadedFile};
use Fastor\Testing\{TestCase, TestClient};
use Fastor\Validation\Attributes\Max;

class Caption
{
    public function __construct(public string $text, public int $n = 1) {}
}

class UploadTest extends TestCase
{
    private string $file;

    public function testUploads()
    {
        $client = new TestClient($app = new App(docs: true));
        $target = $this->file . '.moved';
        $app->post('/one', fn(UploadedFile $photo) => [$photo->name, $photo->size, $photo->contents()]);
        $app->post('/move', function (UploadedFile $photo) use ($target) { $photo->moveTo($target); });
        $app->post('/optional', fn(?UploadedFile $photo) => $photo?->name);
        $app->post('/small', fn(#[Max(2)] UploadedFile $photo) => 1);
        $app->post('/both', fn(UploadedFile $photo, Caption $caption) => $caption);
        $app->post('/many', fn(Request $r) => count($r->uploads('photos')));

        $name = basename($this->file);
        $this->same([$name, 5, 'hello'], $client->upload('/one', ['photo' => $this->file])->assertStatus(200)->json());
        $client->upload('/move', ['photo' => $this->file])->assertStatus(200);
        $this->same('hello', file_get_contents($target));
        unlink($target);
        $this->same('hello', file_get_contents($this->file)); // The original stays.

        $this->same([['in' => 'body', 'path' => 'photo', 'message' => 'This file is required']],
            $client->upload('/one', [])->assertStatus(422)->json()['details']);
        $client->upload('/one', ['photo' => [$this->file, $this->file]])->assertStatus(422);
        $client->upload('/optional', [])->assertContent('null');
        $empty = ['photo' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]];
        $multipart = ['Content-Type' => 'multipart/form-data; boundary=x'];
        $client->request('POST', '/optional', headers: $multipart, files: $empty)->assertContent('null');
        $empty['photo']['error'] = UPLOAD_ERR_PARTIAL;
        $client->request('POST', '/optional', headers: $multipart, files: $empty)->assertStatus(422);
        $this->same('Must be no more than 2 bytes', $client->upload('/small', ['photo' => $this->file])->assertStatus(422)->json()['details'][0]['message']);
        $client->upload('/both', ['photo' => $this->file], ['text' => 'x', 'n' => '3'])->assertContent('{"text":"x","n":3}');
        $client->upload('/both', ['photo' => $this->file])->assertStatus(422);
        $client->upload('/many', ['photos' => [$this->file, $this->file]])->assertContent('2');

        $body = $client->get('/openapi.json')->json()['paths']['/both']['post']['requestBody'];
        $this->same(['multipart/form-data'], array_keys($body['content']));
        $schema = $body['content']['multipart/form-data']['schema'];
        $this->same(['text', 'n', 'photo'], array_keys($schema['properties']));
        $this->same(['text', 'photo'], $schema['required']);
    }

    public function testNeedsABody()
    {
        $app = new App();
        $app->get('/', fn(UploadedFile $photo) => 1);
        try {
            $app->boot();
        } catch (\LogicException $e) {
            $this->same(true, str_contains($e->getMessage(), 'POST'));
            return;
        }
        throw new \Exception('A GET route with an uploaded file should not boot');
    }

    private function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \Exception('Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function run()
    {
        $this->file = tempnam(sys_get_temp_dir(), 'fastor');
        file_put_contents($this->file, 'hello');
        try {
            $this->testUploads();
            $this->testNeedsABody();
        } finally {
            unlink($this->file);
        }
        echo "PASSED\n";
    }
}
