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

## Do not trust them

- `$name` and `$type` are what the client claims. Never use the name as a path. Make up your own, as
  above.
- Look at the content before you show a file to others. For pictures, load and save them again.
- Keep uploads outside of a directory that is served with `static()`.

## Larger files

A request can have 2 MB. More needs `new App(maxBodySize: 50 * 1024 * 1024)`. The server holds the
request in memory until it is complete, so think of how many may arrive at once.
