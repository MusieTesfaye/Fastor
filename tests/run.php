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

$tests = [
    // Unit Tests
    \Tests\Unit\RouterTest::class,
    \Tests\Unit\MapperTest::class,
    \Tests\Unit\ParameterResolverTest::class,
    \Tests\Unit\AuthTest::class,
    \Tests\Unit\HydratorTest::class,
    \Tests\Unit\DependencyTest::class,
    \Tests\Unit\ReviewTest::class,

    // Integration Tests
    \Tests\Integration\AppFlowTest::class,
    \Tests\Integration\HttpFeaturesTest::class,
    \Tests\Integration\OpenApiDocTest::class,
    \Tests\Integration\SocialHubTest::class,
];

// Ensure we load the test files manually since our autoloader might be configured for Fastor/ only
foreach (glob(__DIR__ . '/Unit/*.php') as $filename) require_once $filename;
foreach (glob(__DIR__ . '/Integration/*.php') as $filename) require_once $filename;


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
