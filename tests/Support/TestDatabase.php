<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Config\ConfigurationException;
use EnrolmentSync\Config\DatabaseConfig;
use PDO;
use RuntimeException;

final readonly class TestDatabase
{
    private const string IDENTIFIER_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]{0,62}$/';

    public function __construct(
        public DatabaseConfig $baseConfig,
        public DatabaseConfig $testConfig,
    ) {
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        $baseConfig = DatabaseConfig::fromArray($env);
        $rawTestName = array_key_exists('DB_TEST_NAME', $env) && is_scalar($env['DB_TEST_NAME'])
            ? trim((string) $env['DB_TEST_NAME'])
            : 'sync_test';

        $testDbName = self::validateIsolatedDatabaseName($rawTestName, $baseConfig->database);

        return new self(
            baseConfig: $baseConfig,
            testConfig: $baseConfig->withDatabase($testDbName),
        );
    }

    public static function fromEnvironment(): self
    {
        return self::fromArray(getenv());
    }

    public static function validateIsolatedDatabaseName(string $testDbName, string $devDbName): string
    {
        $trimmed = trim($testDbName);
        if ($trimmed === '' || preg_match(self::IDENTIFIER_PATTERN, $trimmed) !== 1) {
            throw new ConfigurationException(
                'DB_TEST_NAME must be a valid PostgreSQL identifier matching [a-zA-Z_][a-zA-Z0-9_]*.',
            );
        }

        if (strtolower($trimmed) === strtolower(trim($devDbName))) {
            throw new RuntimeException(
                sprintf(
                    'Refusing to run integration tests against primary database "%s"; set a distinct DB_TEST_NAME.',
                    $devDbName,
                ),
            );
        }

        return $trimmed;
    }

    public function ensureDatabaseExists(): void
    {
        $maintenanceConfig = $this->baseConfig->withDatabase('postgres');
        $pdo = self::createPdo($maintenanceConfig);

        $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $statement->execute(['name' => $this->testConfig->database]);

        if ($statement->fetchColumn() !== false) {
            return;
        }

        $pdo->exec(sprintf('CREATE DATABASE "%s"', $this->testConfig->database));
    }

    public function connect(): PDO
    {
        $this->ensureDatabaseExists();

        return self::createPdo($this->testConfig);
    }

    public function connectPrimaryReadOnly(): PDO
    {
        $pdo = self::createPdo($this->baseConfig);
        $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');

        return $pdo;
    }

    public function resetPublicSchema(): void
    {
        $pdo = $this->connect();
        $pdo->exec('DROP SCHEMA IF EXISTS public CASCADE');
        $pdo->exec('CREATE SCHEMA public');
    }

    private static function createPdo(DatabaseConfig $config): PDO
    {
        return new PDO(
            $config->toPdoDsn(),
            $config->user,
            $config->password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ],
        );
    }
}
