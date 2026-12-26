<?php

/**
 * Runs the examples of the documentation:
 *
 *     php docs/test.php [page.md ...]
 *
 * The PHP blocks of a page are one app. Every http block is a request and the
 * answer that readers are shown, and has to be the real one. After ```php:
 * "reset" starts another app, "after" runs with $client and $app like a test,
 * and "skip" is for what cannot run here.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Fastor\Testing\TestClient;

if (($argv[1] ?? '') === '--app') {
    [$app, $after, $requests] = json_decode(file_get_contents($argv[2]), true);
    $file = "$argv[2].php";
    file_put_contents($file, $app);
    $client = TestClient::load($file);
    $client->app->boot();
    foreach ($requests as [$method, $uri, $headers, $body, $status, $expected, $line]) {
        $form = str_contains($headers['Content-Type'] ?? '', 'urlencoded') ? (parse_str($body, $fields) ?? $fields) : null;
        $response = $client->request($method, $uri, $form, $form === null ? $body : '', $headers);
        $got = trim($response->getContent());
        $same = $expected === '' || $got === $expected
            || (json_validate($expected) && json_decode($got, true) == json_decode($expected, true));
        if ($response->response()->getStatusCode() !== $status || !$same) {
            fwrite(STDERR, "line $line: $method $uri answers {$response->response()->getStatusCode()}\n$got\n");
            exit(1);
        }
    }
    foreach ($after as $code) {
        file_put_contents($file, $code);
        (static function (string $file, TestClient $client, Fastor\App $app): void {
            require $file;
        })($file, $client, $client->app);
    }
    exit(0);
}

$pages = array_slice($argv, 1) ?: glob(__DIR__ . '/pages/*.md');
$failed = $blocks = 0;
foreach ($pages as $page) {
    $text = file_get_contents($page);
    preg_match_all('/^```(\w+)([^\n]*)\n(.*?)^```$/ms', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $apps = [];
    $current = -1;
    foreach ($matches as $match) {
        [[, $offset], [$language], [$flags], [$code]] = $match;
        $line = substr_count($text, "\n", 0, $offset) + 1;
        $flags = trim($flags);
        if ($language === 'php' && $flags !== 'skip') {
            if ($flags === 'reset' || $current < 0) {
                $apps[++$current] = ['uses' => ['use Fastor\App;' => true], 'code' => '', 'after' => [], 'requests' => []];
            }
            $code = preg_replace(['/^<\?php\n/', '/^require __DIR__.*\n/m', '/^\$app = new App.*\n/m'], '', $code);
            $code = preg_replace_callback('/^use [^;]+;\n/m', static function (array $use) use (&$apps, $current): string {
                $apps[$current]['uses'][trim($use[0])] = true;
                return '';
            }, $code);
            $flags === 'after' ? $apps[$current]['after'][] = $code : $apps[$current]['code'] .= $code;
            $blocks++;
        } elseif ($language === 'http') {
            [$request, $answer] = preg_split('/\n\n(?=\d{3}\n)/', $code, 2);
            [$head, $body] = explode("\n\n", $request, 2) + [1 => ''];
            $lines = explode("\n", trim($head));
            [$method, $uri] = explode(' ', array_shift($lines), 2);
            $headers = [];
            foreach ($lines as $header) {
                [$name, $value] = explode(': ', $header, 2);
                $headers[$name] = $value;
            }
            [$status, $expected] = explode("\n", $answer, 2) + [1 => ''];
            $apps[$current]['requests'][] = [$method, $uri, $headers, trim($body), (int) $status, trim($expected), $line];
            $blocks++;
        }
    }

    foreach ($apps as $app) {
        $uses = implode("\n", array_keys($app['uses']));
        $file = tempnam(sys_get_temp_dir(), 'fastor-docs');
        file_put_contents($file, json_encode([
            "<?php\n$uses\n\$app = new App(docs: true, accessLog: false);\n$app[code]",
            array_map(static fn(string $code) => "<?php\n$uses\n$code", $app['after']),
            $app['requests'],
        ]));
        $output = [];
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'zend.assertions=1', __FILE__, '--app', $file])) . ' 2>&1', $output, $status);
        array_map(unlink(...), array_filter([$file, "$file.php"], is_file(...)));
        if ($status !== 0) {
            $failed++;
            echo basename($page) . ' ' . implode("\n  ", $output) . "\n\n";
        }
    }
}

// The reference has every public method that is meant for users.
if (count($argv) === 1) {
    $reference = implode('', array_map(file_get_contents(...), glob(__DIR__ . '/pages/reference-*.md')));
    $classes = [
        Fastor\App::class, Fastor\Router::class, Fastor\BackgroundTasks::class, Fastor\Http\Request::class,
        Fastor\Http\Response::class, Fastor\Http\UploadedFile::class, Fastor\Runtime\Pool::class,
        Fastor\WebSocket\Frame::class, Fastor\WebSocket\Connection::class, Fastor\WebSocket\Broadcast::class,
        Fastor\Auth\OAuth2::class, Fastor\Auth\BasicCredentials::class, Fastor\Auth\PasswordForm::class,
        Fastor\Exceptions\HttpException::class, Fastor\Exceptions\ValidationException::class, Fastor\Testing\TestClient::class,
        Fastor\Testing\TestResponse::class, Fastor\Testing\TestWebSocket::class,
    ];
    foreach ($classes as $class) {
        foreach (new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isInternal() || $method->isConstructor() || str_starts_with($method->name, '__')
                || $method->getDeclaringClass()->isInternal() || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }
            if (!preg_match("/\\b$method->name\\(/", $reference)) {
                $failed++;
                echo "The reference does not have $class::$method->name()\n";
            }
        }
    }
    foreach (new ReflectionMethod(Fastor\App::class, '__construct')->getParameters() as $option) {
        if (!str_contains($reference, " \$$option->name`")) {
            $failed++;
            echo "The reference does not have the option $option->name\n";
        }
    }
    foreach (glob(__DIR__ . '/../Fastor/{Attributes,Validation/Attributes,Middleware}/*.php', GLOB_BRACE) as $file) {
        $class = basename($file, '.php');
        if ($class !== 'MiddlewareStack' && !str_contains($reference, $class)) {
            $failed++;
            echo "The reference does not have $class\n";
        }
    }
}

echo $failed === 0 ? "All $blocks examples in " . count($pages) . " pages work\n" : "$failed failed\n";
exit($failed === 0 ? 0 : 1);
