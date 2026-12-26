# Deployment

`fastor run` starts the server for production. It listens on all interfaces, runs one worker per CPU core,
and hides the documentation and the messages of exceptions.

```bash
fastor run
```

Add Fastor to the project first, with `composer require fastor/fastor`. The version is in `composer.lock`
then, and the server gets the one you tested.

## Settings of PHP

```ini
opcache.enable_cli=1
opcache.jit=tracing
opcache.jit_buffer_size=64M
```

Code is loaded once. After a deployment, restart the server.

## Docker

```dockerfile
FROM php:8.5-cli

RUN pecl install openswoole && docker-php-ext-enable openswoole \
    && printf 'opcache.enable_cli=1\nopcache.jit=tracing\nopcache.jit_buffer_size=64M\n' \
        > /usr/local/etc/php/conf.d/fastor.ini

WORKDIR /app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN apt-get update && apt-get install -y --no-install-recommends unzip \
    && composer install --no-dev --optimize-autoloader && rm -rf /var/lib/apt/lists/*
COPY . .

USER www-data
EXPOSE 8000
CMD ["vendor/bin/fastor", "run"]
```

Add `vendor`, `.env` and `.git` to `.dockerignore`, or they end up in the image.

When it is stopped, the server lets running requests finish, for up to 10 seconds. `docker stop` also
waits 10 seconds. Give it a little more with `docker stop --time 15` if your requests take long.

## systemd

```ini
[Unit]
Description=My API
After=network.target

[Service]
WorkingDirectory=/srv/api
ExecStart=/srv/api/vendor/bin/fastor run
Environment=FASTOR_HOST=127.0.0.1 PORT=8000
User=www-data
Restart=always

[Install]
WantedBy=multi-user.target
```

## nginx

Let nginx or a load balancer handle HTTPS, and pass requests on:

```nginx
location / {
    proxy_pass http://127.0.0.1:8000;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    # For WebSockets
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
}
```

Add `TrustedProxyMiddleware` so that `$request->ip()` is the visitor and not nginx. See
[Behind a proxy](middleware.md#behind-a-proxy).

## Logs and health

Logs are lines of JSON on stdout, where Docker and systemd collect them. Pass any PSR-3 logger to the
app to change that: `new App(logger: $monolog)`. A route for health checks is one line:

```php
$app->get('/health', fn() => 'ok', options: ['hidden' => true]);
```

## Before you go live

- `FASTOR_ENV` is not `development`.
- Database connections come from a [pool](database.md), and workers × size is below the database's limit.
- [Settings](settings.md) without a sensible default have none, so a missing one stops the start.
- CORS lists your websites and not `*`, if the API uses cookies.
