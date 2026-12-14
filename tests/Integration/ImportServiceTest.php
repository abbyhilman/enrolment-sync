<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\Apply\StalePreviewException;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ImportServiceTest extends TestCase
{
    private PDO $pdo;
    private TestDatabase $database;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->database = TestDatabase::fromEnvironment();
        $this->database->resetPublicSchema();
        $this->pdo = ConnectionFactory::connect($this->database->testConfig);
        (new SchemaManager($this->pdo))->createSchema();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
        $this->database->resetPublicSchema();
    }

    /** @param list<array<string, string>> $rows */
    private function file(array $rows): string
    {
        $path = CsvFixture::write($rows);
        $this->files[] = $path;
        return $path;
    }

    private function snapshot(): string
    {
        $result = [];
        foreach (['enrolments', 'sync_state', 'import_runs'] as $table) {
            $query = $this->pdo->query("SELECT * FROM $table ORDER BY 1");
            self::assertNotFalse($query);
            $result[$table] = $query->fetchAll();
        }
        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    public function testPreviewUsesReadonlyConnectionAndDoesNotWriteDatabase(): void
    {
        $before = $this->snapshot();
        $readonly = ConnectionFactory::connect($this->database->testConfig);
        $readonly->exec('SET default_transaction_read_only = on');
        $store = (new ImportService($readonly))->preview($this->file([CsvFixture::valid()]));
        try {
            self::assertSame(1, $store->summary()['create']);
            self::assertSame($before, $this->snapshot());
        } finally {
            $store->close();
        }
    }

    public function testApplyAndIdenticalReimportLeaveEveryDatabaseTableUnchanged(): void
    {
        $path = $this->file([CsvFixture::valid()]);
        $service = new ImportService($this->pdo);
        $service->import($path)->close();
        $before = $this->snapshot();
        $store = $service->import($path);
        try {
            self::assertSame(1, $store->summary()['unchanged']);
            self::assertSame($before, $this->snapshot());
        } finally {
            $store->close();
        }
    }

    public function testNewerIdenticalPayloadAdvancesWatermarkAndRejectsIntermediateOlderPayload(): void
    {
        $service = new ImportService($this->pdo);
        $service->import($this->file([CsvFixture::valid(['source_updated_at' => '2026-02-10T08:00:00'])]))->close();
        $store = $service->import($this->file([CsvFixture::valid(['source_updated_at' => '2026-02-20T08:00:00'])]));
        try {
            self::assertSame(1, $store->summary()['update']);
            $row = iterator_to_array($store->rows())[0];
            $changes = json_decode($row['changes_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['source_updated_at'], array_keys($changes));
        } finally {
            $store->close();
        }
        $before = $this->snapshot();
        foreach (['2026-02-15T08:00:00', '2026-02-20T08:00:00'] as $version) {
            $path = $this->file([CsvFixture::valid(['source_updated_at' => $version, 'role' => 'teacher'])]);
            $store = $service->import($path);
            try {
                self::assertSame('stale_source', iterator_to_array($store->rows())[0]['reason']);
                self::assertSame($before, $this->snapshot());
            } finally {
                $store->close();
            }
        }
    }

    public function testPartialAndEmptyFilesNeverDeleteAbsentRows(): void
    {
        $service = new ImportService($this->pdo);
        $path = $this->file([CsvFixture::valid(), CsvFixture::valid(['email' => 'other@example.com'])]);
        $service->import($path)->close();
        $service->import($this->file([CsvFixture::valid()]))->close();
        $before = $this->snapshot();
        $service->import($this->file([]))->close();
        self::assertSame($before, $this->snapshot());
        $count = $this->pdo->query('SELECT COUNT(*) FROM enrolments');
        self::assertNotFalse($count);
        self::assertSame(2, (int) $count->fetchColumn());
    }

    public function testStalePreviewAndChangedFileAreRejectedAndRetryIsIdempotent(): void
    {
        $service = new ImportService($this->pdo);
        $path = $this->file([CsvFixture::valid()]);
        $preview = $service->preview($path);
        try {
            $service->import($this->file([CsvFixture::valid(['email' => 'other@example.com'])]))->close();
            try {
                $service->apply($preview, '12345678-1234-1234-1234-123456789abc');
                self::fail('Stale preview must be rejected.');
            } catch (StalePreviewException) {
                self::assertSame(1, $preview->summary()['create']);
            }
        } finally {
            $preview->close();
        }
        $preview = $service->preview($path);
        try {
            $id = '12345678-1234-1234-1234-123456789abc';
            self::assertFalse($service->apply($preview, $id)['already_applied']);
            $before = $this->snapshot();
            self::assertTrue($service->apply($preview, $id)['already_applied']);
            self::assertSame($before, $this->snapshot());
            file_put_contents($preview->directory() . '/source.csv', 'changed');
            $this->expectException(StalePreviewException::class);
            $service->apply($preview, $id);
        } finally {
            $preview->close();
        }
    }

    public function testMidWriteErrorRollsBackWholeImport(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE FUNCTION fail_import() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN IF NEW.email = 'fail@example.com' THEN RAISE EXCEPTION 'Injected failure'; END IF; RETURN NEW; END;
            $$;
            CREATE TRIGGER fail_import BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION fail_import();
            SQL);
        $before = $this->snapshot();
        try {
            (new ImportService($this->pdo))->import($this->file([
                CsvFixture::valid(), CsvFixture::valid(['email' => 'fail@example.com']),
            ]));
            self::fail('Expected injected write failure.');
        } catch (PDOException) {
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testCliStrictJsonHasNoExtraMetadataAndErrorsStayOnStderr(): void
    {
        $path = $this->file([CsvFixture::valid()]);
        $before = $this->snapshot();
        $cases = [['--file', $path, '--dry-run', '--format=json'], ['--file', $path, '--format=yaml']];
        foreach ($cases as $index => $args) {
            $process = proc_open(
                [PHP_BINARY, 'bin/sync', 'import', ...$args],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
                array_replace(getenv(), ['DATABASE_URL' => '', 'DB_NAME' => $this->database->testConfig->database])
            );
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            if ($index === 0) {
                self::assertSame(0, $exit, (string) $stderr);
                self::assertSame("{\"rows\":[{\"line\":1,\"action\":\"create\",\"reason\":\"ok\"}]}\n", $stdout);
                self::assertSame('', $stderr);
            } else {
                self::assertSame(2, $exit);
                self::assertSame('', $stdout);
                self::assertNotEmpty($stderr);
            }
            self::assertSame($before, $this->snapshot());
        }
    }
}
