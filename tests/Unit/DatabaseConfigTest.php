<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Config\ConfigurationException;
use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseConfigTest extends TestCase
{
    public function testBuildsConfigAndDsnFromIndividualEnvVariables(): void
    {
        $config = DatabaseConfig::fromArray([
            'DB_HOST' => 'db.internal',
            'DB_PORT' => '5433',
            'DB_NAME' => 'enrolments_prod',
            'DB_USER' => 'sync_user',
            'DB_PASSWORD' => 's3cr3t!',
        ]);

        self::assertSame('db.internal', $config->host);
        self::assertSame(5433, $config->port);
        self::assertSame('enrolments_prod', $config->database);
        self::assertSame('sync_user', $config->user);
        self::assertSame('s3cr3t!', $config->password);
        self::assertSame('pgsql:host=db.internal;port=5433;dbname=enrolments_prod', $config->toPdoDsn());
    }

    public function testDefaultsPortTo5432WhenDbPortIsOmitted(): void
    {
        $config = DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => '',
        ]);

        self::assertSame(5432, $config->port);
        self::assertSame('', $config->password);
    }

    public function testParsesDatabaseUrlAndPrefersItOverIndividualVariables(): void
    {
        $config = DatabaseConfig::fromArray([
            'DATABASE_URL' => 'postgresql://app_user:p%40ss%3Aword@pg.example:6432/custom_db',
            'DB_HOST' => 'ignored-host',
            'DB_NAME' => 'ignored_db',
            'DB_USER' => 'ignored_user',
            'DB_PASSWORD' => 'ignored_pass',
        ]);

        self::assertSame('pg.example', $config->host);
        self::assertSame(6432, $config->port);
        self::assertSame('custom_db', $config->database);
        self::assertSame('app_user', $config->user);
        self::assertSame('p@ss:word', $config->password);
        self::assertSame('pgsql:host=pg.example;port=6432;dbname=custom_db', $config->toPdoDsn());
    }

    public function testWithDatabaseReturnsImmutableCopy(): void
    {
        $original = new DatabaseConfig('db', 5432, 'sync', 'sync', 'secret');
        $isolated = $original->withDatabase('sync_test');

        self::assertSame('sync', $original->database);
        self::assertSame('sync_test', $isolated->database);
        self::assertSame('pgsql:host=db;port=5432;dbname=sync_test', $isolated->toPdoDsn());
    }

    public function testThrowsWhenRequiredEnvironmentVariableIsMissing(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_HOST');

        DatabaseConfig::fromArray([
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ]);
    }

    public function testThrowsOnNonNumericOrOutOfRangePort(): void
    {
        $this->expectException(ConfigurationException::class);

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_PORT' => '70000',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ]);
    }

    public function testThrowsOnUnsupportedDatabaseUrlScheme(): void
    {
        $this->expectException(ConfigurationException::class);

        DatabaseConfig::fromArray([
            'DATABASE_URL' => 'mysql://user:pass@localhost:3306/sync',
        ]);
    }

    public function testTestDatabaseRefusesToRunAgainstPrimaryDatabase(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run integration tests against primary database');

        TestDatabase::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'DB_TEST_NAME' => 'SYNC',
        ]);
    }

    public function testTestDatabaseRejectsUnsafeDatabaseIdentifier(): void
    {
        $this->expectException(ConfigurationException::class);

        TestDatabase::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'DB_TEST_NAME' => 'sync_test; DROP DATABASE sync',
        ]);
    }

    public function testTestDatabaseResolvesDistinctIsolatedConfig(): void
    {
        $testDb = TestDatabase::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'DB_TEST_NAME' => 'sync_test',
        ]);

        self::assertSame('sync', $testDb->baseConfig->database);
        self::assertSame('sync_test', $testDb->testConfig->database);
    }
}
