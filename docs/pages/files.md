# Forms and uploads

HTML forms need nothing special. A class or `#[Body]` reads them the same way as JSON, and texts such
as `"5"` become numbers where the type says so.

A file is an `UploadedFile`:

```php
use Fastor\Http\UploadedFile;
use Fastor\Validation\Attributes\Max;

class Profile
{
    public function __construct(public string $name) {}
}

$app->post('/avatar', function (#[Max(500_000)] UploadedFile $avatar, Profile $profile) {
    $path = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16));
    $avatar->moveTo($path);
    return [$profile->name, $avatar->name, $avatar->size];
});
```

`Max` counts the bytes. Use `?UploadedFile` when the file can be left out. The server deletes the
file after the request, unless you move it.

## Several files

```php
use Fastor\Attributes\Body;

$app->post('/photos', fn(#[Body(listOf: UploadedFile::class)] array $photos) => count($photos));
```

The field in the form is `<input type="file" name="photos[]" multiple>`.

## Only some kinds of files

Look into the file. What the client says about it can be wrong.

```php
$app->post('/pictures', function (UploadedFile $picture) {
    $type = new finfo(FILEINFO_MIME_TYPE)->file($picture->path);
    in_array($type, ['image/png', 'image/jpeg', 'image/webp'], true) || abort(415, 'Send a PNG, JPEG or WebP');

    return $type;
});
```

```php after
$client->upload('/pictures', ['picture' => __FILE__])->assertStatus(415);
```

## Send it from a browser

```html
<form action="/avatar" method="post" enctype="multipart/form-data">
  <input name="name">
  <input name="avatar" type="file">
  <button>Save</button>
</form>
```

With JavaScript, don't set the content type yourself. The browser adds what the server needs to find the
parts:

```js
const data = new FormData()
data.append('name', 'Ann')
data.append('avatar', input.files[0])
await fetch('/avatar', { method: 'POST', body: data })
```

## Do not trust them

- `$name` and `$type` are what the client claims. Never use the name as a path. Make up your own, as
  above.
- Look at the content before you show a file to others. For pictures, load and save them again.
- Keep uploads outside of a directory that is served with `static()`.

## Larger files

A request can have 2 MB. More needs `new App(maxBodySize: 50 * 1024 * 1024)`. The server holds the
request in memory until it is complete, so think of how many may arrive at once.
