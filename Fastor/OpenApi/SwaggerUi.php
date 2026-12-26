<?php

declare(strict_types=1);

namespace Fastor\OpenApi;

/**
 * The page behind /docs. The app serves its files too, so that it works without
 * internet access and no other host can change what runs on the origin of the API.
 *
 * To update: replace the files in swagger-ui/ with those of the npm package
 * swagger-ui-dist, and change VERSION and the hashes.
 *
 * @internal
 */
final class SwaggerUi
{
    public const string DIRECTORY = __DIR__ . '/swagger-ui';

    /** Files and their hashes. */
    public const array FILES = [
        'swagger-ui.css' => 'sha384-z/AtSaOHGn5MJ5auAHXUypohywlIWLBZo1jeGmhdpVIbCnFhxAH92cwdV41oyINc',
        'swagger-ui-bundle.js' => 'sha384-fUpRgC19yPykTqzdrUbdAg8NTiu16NEKf9U12J+IJWCg8/1mEI8f2+PEIz60Wyd+',
    ];

    private const string VERSION = '5.36.0';

    /** @param string $filesUrl Where the app serves FILES. */
    public static function html(string $title, string $documentUrl, string $filesUrl): string
    {
        $title = htmlspecialchars($title);
        $url = json_encode($documentUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $files = htmlspecialchars($filesUrl);
        $version = self::VERSION; // In the address, because browsers keep the files for long.

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>$title</title>
                <link rel="icon" href="data:,">
                <link rel="stylesheet" href="$files/swagger-ui.css?v=$version">
            </head>
            <body style="margin: 0">
                <div id="swagger-ui"></div>
                <script src="$files/swagger-ui-bundle.js?v=$version"></script>
                <script>
                    SwaggerUIBundle({url: $url, dom_id: '#swagger-ui', deepLinking: true});
                </script>
            </body>
            </html>
            HTML;
    }
}
