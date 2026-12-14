<?php

declare(strict_types=1);

use EnrolmentSync\Cli\Application;

require dirname(__DIR__) . '/vendor/autoload.php';

$started = microtime(true);
register_shutdown_function(static function () use ($started): void {
    fwrite(STDERR, 'BENCHMARK_METRICS:' . json_encode([
        'php' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'),
        'peak_bytes' => memory_get_peak_usage(true), 'seconds' => round(microtime(true) - $started, 3),
    ], JSON_THROW_ON_ERROR) . "\n");
});
exit((new Application())->run(array_slice($argv, 1)));
