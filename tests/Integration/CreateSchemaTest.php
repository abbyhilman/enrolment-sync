<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreateSchemaTest extends TestCase
{
    private TestDatabase $testDb;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->testDb = TestDatabase::fromEnvironment();
        $this->testDb->resetPublicSchema();
        $this->pdo = ConnectionFactory::connect($this->testDb->testConfig);
    }

    protected function tearDown(): void
    {
        $this->testDb->resetPublicSchema();
    }

    public function testFreshSchemaIsIdempotentAndPreservesExistingData(): void
    {
        $manager = new SchemaManager($this->pdo);
        $manager->createSchema();
        $this->insert();
        $this->pdo->exec('UPDATE sync_state SET revision = 7 WHERE id = 1');
        $manager->createSchema();
        $count = $this->pdo->query('SELECT COUNT(*) FROM enrolments');
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
        $revision = $this->pdo->query('SELECT revision FROM sync_state WHERE id = 1');
        self::assertNotFalse($revision);
        self::assertSame(7, (int) $revision->fetchColumn());
        $tables = $this->pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename");
        self::assertNotFalse($tables);
        self::assertSame(['enrolments', 'import_runs', 'sync_state'], $tables->fetchAll(PDO::FETCH_COLUMN));
        $zone = $this->pdo->query('SHOW TIME ZONE');
        self::assertNotFalse($zone);
        self::assertSame('UTC', $zone->fetchColumn());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function invalidEnrolments(): array
    {
        return [
            'role' => [['role' => 'admin'], '23514'],
            'status' => [['status' => 'archived'], '23514'],
            'date order' => [['ends_at' => '2026-01-01T00:00:00Z'], '23514'],
            'email normalisation' => [['email' => 'A@EXAMPLE.COM'], '23514'],
            'course normalisation' => [['course_code' => ' cs101 '], '23514'],
            'empty name' => [['last_name' => ' '], '23514'],
        ];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('invalidEnrolments')]
    public function testDatabaseRejectsInvalidStates(array $overrides, string $state): void
    {
        (new SchemaManager($this->pdo))->createSchema();
        try {
            $this->insert($overrides);
            self::fail('Database should have rejected the row.');
        } catch (PDOException $error) {
            self::assertSame($state, $error->getCode());
        }
    }

    public function testIdentityIsUnique(): void
    {
        (new SchemaManager($this->pdo))->createSchema();
        $this->insert();
        try {
            $this->insert();
            self::fail('Duplicate identity should fail.');
        } catch (PDOException $error) {
            self::assertSame('23505', $error->getCode());
        }
    }

    public function testCliCreateSchemaTwiceAndInvalidArguments(): void
    {
        $environment = array_replace(getenv(), [
            'DATABASE_URL' => '', 'DB_NAME' => $this->testDb->testConfig->database,
        ]);
        foreach ([['create-schema'], ['create-schema'], ['create-schema', '--unknown']] as $index => $args) {
            $process = proc_open(
                [PHP_BINARY, 'bin/sync', ...$args],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
                $environment,
            );
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            if ($index < 2) {
                self::assertSame(0, $exit, (string) $stderr);
                self::assertSame("Schema is ready.\n", $stdout);
                self::assertSame('', $stderr);
            } else {
                self::assertSame(2, $exit);
                self::assertSame('', $stdout);
                self::assertStringContainsString('Usage:', (string) $stderr);
            }
        }
    }

    public function testCliConnectionFailureDoesNotLeakCredentials(): void
    {
        $process = proc_open(
            [PHP_BINARY, 'bin/sync', 'create-schema'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            array_replace(getenv(), [
                'DATABASE_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1',
                'DB_PASSWORD' => 'secret-must-not-appear-in-errors',
            ]),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertSame(
            "Unable to create schema. Check database availability and configuration.\n",
            $stderr,
        );
    }

    /** @param array<string, string> $overrides */
    private function insert(array $overrides = []): void
    {
        $values = array_replace([
            'email' => 'student@example.com', 'first_name' => 'Tāne', 'last_name' => "O'Brien",
            'course_code' => 'CS101', 'role' => 'student', 'starts_at' => '2026-03-01T00:00:00Z',
            'ends_at' => '2026-11-01T00:00:00Z', 'status' => 'active',
            'source_updated_at' => '2026-02-01T00:00:00Z',
        ], $overrides);
        $this->pdo->prepare(<<<'SQL'
            INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
            VALUES (
                :email, :first_name, :last_name, :course_code, :role,
                :starts_at, :ends_at, :status, :source_updated_at
            )
            SQL)->execute($values);
    }
}
