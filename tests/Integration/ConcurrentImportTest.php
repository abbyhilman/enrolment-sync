<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ConcurrentImportTest extends TestCase
{
    public function testTwoRealWritersWaitOnLockAndPreserveNewestVersionFiveTimes(): void
    {
        $database = TestDatabase::fromEnvironment();
        $database->resetPublicSchema();
        $pdo = ConnectionFactory::connect($database->testConfig);
        $monitor = ConnectionFactory::connect($database->testConfig);
        (new SchemaManager($pdo))->createSchema();
        $paths = [
            CsvFixture::write([CsvFixture::valid(['source_updated_at' => '2026-02-10T08:00:00'])]),
            CsvFixture::write([CsvFixture::valid(['source_updated_at' => '2026-02-20T08:00:00', 'role' => 'teacher'])]),
        ];
        try {
            for ($iteration = 0; $iteration < 5; $iteration++) {
                $pdo->exec('DELETE FROM enrolments');
                $pdo->beginTransaction();
                $pdo->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync_apply'))");
                $children = [];
                foreach ($paths as $index => $path) {
                    $env = array_replace(getenv(), [
                        'DATABASE_URL' => '', 'DB_NAME' => $database->testConfig->database,
                        'PGAPPNAME' => 'sync-concurrency-' . $index,
                    ]);
                    $process = proc_open(
                        [PHP_BINARY, 'bin/sync', 'import', '--file', $path, '--format=json'],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                        dirname(__DIR__, 2),
                        $env
                    );
                    self::assertIsResource($process);
                    $children[] = [$process, $pipes];
                }
                try {
                    $deadline = microtime(true) + 5;
                    do {
                        $query = $monitor->query(
                            "SELECT COUNT(*) FROM pg_stat_activity WHERE datname=current_database() "
                            . "AND wait_event='advisory'",
                        );
                        self::assertNotFalse($query);
                        $waiting = (int) $query->fetchColumn();
                        if ($waiting === 2) {
                            break;
                        }
                        usleep(10000);
                    } while (microtime(true) < $deadline);
                    self::assertSame(2, $waiting, 'Both real processes must reach the writer lock before release.');
                } finally {
                    $pdo->rollBack();
                    foreach ($children as [$process, $pipes]) {
                        $stdout = stream_get_contents($pipes[1]);
                        $stderr = stream_get_contents($pipes[2]);
                        fclose($pipes[1]);
                        fclose($pipes[2]);
                        self::assertSame(0, proc_close($process), (string) $stderr);
                        self::assertIsArray(json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR));
                    }
                }
                $query = $pdo->query('SELECT role FROM enrolments');
                self::assertNotFalse($query);
                self::assertSame(['teacher'], $query->fetchAll(PDO::FETCH_COLUMN));
            }
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($paths as $path) {
                unlink($path);
            }
            $database->resetPublicSchema();
        }
    }

    public function testLockTimeoutLeavesDatabaseUntouched(): void
    {
        $database = TestDatabase::fromEnvironment();
        $database->resetPublicSchema();
        $holder = ConnectionFactory::connect($database->testConfig);
        (new SchemaManager($holder))->createSchema();
        $holder->beginTransaction();
        $holder->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync_apply'))");
        $path = CsvFixture::write([CsvFixture::valid()]);
        try {
            try {
                (new ImportService(ConnectionFactory::connect($database->testConfig), 100))->import($path);
                self::fail('Expected lock timeout.');
            } catch (PDOException $error) {
                self::assertSame('55P03', $error->getCode());
            }
            $query = $holder->query('SELECT COUNT(*) FROM enrolments');
            self::assertNotFalse($query);
            self::assertSame(0, (int) $query->fetchColumn());
        } finally {
            $holder->rollBack();
            unlink($path);
            $database->resetPublicSchema();
        }
    }
}
