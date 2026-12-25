# Settings

Describe the configuration with a class. The values come from environment variables, or from a `.env`
file next to `main.php`.

```php
class Settings
{
    public function __construct(
        public string $databaseUrl = 'sqlite::memory:',
        public int $poolSize = 16,
        public bool $beta = false,
        public array $origins = [],
    ) {}
}

$settings = $app->settings(Settings::class);

$app->get('/beta', fn(Settings $settings) => $settings->beta);
```

```ini
DATABASE_URL=mysql:host=db;dbname=shop
POOL_SIZE=32
BETA=true
ORIGINS=https://a.example, https://b.example
```

`$databaseUrl` is `DATABASE_URL`. An array is separated by commas. With
`$app->settings(Settings::class, prefix: 'SHOP_')` it would be `SHOP_DATABASE_URL`.

Leave out the default for what must be set. The server does not start without it, and tells you the
names of all that are missing or invalid. Values are not in that message, because they may be secret.

Real environment variables win over `.env`. Don't commit `.env`.

## Single values

`env('SMTP_URL', 'smtp://localhost')` reads one variable, and turns `true`, `false` and `null` into
what they say.
