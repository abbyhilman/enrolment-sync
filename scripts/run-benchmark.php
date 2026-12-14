<?php

declare(strict_types=1);

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\TestDatabase;

require dirname(__DIR__) . '/vendor/autoload.php';

$total = 200000;
$database = TestDatabase::fromArray(array_replace(getenv(), ['DB_TEST_NAME' => 'sync_benchmark']));
$database->resetPublicSchema();
$pdo = ConnectionFactory::connect($database->testConfig);
(new SchemaManager($pdo))->createSchema();
$directory = sys_get_temp_dir() . '/sync-benchmark-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$file = CsvFixture::write((static function () use ($total) {
    for ($line = 1; $line <= $total; $line++) {
        $values = ['email' => 'user' . $line . '@example.com'];
        $values = array_replace($values, match ($line) {
            2 => ['email' => 'invalid'],
            3, 9 => ['last_name' => ''],
            4 => ['starts_at' => 'bad-date'],
            5 => ['ends_at' => '2026-01-01T00:00:00'],
            7 => ['email' => 'user6@example.com', 'source_updated_at' => '2026-02-10T08:00:00'],
            8 => ['email' => 'user6@example.com', 'source_updated_at' => '2026-02-12T08:00:00'],
            10 => ['starts_at' => '2026-07-11T09:00:00'],
            $total => ['email' => 'user1@example.com', 'role' => 'teacher'],
            default => [],
        });
        if ($line === 9) {
            $values['email'] = 'user6@example.com';
            $values['role'] = 'teacher';
        }
        yield CsvFixture::valid($values);
    }
})());

/** Validates the exact flat CLI contract one JSON object at a time, without a 200k-row PHP array.
 * @return array<string, int>
 */
$validateOutput = static function (string $path, int $total): array {
    $stream = fopen($path, 'rb');
    if ($stream === false || fread($stream, 9) !== '{"rows":[') {
        throw new RuntimeException('Invalid CLI JSON prefix.');
    }
    $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0];
    try {
        for ($line = 1; $line <= $total; $line++) {
            $object = '';
            do {
                $char = fgetc($stream);
                if ($char === false || strlen($object) > 256) {
                    throw new RuntimeException('Invalid bounded row object.');
                }
                $object .= $char;
            } while ($char !== '}');
            /** @var array{line: int, action: string, reason: string} $row */
            $row = json_decode($object, true, 16, JSON_THROW_ON_ERROR);
            $validShape = array_keys($row) === ['line', 'action', 'reason'] && $row['line'] === $line;
            if (!$validShape || !isset($counts[$row['action']])) {
                throw new RuntimeException('Invalid CLI row contract.');
            }
            $isConflict = $row['action'] === 'conflict' && $row['reason'] === 'role_conflict_in_file';
            if (in_array($line, [1, $total], true) && !$isConflict) {
                throw new RuntimeException('Distant conflict was not preserved.');
            }
            $counts[$row['action']]++;
            $expectedReason = match ($line) {
                1, $total => 'role_conflict_in_file',
                2 => 'invalid_email',
                3, 9 => 'missing_field',
                4 => 'bad_date',
                5 => 'ends_before_start',
                7 => 'stale_source',
                8 => 'duplicate_in_file',
                default => 'ok',
            };
            if ($row['reason'] !== $expectedReason) {
                throw new RuntimeException('Unexpected benchmark reason code at record ' . $line);
            }
            if (fgetc($stream) !== ($line === $total ? ']' : ',')) {
                throw new RuntimeException('Invalid JSON separator.');
            }
        }
        if (stream_get_contents($stream) !== "}\n") {
            throw new RuntimeException('Unexpected CLI JSON suffix.');
        }
    } finally {
        fclose($stream);
    }
    return $counts;
};

try {
    foreach (['dry-run', 'apply'] as $mode) {
        $beforeWorkspaces = glob(sys_get_temp_dir() . '/enrolment-*', GLOB_ONLYDIR) ?: [];
        $output = $directory . '/' . $mode . '.json';
        $errors = $directory . '/' . $mode . '.stderr';
        $arguments = [
            PHP_BINARY, '-d', 'memory_limit=128M', 'scripts/benchmark-child.php',
            'import', '--file', $file, '--format=json',
        ];
        if ($mode === 'dry-run') {
            $arguments[] = '--dry-run';
        }
        $process = proc_open(
            $arguments,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $errors, 'w']],
            $pipes,
            dirname(__DIR__),
            array_replace(getenv(), ['DATABASE_URL' => '', 'DB_NAME' => $database->testConfig->database])
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start benchmark process.');
        }
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException('Benchmark child failed: ' . file_get_contents($errors));
        }
        $counts = $validateOutput($output, $total);
        $afterWorkspaces = glob(sys_get_temp_dir() . '/enrolment-*', GLOB_ONLYDIR) ?: [];
        if (array_diff($afterWorkspaces, $beforeWorkspaces) !== []) {
            throw new RuntimeException('Benchmark left a temporary workspace behind.');
        }
        if ($counts !== ['create' => 199991, 'update' => 0, 'unchanged' => 0, 'skip' => 7, 'conflict' => 2]) {
            throw new RuntimeException('Unexpected benchmark action counts.');
        }
        $query = $pdo->query('SELECT COUNT(*) FROM enrolments');
        if ($query === false || (int) $query->fetchColumn() !== ($mode === 'apply' ? 199991 : 0)) {
            throw new RuntimeException('Unexpected persisted row count.');
        }
        $stderr = (string) file_get_contents($errors);
        if (preg_match('/^BENCHMARK_METRICS:(.+)$/m', $stderr, $match) !== 1) {
            throw new RuntimeException('Missing child metrics.');
        }
        /** @var array<string, int|string|float> $metrics */
        $metrics = json_decode($match[1], true, 16, JSON_THROW_ON_ERROR);
        $result = ['mode' => $mode, 'rows' => $total, 'exit' => $exit, 'counts' => $counts,
            'temp_cleanup' => true, ...$metrics];
        echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
    }
} finally {
    unlink($file);
    foreach (glob($directory . '/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($directory);
    $database->resetPublicSchema();
}
