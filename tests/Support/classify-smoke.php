<?php

declare(strict_types=1);

use EnrolmentSync\Core\Classification\IntraFileClassifier;
use EnrolmentSync\Tests\Support\CsvFixture;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = CsvFixture::write((static function () {
    for ($line = 1; $line <= 5000; $line++) {
        yield CsvFixture::valid([
            'email' => ($line === 5000 ? 'user1' : 'user' . $line) . '@example.com',
            'role' => $line === 5000 ? 'teacher' : 'student',
        ]);
    }
})());
$started = microtime(true);
try {
    $store = (new IntraFileClassifier())->classify($path);
    try {
        $first = null;
        $last = null;
        foreach ($store->rows() as $row) {
            $first ??= $row;
            $last = $row;
        }
        $summary = $store->summary();
        if ($summary['total'] !== 5000 || $summary['conflict'] !== 2 || $summary['create'] !== 4998) {
            throw new RuntimeException('Unexpected classification counts.');
        }
        if (($first['action'] ?? '') !== 'conflict' || ($last['action'] ?? '') !== 'conflict') {
            throw new RuntimeException('Distant conflict was not resolved for both records.');
        }
        echo json_encode([
            'summary' => $summary, 'memory_limit' => ini_get('memory_limit'),
            'peak_bytes' => memory_get_peak_usage(true), 'seconds' => round(microtime(true) - $started, 3),
        ], JSON_THROW_ON_ERROR) . "\n";
    } finally {
        $store->close();
    }
} finally {
    unlink($path);
}
