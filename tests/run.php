<?php

require_once __DIR__ . '/../vendor/autoload.php';

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new \ErrorException($message, 0, $level, $file, $line);
});

echo "--- FASTOR COMPREHENSIVE TEST SUITE ---\n\n";

// Every *Test.php runs, so that none can be forgotten in a list.
$tests = [];
foreach (['Unit', 'Integration'] as $suite) {
    foreach (glob(__DIR__ . "/$suite/*Test.php") as $file) {
        require_once $file;
        $tests[] = "Tests\\$suite\\" . basename($file, '.php');
    }
}

$failCount = 0;
foreach ($tests as $testClass) {
    try {
        echo "Running " . (new \ReflectionClass($testClass))->getShortName() . "... ";
        \Fastor\App::resetInstance();
        // Leave out what the apps log.
        ob_start(fn($out) => preg_replace('/^.*\{"timestamp".*\n/m', '', $out));
        (new $testClass())->run();
    } catch (\Throwable $e) {
        echo "FAILED: " . get_class($e) . ": " . $e->getMessage() . "\n";
        echo "  at {$e->getTrace()[0]["file"]}:{$e->getTrace()[0]["line"]}\n";
        $failCount++;
    } finally {
        ob_end_flush();
    }
}

echo "\n--- TEST RESULTS ---\n";
if ($failCount === 0) {
    echo "ALL TESTS PASSED! 🚀\n";
    exit(0);
} else {
    echo "$failCount TESTS FAILED. ❌\n";
    exit(1);
}
