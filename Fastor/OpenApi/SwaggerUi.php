<?php

declare(strict_types=1);

namespace Fastor\OpenApi;

/**
 * The page behind /docs. Its scripts come from a CDN and run on the origin of
 * the API, so their version is fixed and the browser verifies their hash.
 *
 * @internal
 */
final class SwaggerUi
{
    private const string VERSION = '5.36.0';
    private const string CSS = 'sha384-z/AtSaOHGn5MJ5auAHXUypohywlIWLBZo1jeGmhdpVIbCnFhxAH92cwdV41oyINc';
    private const string BUNDLE = 'sha384-fUpRgC19yPykTqzdrUbdAg8NTiu16NEKf9U12J+IJWCg8/1mEI8f2+PEIz60Wyd+';

    public static function html(string $title, string $documentUrl): string
    {
        $title = htmlspecialchars($title);
        $url = json_encode($documentUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $cdn = 'https://unpkg.com/swagger-ui-dist@' . self::VERSION;
        $css = self::CSS;
        $bundle = self::BUNDLE;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>$title</title>
                <link rel="stylesheet" href="$cdn/swagger-ui.css" integrity="$css" crossorigin="anonymous">
            </head>
            <body style="margin: 0">
                <div id="swagger-ui"></div>
                <script src="$cdn/swagger-ui-bundle.js" integrity="$bundle" crossorigin="anonymous"></script>
                <script>
                    SwaggerUIBundle({url: $url, dom_id: '#swagger-ui', deepLinking: true});
                </script>
            </body>
            </html>
            HTML;
    }
}
